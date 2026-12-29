<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Console\FlushCommand;
use Faultbox\Laravel\Console\TestCommand;
use Faultbox\Laravel\Support\BreakerStores;
use Faultbox\Laravel\Support\CircuitBreaker;
use Faultbox\Laravel\Support\Headers;
use Faultbox\Laravel\Support\Sanitizer;
use Faultbox\Laravel\Transport\HttpTransport;
use Faultbox\Laravel\Transport\Response;
use Faultbox\Laravel\Transport\Transport;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Queue;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;

class FaultboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/faultbox.php', 'faultbox');

        $this->app->singleton(Client::class, function ($app) {
            $config = $app['config']->get('faultbox', []);
            $enabled = (bool) ($config['enabled'] ?? true) && ! empty($config['dsn']) && ! empty($config['api_key']);

            $transport = $enabled
                ? new HttpTransport((string) $config['dsn'], (string) $config['api_key'],
                    (float) ($config['timeout'] ?? 2.0), (float) ($config['connect_timeout'] ?? 1.0),
                    Headers::parse($config['headers'] ?? null)['headers'])
                : new class implements Transport {
                    public function send(string $path, array $payload): Response
                    {
                        return new Response(0, error: 'Faultbox is disabled: set FAULTBOX_DSN and FAULTBOX_API_KEY');
                    }
                };

            $sanitizer = new Sanitizer((string) ($config['sanitize_pattern'] ?? '/password|secret|token/i'));

            // One breaker per Faultbox server, shared across processes where possible.
            $breakerConfig = $config['circuit_breaker'] ?? [];
            $breaker = new CircuitBreaker(
                (float) ($breakerConfig['cooldown'] ?? 60),
                $enabled ? BreakerStores::make((string) ($breakerConfig['store'] ?? 'auto'), md5((string) $config['dsn'])) : null,
            );

            return new Client($app, new EventFactory($app, $sanitizer, $config), $transport, $enabled, $config, $breaker);
        });
        $this->app->alias(Client::class, 'faultbox');

        $this->app->singleton(QueueMonitor::class, fn ($app) => new QueueMonitor(
            $app->make(Client::class),
            $app['config']->get('faultbox.queue', []),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/faultbox.php' => $this->app->configPath('faultbox.php')], 'faultbox-config');
            $this->commands([TestCommand::class, FlushCommand::class]);
        }

        $this->registerExceptionReporting();
        $this->registerQueryMonitoring(); // first, so a job's queries go out when it ends
        $this->registerQueueMonitoring();
        $this->registerNotificationMonitoring();
        $this->registerMailMonitoring();
        $this->registerCommandMonitoring();
        $this->registerScheduleMonitoring();
        $this->registerCacheMonitoring();
        $this->registerOutgoingMonitoring();
        $this->registerRequestMonitoring();
        $this->registerOctaneMonitoring(); // first, so a request's duration leaves out sending its events
        $this->registerOctane();
        $this->scheduleFlush();

        // Web requests buffer events; send them once the response is out.
        $this->app->terminating(fn () => self::safely(function () {
            $client = $this->app->make(Client::class);
            $client->queries()?->requestEnded();
            $client->breakdown()?->reset();
            $client->flush();
        }));
        // A fatal error can skip "terminating", so flush at shutdown too.
        register_shutdown_function(function () {
            self::safely(function () {
                if ($this->app->resolved(Client::class)) {
                    $this->app->make(Client::class)->octane()?->shutdown(error_get_last());
                    $this->app->make(QueueMonitor::class)->flushPending();
                    $this->app->make(Client::class)->flushAll();
                    $this->app->make(Client::class)->queueWorkers()?->shutdown(error_get_last());
                }
            });
        });
    }

    /**
     * Laravel Octane keeps the app in memory and serves many requests per
     * worker. Reset per-request state when each request starts and deliver
     * buffered events once its response has been sent. The events are
     * matched by name, so the package doesn't depend on Octane.
     */
    private function registerOctane(): void
    {
        if (class_exists(self::OCTANE_REQUEST_RECEIVED)) {
            // Resolve now, in the worker's base app, so every request's
            // sandbox shares this one instance instead of building its own.
            self::safely(fn () => $this->app->make(Client::class));
        }
        $events = $this->app->make(Dispatcher::class);
        $events->listen(self::OCTANE_REQUEST_RECEIVED, fn ($event) => self::safely(fn () => $this->app->make(Client::class)->beginOctaneRequest(
            $event->sandbox ?? null,
            ($event->request ?? null) instanceof Request ? $event->request : null,
        )));
        $events->listen(self::OCTANE_REQUEST_TERMINATED, fn () => self::safely(fn () => $this->app->make(Client::class)->endOctaneRequest()));
        $events->listen('Laravel\Octane\Events\WorkerStopping', fn () => self::safely(fn () => $this->app->make(Client::class)->flushAll()));
    }

    /**
     * Octane runtime health: each worker keeps a record of what it's doing,
     * and the scheduled faultbox:flush reports on all of them once a minute.
     * FrankenPHP only for now.
     */
    private function registerOctaneMonitoring(): void
    {
        $config = $this->app['config'];
        if (! $config->get('faultbox.octane.enabled', true) || ! class_exists(self::OCTANE_WORKER_STARTING)) {
            return;
        }
        if (! function_exists('frankenphp_handle_request')) {
            return;
        }
        $events = $this->app->make('events');
        $monitor = fn () => $this->app->make(Client::class)->octane();
        foreach ([
            self::OCTANE_WORKER_STARTING => fn () => $monitor()?->workerStarting(),
            self::OCTANE_REQUEST_RECEIVED => fn ($e) => $monitor()?->requestReceived(($e->request ?? null) instanceof Request ? $e->request : null),
            'Illuminate\Routing\Events\RouteMatched' => fn ($e) => $monitor()?->routeMatched($e->route->uri(), $e->route->getName()),
            'Illuminate\Auth\Events\Authenticated' => fn ($e) => $monitor()?->authenticated($e->user->getAuthIdentifier()),
            'Laravel\Octane\Events\RequestHandled' => fn ($e) => $monitor()?->requestHandled($e->response ?? null),
            self::OCTANE_REQUEST_TERMINATED => fn () => $monitor()?->requestEnded(),
            // An exception while a response is streamed: RequestTerminated never comes.
            'Laravel\Octane\Events\WorkerErrorOccurred' => fn () => $monitor()?->requestEnded(error: true),
            'Laravel\Octane\Events\WorkerStopping' => fn () => $monitor()?->workerStopping(),
        ] as $event => $listener) {
            $events->listen($event, static fn ($e) => self::safely(static fn () => $listener($e)));
        }
    }

    /** Reports once a minute on what no single request or job can: Octane's workers and the queues. */
    private function scheduleFlush(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => self::safely(function () use ($schedule) {
            $client = $this->app->make(Client::class);
            $config = $this->app['config'];
            $octane = $config->get('faultbox.octane.enabled', true) && class_exists(self::OCTANE_WORKER_STARTING);
            if (! $client->isEnabled() || (! $octane && ! $client->queueSizes()?->hasQueues())) {
                return;
            }
            $flush = $schedule->command('faultbox:flush')->everyMinute();
            if ($octane && $config->get('faultbox.octane.store')) {
                $flush->onOneServer(); // the workers of every server are in the shared store
            }
        }));
    }

    /**
     * Laravel notifications: every notification on every channel, sent or
     * failed. Matched by event name, so the package doesn't depend on
     * illuminate/notifications.
     */
    private function registerNotificationMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.notifications.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $monitor = fn () => $this->app->make(Client::class)->notifications();
        $events->listen('Illuminate\Notifications\Events\NotificationSending', fn ($e) => self::safely(
            fn () => $monitor()?->sending($e->notifiable, $e->notification, (string) $e->channel)
        ));
        $events->listen('Illuminate\Notifications\Events\NotificationSent', fn ($e) => self::safely(
            fn () => $monitor()?->sent($e->notifiable, $e->notification, (string) $e->channel)
        ));
        $events->listen('Illuminate\Notifications\Events\NotificationFailed', fn ($e) => self::safely(
            fn () => $monitor()?->failed($e->notifiable, $e->notification, (string) $e->channel, is_array($e->data ?? null) ? $e->data : [])
        ));
    }

    /**
     * Mail sent directly (Mailables, Mail::raw). Mail sent by notifications
     * is skipped here; NotificationMonitor counts it.
     */
    private function registerMailMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.mail.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $monitor = fn () => $this->app->make(Client::class)->mails();
        $events->listen('Illuminate\Mail\Events\MessageSending', fn ($e) => self::safely(
            fn () => $monitor()?->sending($e->message, is_array($e->data ?? null) ? $e->data : [])
        ));
        $events->listen('Illuminate\Mail\Events\MessageSent', fn () => self::safely(fn () => $monitor()?->sent()));
    }

    /** Cache hits, misses, writes and deletes, counted in memory until the flush. */
    private function registerCacheMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.cache.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $app = $this->app;
        foreach ([
            'Illuminate\Cache\Events\CacheHit' => 'hits',
            'Illuminate\Cache\Events\CacheMissed' => 'misses',
            'Illuminate\Cache\Events\KeyWritten' => 'writes',
            'Illuminate\Cache\Events\KeyForgotten' => 'deletes',
            'Illuminate\Cache\Events\KeyWriteFailed' => 'failures',
            'Illuminate\Cache\Events\KeyForgetFailed' => 'failures',
        ] as $event => $counter) {
            $events->listen($event, static fn ($e) => self::safely(
                static fn () => $app->make(Client::class)->cache()?->record($counter, $e->storeName ?? null, $e->key ?? null)
            ));
        }
    }

    /**
     * Calls to other services through Laravel's HTTP client. Matched by event
     * name, so the package doesn't depend on illuminate/http. Faultbox's own
     * deliveries don't use that client, so they're never counted.
     */
    private function registerOutgoingMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.outgoing.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $monitor = fn () => $this->app->make(Client::class)->outgoing();
        $events->listen('Illuminate\Http\Client\Events\RequestSending', fn ($e) => self::safely(
            fn () => $monitor()?->sending($e->request)
        ));
        $events->listen('Illuminate\Http\Client\Events\ResponseReceived', fn ($e) => self::safely(
            fn () => $monitor()?->received($e->request, $e->response)
        ));
        $events->listen('Illuminate\Http\Client\Events\ConnectionFailed', fn ($e) => self::safely(
            fn () => $monitor()?->failed($e->request, $e->exception)
        ));
    }

    /**
     * The requests the app answers, counted per route. RequestHandled fires
     * once the response is ready, also under Octane and for requests turned
     * away before routing (maintenance mode, too large a body).
     */
    private function registerRequestMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.requests.enabled', true)) {
            return;
        }
        $this->app->make('events')->listen('Illuminate\Foundation\Http\Events\RequestHandled', fn ($e) => self::safely(
            fn () => $this->app->make(Client::class)->requestHandled($e->request, (int) $e->response->getStatusCode())
        ));
    }

    /**
     * Database queries, and which request, job or command runs them. Queries
     * outside of those, such as a worker looking for jobs, aren't counted.
     */
    private function registerQueryMonitoring(): void
    {
        $config = $this->app['config'];
        if (! $config->get('faultbox.queries.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $app = $this->app;
        $monitor = static fn () => $app->make(Client::class)->queries();
        $events->listen('Illuminate\Database\Events\QueryExecuted', static fn ($e) => self::safely(static fn () => $monitor()?->record($e)));
        $events->listen('Illuminate\Foundation\Http\Events\RequestHandled', static fn ($e) => self::safely(static fn () => $monitor()?->requestHandled($e->request)));
        $events->listen('Illuminate\Console\Events\CommandStarting', static fn ($e) => self::safely(static fn () => $monitor()?->commandStarting($e->input, (string) $e->command)));
        $events->listen('Illuminate\Console\Events\CommandFinished', static fn ($e) => self::safely(static fn () => $monitor()?->ended($e->input)));

        // A job on the sync queue is part of what dispatched it.
        $events->listen(JobProcessing::class, static fn ($e) => $e->job instanceof SyncJob ? null : self::safely(static function () use ($monitor, $e) {
            $class = $e->job->payload()['data']['commandName'] ?? null;
            $monitor()?->jobStarting($e->job, JobRunMonitor::jobName($e->job, is_string($class) ? $class : null));
        }));
        $sends = (bool) $config->get('faultbox.queue.enabled', true); // QueueMonitor sends after each job
        foreach ([JobProcessed::class, JobExceptionOccurred::class, JobTimedOut::class] as $event) {
            $events->listen($event, static fn ($e) => self::safely(static function () use ($monitor, $app, $sends, $e) {
                if ($monitor()?->ended($e->job) && ! $sends) {
                    $app->make(Client::class)->flush();
                }
            }));
        }
    }

    /** Artisan commands, scheduled ones included. */
    private function registerCommandMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.commands.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $monitor = fn () => $this->app->make(Client::class)->commands();
        $events->listen('Illuminate\Console\Events\CommandStarting', fn ($e) => self::safely(
            fn () => $monitor()?->starting((string) $e->command)
        ));
        $events->listen('Illuminate\Console\Events\CommandFinished', fn ($e) => self::safely(
            fn () => $monitor()?->finished((string) $e->command, (int) $e->exitCode)
        ));
    }

    /** Scheduled tasks: each run and skip, and the schedule itself. */
    private function registerScheduleMonitoring(): void
    {
        if (! $this->app->runningInConsole() || ! $this->app['config']->get('faultbox.schedule.enabled', true)) {
            return;
        }
        $events = $this->app->make('events');
        $client = fn () => $this->app->make(Client::class);
        $events->listen('Illuminate\Console\Events\CommandStarting', fn ($e) => $e->command !== 'schedule:run' ? null : self::safely(
            fn () => $client()->schedule()?->scheduleStarting((string) $this->app->environment())
        ));
        foreach ([
            'ScheduledTaskStarting' => fn ($monitor, $e) => $monitor->starting($e->task),
            'ScheduledTaskFinished' => fn ($monitor, $e) => $monitor->finished($e->task),
            'ScheduledTaskFailed' => fn ($monitor, $e) => $monitor->failed($e->task, $e->exception),
            'ScheduledTaskSkipped' => fn ($monitor, $e) => $monitor->skipped($e->task),
            'ScheduledBackgroundTaskFinished' => fn ($monitor, $e) => $monitor->backgroundFinished($e->task),
        ] as $event => $record) {
            $events->listen('Illuminate\Console\Events\\' . $event, fn ($e) => self::safely(function () use ($client, $record, $e) {
                $monitor = $client()->schedule();
                if ($monitor !== null && $record($monitor, $e) === true) {
                    $client()->flush();
                }
            }));
        }
    }

    /**
     * Runs package code from a Laravel hook. Nothing the package does may
     * throw into the app: a failure here is dropped silently.
     */
    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            // Never break the app because reporting failed.
        }
    }

    private const OCTANE_WORKER_STARTING = 'Laravel\Octane\Events\WorkerStarting';

    private const OCTANE_REQUEST_RECEIVED = 'Laravel\Octane\Events\RequestReceived';

    private const OCTANE_REQUEST_TERMINATED = 'Laravel\Octane\Events\RequestTerminated';

    /**
     * Hooks into the app's exception handler, so everything Laravel reports
     * (respecting $dontReport and ->dontReport()) reaches Faultbox, and
     * normal logging carries on.
     */
    private function registerExceptionReporting(): void
    {
        $register = function ($handler) {
            if (is_object($handler) && method_exists($handler, 'reportable')) {
                $handler->reportable(function (\Throwable $e) {
                    // Building the client can fail (broken config); that must
                    // never escape into the app's own exception handling.
                    self::safely(fn () => $this->app->make(Client::class)->reportFromHandler($e));
                });
            }
        };

        $this->app->resolved(ExceptionHandler::class)
            ? $register($this->app->make(ExceptionHandler::class))
            : $this->app->afterResolving(ExceptionHandler::class, $register);
    }

    private function registerQueueMonitoring(): void
    {
        if (! $this->app['config']->get('faultbox.queue.enabled', true)) {
            return;
        }

        /** @var Dispatcher $events */
        $events = $this->app->make('events');
        $monitor = fn () => $this->app->make(QueueMonitor::class);

        $events->listen(JobProcessing::class, fn (JobProcessing $e) => self::safely(fn () => $monitor()->processing($e)));
        $events->listen(JobFailed::class, fn (JobFailed $e) => self::safely(fn () => $monitor()->failed($e)));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $e) => self::safely(fn () => $monitor()->exceptionOccurred($e)));
        $events->listen(JobProcessed::class, fn (JobProcessed $e) => self::safely(fn () => $monitor()->processed($e)));
        $events->listen(JobTimedOut::class, fn (JobTimedOut $e) => self::safely(fn () => $monitor()->timedOut($e)));
        $events->listen(WorkerStopping::class, fn () => self::safely(function () use ($monitor) {
            $monitor()->flushPending();
            $client = $this->app->make(Client::class);
            // A job still running when the worker stops never finished.
            $client->jobRuns()?->abandonRunning();
            $client->flushAll();
        }));
        $this->registerQueueWorkerMonitoring($events);

        // Returns nothing: a listener that returns false pauses the worker.
        $events->listen(Looping::class, function (Looping $e): void {
            self::safely(fn () => $this->app->make(Client::class)->queueSizes()?->looping((string) $e->connectionName, (string) $e->queue));
        });

        if ($this->app['config']->get('faultbox.queue.job_runs.enabled', true)) {
            self::stampDispatches();
        }
    }

    /** Which workers are running and what they do. After the listeners above, so a job's failure is sent first. */
    private function registerQueueWorkerMonitoring(Dispatcher $events): void
    {
        if (! $this->app['config']->get('faultbox.queue.workers.enabled', true)) {
            return;
        }
        $workers = fn () => $this->app->make(Client::class)->queueWorkers();
        // By name: Laravel has this event since 12.19.
        $events->listen('Illuminate\Queue\Events\WorkerStarting', fn ($e) => self::safely(fn () => $workers()?->starting((string) $e->connectionName, (string) $e->queue, $e->workerOptions)));
        // Returns nothing: a listener that returns false pauses the worker.
        $events->listen(Looping::class, function (Looping $e) use ($workers): void {
            self::safely(fn () => $workers()?->looping((string) $e->connectionName, (string) $e->queue, $e->workerOptions ?? null));
        });
        $events->listen(JobProcessing::class, fn (JobProcessing $e) => self::safely(fn () => $workers()?->jobStarting($e->job)));
        $events->listen(JobProcessed::class, fn (JobProcessed $e) => self::safely(fn () => $workers()?->jobEnded($e->job)));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $e) => self::safely(fn () => $workers()?->jobEnded($e->job)));
        $events->listen(JobTimedOut::class, fn () => self::safely(fn () => $workers()?->jobTimedOut()));
        $events->listen(WorkerStopping::class, fn (WorkerStopping $e) => self::safely(fn () => $workers()?->stopping($e)));
    }

    /**
     * Stamp each job's payload when it's dispatched, so the worker can tell
     * how long it waited in the queue, and which request dispatched it.
     * Only a time and a correlation ID are added. The provider boots once
     * per process (Laravel's test teardown clears the hooks between tests).
     */
    private static function stampDispatches(): void
    {
        Queue::createPayloadUsing(static function (): array {
            $stamp = [JobRunMonitor::DISPATCHED_AT => round(microtime(true), 3)];
            try {
                $app = \Illuminate\Container\Container::getInstance();
                if ($app->resolved(Client::class) && is_string($id = $app->make(Client::class)->events()->currentCorrelationId())) {
                    $stamp[JobRunMonitor::CORRELATION_ID] = $id;
                }
            } catch (\Throwable) {
                // The stamp is best effort; dispatching must never fail because of it.
            }

            return $stamp;
        });
    }
}
