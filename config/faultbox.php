<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable reporting
    |--------------------------------------------------------------------------
    |
    | Reporting is off unless a DSN and an API key are set, so local
    | development and test suites stay quiet by default.
    |
    */

    'enabled' => env('FAULTBOX_ENABLED', true),

    // Base URL of your Faultbox server, e.g. https://errors.example.com
    'dsn' => env('FAULTBOX_DSN'),

    // The project API key shown once when the project was created (fbx_...).
    'api_key' => env('FAULTBOX_API_KEY'),

    // Defaults to APP_ENV.
    'environment' => env('FAULTBOX_ENVIRONMENT'),

    // Your application version, e.g. a git tag or commit SHA.
    'release' => env('FAULTBOX_RELEASE'),

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | During HTTP requests, events are buffered and sent after the response
    | has gone to the browser. In the console and in queue workers, they are
    | sent straight away. A tracker outage never throws: events are dropped
    | after the retry below.
    |
    */

    'timeout' => (float) env('FAULTBOX_TIMEOUT', 2.0),          // seconds, whole request
    'connect_timeout' => (float) env('FAULTBOX_CONNECT_TIMEOUT', 1.0),
    'retries' => (int) env('FAULTBOX_RETRIES', 1),               // on 429, 503 or fast network errors
    'max_events_per_request' => 50,

    // The most time (seconds) one request, job or command may spend sending
    // its buffered events. Whatever is left when it runs out is dropped.
    'flush_budget' => (float) env('FAULTBOX_FLUSH_BUDGET', 3.0),

    /*
    |--------------------------------------------------------------------------
    | Extra headers
    |--------------------------------------------------------------------------
    |
    | Sent with every delivery, for a proxy or login in front of Faultbox. In
    | .env, separate them with commas:
    |
    |   FAULTBOX_HEADERS="CF-Access-Client-Id: abc.access, CF-Access-Client-Secret: xyz"
    |
    | or use an array here: ['CF-Access-Client-Id' => env('CF_ACCESS_CLIENT_ID')].
    | With your own Authorization header, the API key moves to X-Faultbox-Key.
    |
    */

    'headers' => env('FAULTBOX_HEADERS'),

    /*
    |--------------------------------------------------------------------------
    | Circuit breaker
    |--------------------------------------------------------------------------
    |
    | When Faultbox doesn't answer (network failure, timeout or 5xx), sending
    | stops for the cooldown, so an outage costs your app at most one timeout
    | per cooldown instead of one per event. Events during the pause are
    | dropped. A rate limit (429) pauses only for the time Faultbox asks.
    |
    | The store shares the pause between processes:
    |   auto   - APCu if enabled (shared by a PHP-FPM pool), otherwise a file
    |   apcu   - APCu only (falls back to per-process memory if disabled)
    |   file   - a small file in the system temp directory
    |   memory - this process only (fine for Octane and queue workers)
    |
    */

    'circuit_breaker' => [
        'cooldown' => (float) env('FAULTBOX_BREAKER_COOLDOWN', 60), // seconds; 0 turns it off
        'store' => env('FAULTBOX_BREAKER_STORE', 'auto'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue monitoring
    |--------------------------------------------------------------------------
    */

    'queue' => [
        // Terminal failures (retries exhausted) and manual $this->fail() calls
        // are always reported to the Queue Failures view.
        'enabled' => env('FAULTBOX_QUEUE_ENABLED', true),

        // Also report each failed attempt that will be retried.
        'report_attempts' => env('FAULTBOX_QUEUE_REPORT_ATTEMPTS', false),

        // The worker also passes job exceptions to the exception handler. By
        // default those are skipped so a failing job shows up once, as a
        // queue failure, not again as an ordinary exception on every attempt.
        'report_job_exceptions' => env('FAULTBOX_QUEUE_REPORT_JOB_EXCEPTIONS', false),

        // Every attempt of every job a worker runs, successful ones included,
        // shown under Jobs: the job class (the notification, mailable or
        // listener for Laravel's wrappers), queue, outcome, duration and
        // queue wait. Never payloads or arguments. Runs are batched and sent
        // every `interval` seconds, every 500 runs, and when the worker stops.
        // A busy queue costs disk on the Faultbox server: successful runs are
        // kept for its short-lived retention (48 hours by default).
        'job_runs' => [
            'enabled' => env('FAULTBOX_JOB_RUNS_ENABLED', true),
            'interval' => (float) env('FAULTBOX_JOB_RUNS_INTERVAL', 60),
            'slow_ms' => (int) env('FAULTBOX_JOB_RUNS_SLOW_MS', 1000), // see "breakdown" below
        ],

        // How many jobs wait in each queue and for how long the oldest has,
        // asked once a minute by `faultbox:flush`, which the package schedules
        // (so the app needs a running scheduler). Only counts are sent.
        //
        // The default connection's queue is always asked, and so are the
        // queues your workers listen to: they note them in a cache store. When
        // the scheduler runs in another container, that has to be one both can
        // reach, such as redis or database; `store` picks another one than the
        // app's default. Or list the queues here: "queue" for the default
        // connection, or "connection:queue".
        'sizes' => [
            'enabled' => env('FAULTBOX_QUEUE_SIZES_ENABLED', true),
            'queues' => array_filter(explode(',', (string) env('FAULTBOX_QUEUE_SIZES_QUEUES', ''))),
            'store' => env('FAULTBOX_QUEUE_SIZES_STORE'),
        ],

        // Which workers are running, on which queues, and the job each one is
        // at. A worker reports when it starts and stops, about once a minute
        // in between, and before a job that may run for long. Only the job's
        // class is sent. Works for queue:work and Horizon.
        'workers' => [
            'enabled' => env('FAULTBOX_QUEUE_WORKERS_ENABLED', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Laravel notifications
    |--------------------------------------------------------------------------
    |
    | Every notification on every channel (mail, database, Slack, SMS...),
    | sent or failed, shown under App notifications in Faultbox. They are
    | batched and sent with the other events after the response. Only class
    | names are sent: never recipients, addresses or message content.
    |
    */

    'notifications' => [
        'enabled' => env('FAULTBOX_NOTIFICATIONS_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mail and artisan commands
    |--------------------------------------------------------------------------
    |
    | Mail sent directly (Mailables, Mail::raw) is shown under Mail; mail sent
    | by notifications stays under App notifications. Only the Mailable's
    | class, the mailer and the number of recipients are sent.
    |
    | Every artisan command run, scheduled ones included, is shown under
    | Commands with its exit code and duration (never its arguments). The
    | long-running and noisy commands below are ignored; * is a wildcard.
    |
    */

    'mail' => [
        'enabled' => env('FAULTBOX_MAIL_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache
    |--------------------------------------------------------------------------
    |
    | Hits, misses, writes and deletes are counted per store and key pattern
    | and sent as totals with each flush; never values. Keys are reduced to
    | patterns first (users:42:profile becomes users:*:profile). Keys matching
    | the ignore list below (Laravel's own bookkeeping) aren't counted.
    |
    */

    'cache' => [
        'enabled' => env('FAULTBOX_CACHE_ENABLED', true),
        'ignore' => ['illuminate:*', 'framework/schedule*', 'laravel:pulse:*', 'telescope:*', 'faultbox*'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Outgoing requests
    |--------------------------------------------------------------------------
    |
    | Calls made with Laravel's HTTP client (Http::get() and so on) are counted
    | per host: how many, how they ended and how long they took, with a few
    | samples of failed calls and of those slower than `slow_ms`. Only the
    | method, host, a path pattern (/v1/customers/*) and the status are sent:
    | never query strings, headers, bodies or error messages.
    |
    | Hosts matching `ignore` aren't counted. Hosts matching a `group` pattern
    | are counted as one: use it when each customer has a host of their own,
    | e.g. '*.myshopify.com'.
    |
    */

    'outgoing' => [
        'enabled' => env('FAULTBOX_OUTGOING_ENABLED', true),
        'slow_ms' => (int) env('FAULTBOX_OUTGOING_SLOW_MS', 1000),
        'ignore' => [],
        'group' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Requests
    |--------------------------------------------------------------------------
    |
    | Every request the app answers is counted per route: how many, how they
    | ended and how long they took, sent as totals about once a minute. A few
    | are also kept as examples: failed ones (5xx), those slower than `slow_ms`
    | and a random `sample_rate` of the rest. Only the method, route pattern
    | (/bookings/{id}), status and duration are sent: never URLs, parameters,
    | headers, bodies or users.
    |
    | Routes matching `ignore`, by URI or name, aren't counted; * is a wildcard.
    |
    */

    'requests' => [
        'enabled' => env('FAULTBOX_REQUESTS_ENABLED', true),
        'slow_ms' => (int) env('FAULTBOX_REQUESTS_SLOW_MS', 1000),
        'sample_rate' => (float) env('FAULTBOX_REQUESTS_SAMPLE_RATE', 0.01), // 0 to 1
        'ignore' => ['/up'], // Laravel's health check
    ],

    /*
    |--------------------------------------------------------------------------
    | Queries
    |--------------------------------------------------------------------------
    |
    | Database queries are counted per statement, with every value taken out
    | in your app: "select * from users where id = ?". Bindings are never read
    | or sent. Totals go out about once a minute, with a few examples of
    | queries slower than `slow_ms` and of ones that a single request, job or
    | command ran at least `repeated_after` times (a possible N+1), each with
    | the file and line in your app that ran it.
    |
    | Statements matching `ignore` aren't counted; * is a wildcard. The
    | `ignore` lists of requests and commands apply here too.
    |
    */

    'queries' => [
        'enabled' => env('FAULTBOX_QUERIES_ENABLED', true),
        'slow_ms' => (int) env('FAULTBOX_QUERIES_SLOW_MS', 100),
        'repeated_after' => (int) env('FAULTBOX_QUERIES_REPEATED_AFTER', 10),
        'ignore' => ['*[`"]telescope_*', '*[`"]pulse_*'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Where the time went
    |--------------------------------------------------------------------------
    |
    | Each example request, and some job runs (failed or retried ones, and those
    | slower than `queue.job_runs.slow_ms`), says what it spent its time on: how
    | many queries and calls to other services it made, how long they took, and
    | the slowest few of each with the file and line in your app. It needs
    | `queries` or `outgoing` above. No bindings, URLs or arguments are sent.
    |
    */

    'breakdown' => [
        'enabled' => env('FAULTBOX_BREAKDOWN_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Octane runtime health
    |--------------------------------------------------------------------------
    |
    | For Laravel Octane on FrankenPHP: requests that are still running after
    | `stuck_after` seconds, how many workers are busy, each worker's memory,
    | and workers that crash. Does nothing when Octane isn't installed. Only
    | the method, route pattern and user ID are sent (`send_user_id` below).
    |
    | The package schedules `faultbox:flush` every minute to send it, so the
    | app needs a running scheduler (`schedule:run` or `schedule:work`).
    |
    | `thresholds` sets the seconds for some routes, by name or URI; * is a
    | wildcard. 0 is for routes that run long by design, such as server-sent
    | events: ['reports.*' => 120, 'api/events' => 0].
    |
    | Workers leave their state in a temp directory (`path`), which the
    | scheduler must share. When it runs on another machine or container, set
    | `store` to a cache store both can reach, such as redis.
    |
    */

    'octane' => [
        'enabled' => env('FAULTBOX_OCTANE_ENABLED', true),
        'store' => env('FAULTBOX_OCTANE_STORE'),
        'path' => env('FAULTBOX_OCTANE_PATH'),
        'stuck_after' => (float) env('FAULTBOX_OCTANE_STUCK_AFTER', 30), // seconds
        'thresholds' => [],
    ],

    'commands' => [
        'enabled' => env('FAULTBOX_COMMANDS_ENABLED', true),
        'ignore' => [
            'schedule:run', 'schedule:work', 'schedule:finish', 'schedule:interrupt',
            'queue:work', 'queue:listen', 'horizon', 'horizon:*', 'octane:*', 'reverb:*', 'pulse:*',
            'serve', 'tinker', 'list', 'help', 'completion', 'about', 'package:discover', 'faultbox:*',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled tasks
    |--------------------------------------------------------------------------
    |
    | Every run of every task on the app's schedule (commands, jobs, closures
    | and shell commands) is shown under Scheduled tasks, with the ones that
    | didn't run when they were due. A command's name is sent, never its
    | arguments; closures are shown by description, so give them one.
    |
    | Tasks matching `ignore`, by name, aren't reported; * is a wildcard.
    |
    */

    'schedule' => [
        'enabled' => env('FAULTBOX_SCHEDULE_ENABLED', true),
        'ignore' => ['faultbox:*'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Context and privacy
    |--------------------------------------------------------------------------
    */

    // Send the authenticated user's ID (only the ID, never other attributes).
    'send_user_id' => env('FAULTBOX_SEND_USER_ID', true),

    // Request headers to include. Everything else is left out.
    'request_headers' => ['User-Agent', 'Accept', 'Accept-Language', 'Content-Type', 'Referer', 'X-Request-Id', 'Host'],

    // Header used as the correlation ID; one is generated if absent.
    'correlation_header' => 'X-Request-Id',

    // Keys matching this pattern are replaced with [redacted] in context,
    // job payload metadata and URL query strings.
    'sanitize_pattern' => '/pass(word|wd)?|secret|token|api[-_]?key|auth|cookie|session|credential|card[-_]?(number|no)?|cc[-_]?num|cvv|cvc|iban|ssn|private[-_]?key/i',

    // Exception classes never to report, on top of the app's $dontReport.
    'ignore_exceptions' => [],

];
