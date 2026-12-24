<?php

namespace Faultbox\Laravel\Tests\Feature;

use Faultbox\Laravel\Client;
use Faultbox\Laravel\ScheduleMonitor;
use Faultbox\Laravel\Tests\Fixtures\SucceedingJob;
use Faultbox\Laravel\Tests\TestCase;
use Faultbox\Laravel\Transport\FakeTransport;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;

class ScheduleMonitorTest extends TestCase
{
    private string $marker;

    protected function setUp(): void
    {
        $this->marker = tempnam(sys_get_temp_dir(), 'faultbox-schedule-test');
        unlink($this->marker);
        $this->faultboxConfig['faultbox.schedule.pool_path'] = $this->marker;
        $this->faultboxConfig['cache.default'] = 'array';
        parent::setUp();
        // Laravel forwards the Symfony console events everywhere except in unit tests.
        $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        Date::setTestNow('2026-12-24 02:00:10');
    }

    protected function tearDown(): void
    {
        Date::setTestNow();
        @unlink($this->marker);
        putenv('FAULTBOX_SCHEDULED_RUN');
        unset($_ENV['FAULTBOX_SCHEDULED_RUN']);
        parent::tearDown();
    }

    private function schedule(): Schedule
    {
        return $this->app->make(Schedule::class);
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }

    /** Runs what's due, as cron does every minute. */
    private function runSchedule(?FakeTransport $fake = null): FakeTransport
    {
        $fake ??= $this->fake();
        Artisan::call('schedule:run');
        $this->client()->flush();

        return $fake;
    }

    private static function php(string $code): string
    {
        return '"' . PHP_BINARY . '" -r "' . $code . '"';
    }

    public function test_a_closure_that_ran_is_recorded(): void
    {
        $this->schedule()->call(fn () => null)->dailyAt('02:00')->timezone('UTC')->description('Prune old  carts for jane@example.com');
        $runs = $this->runSchedule()->scheduledRuns();

        $this->assertCount(1, $runs);
        $this->assertUuidV7($runs[0]['id']);
        $this->assertSame('succeeded', $runs[0]['status']);
        $this->assertSame(0, $runs[0]['exit_code']);
        $this->assertGreaterThanOrEqual(0, $runs[0]['duration_ms']);
        $this->assertArrayNotHasKey('error', $runs[0]);
        $task = $runs[0]['task'];
        $this->assertSame(['call', 'Closure', 'Prune old carts for [redacted]'], [$task['kind'], $task['name'], $task['description']]);
        $this->assertSame(['0 2 * * *', 'UTC'], [$task['expression'], $task['timezone']]);
        $this->assertSame('2026-12-25T02:00:00.000Z', $task['next_due_at']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $task['key']);
    }

    public function test_an_undescribed_closure_is_known_by_where_it_is_defined(): void
    {
        $this->schedule()->call(fn () => null)->everyMinute();
        $task = $this->runSchedule()->scheduledRuns()[0]['task'];

        $this->assertMatchesRegularExpression('/^ScheduleMonitorTest\.php:\d+$/', $task['description']);
    }

    public function test_a_closure_that_throws_is_a_failed_run_with_its_error(): void
    {
        $this->schedule()->call(fn () => throw new \RuntimeException('ERP is down'))->everyMinute()->description('Sync');
        $fake = $this->runSchedule();
        $runs = $fake->scheduledRuns();

        $this->assertCount(1, $runs);
        $this->assertSame('failed', $runs[0]['status']);
        $this->assertSame(['type' => \RuntimeException::class, 'message' => 'ERP is down'], $runs[0]['error']);
        $fake->assertExceptionSent(\RuntimeException::class); // still reported as an issue
    }

    public function test_a_failed_shell_command_is_recorded_once_without_its_arguments(): void
    {
        $this->schedule()->exec(self::php('exit(3);') . ' -- --token=s3cret')->everyMinute();
        $fake = $this->runSchedule();
        $runs = $fake->scheduledRuns();

        $this->assertCount(1, $runs, 'Laravel fires both Finished and Failed for an exit code other than 0');
        $this->assertSame(['failed', 3], [$runs[0]['status'], $runs[0]['exit_code']]);
        $this->assertSame('exec', $runs[0]['task']['kind']);
        $this->assertStringStartsWith('php', $runs[0]['task']['name']);
        $this->assertArrayNotHasKey('error', $runs[0], "Laravel's message quotes the whole command line");
        // Laravel also reports an exception, which becomes an issue.
        $fake->assertExceptionSent(\Exception::class);
        $this->assertStringNotContainsString('s3cret', json_encode($fake->sent()));
        $this->assertStringContainsString('failed with exit code [3].', json_encode($fake->sent()));
    }

    public function test_laravels_message_for_a_failed_command_keeps_only_its_name(): void
    {
        $command = \Illuminate\Console\Application::formatCommandString('app:sync --token=s3cret [x]');
        $this->assertSame('Scheduled command [app:sync] failed with exit code [4].',
            ScheduleMonitor::withoutArguments("Scheduled command [$command] failed with exit code [4]."));
        $this->assertSame('Scheduled command [callback] failed with exit code [1].',
            ScheduleMonitor::withoutArguments('Scheduled command [] failed with exit code [1].'));
        $this->assertSame('Card [4242] declined', ScheduleMonitor::withoutArguments('Card [4242] declined'));
    }

    public function test_shell_commands_that_start_with_a_secret_are_not_named_after_it(): void
    {
        $this->schedule()->exec('API_TOKEN="s3 cret" ./backup.sh')->daily();
        $this->schedule()->exec('/usr/local/bin/backup.sh --password=s3cret')->daily();
        $tasks = $this->runSchedule()->scheduledTasks();

        $this->assertSame(['shell', 'backup.sh'], array_column($tasks, 'name'));
        $this->assertStringNotContainsString('cret', json_encode($tasks));
    }

    public function test_the_schedule_is_sent_when_it_is_new_or_an_hour_old(): void
    {
        $this->schedule()->command('app:sync --region=eu')->hourly();
        $this->schedule()->command('app:sync --region=us')->hourly();
        $this->schedule()->job(new SucceedingJob())->dailyAt('08:00')->timezone('Africa/Accra');
        $this->schedule()->call(fn () => null)->everyTenSeconds()->hourlyAt(30)->description('Poll');
        $this->schedule()->command('app:elsewhere')->daily()->environments('production');
        $this->schedule()->command('faultbox:flush')->everyMinute();
        Date::setTestNow('2026-12-24 02:05:10');
        $tasks = $this->runSchedule()->scheduledTasks();

        $this->assertSame(['app:sync', 'app:sync', SucceedingJob::class, 'Closure'], array_column($tasks, 'name'));
        $this->assertSame(['command', 'command', 'job', 'call'], array_column($tasks, 'kind'));
        $this->assertCount(4, array_unique(array_column($tasks, 'key')), 'the same command with other arguments is another task');
        $this->assertStringNotContainsString('region', json_encode($tasks));
        $this->assertSame('2026-12-24T03:00:00.000Z', $tasks[0]['next_due_at']);
        $this->assertSame('Africa/Accra', $tasks[2]['timezone']);
        $this->assertSame(10, $tasks[3]['repeat_seconds']);

        $this->assertSame([], $this->runSchedule()->scheduledTasks(), 'nothing changed a minute later');

        file_put_contents($this->marker, explode(' ', file_get_contents($this->marker))[0] . ' ' . (time() - 3601));
        $this->assertCount(4, $this->runSchedule()->scheduledTasks(), 'an hour later');

        $this->schedule()->command('app:new')->daily();
        $this->assertCount(5, $this->runSchedule()->scheduledTasks(), 'a deploy added a task');
    }

    public function test_identical_tasks_are_told_apart(): void
    {
        $this->schedule()->call(fn () => null)->everyMinute();
        $this->schedule()->call(fn () => null)->everyMinute();
        $fake = $this->runSchedule();

        $keys = array_column($fake->scheduledTasks(), 'key');
        $this->assertCount(2, array_unique($keys));
        $this->assertSame($keys, array_map(fn ($run) => $run['task']['key'], $fake->scheduledRuns()));
    }

    public function test_skips_say_why(): void
    {
        $this->schedule()->call(fn () => null)->everyMinute()->description('Condition')->when(false);
        $busy = $this->schedule()->call(fn () => null)->everyMinute()->description('Overlap')->withoutOverlapping();
        $busy->mutex->create($busy);
        $runs = $this->runSchedule()->scheduledRuns();

        $this->assertSame(['skipped', 'skipped'], array_column($runs, 'status'));
        $this->assertSame(['condition', 'overlap'], array_column($runs, 'skip_reason'));
        $this->assertSame([0, 0], array_column($runs, 'duration_ms'));
    }

    public function test_a_task_another_server_ran_is_not_a_skip(): void
    {
        $task = $this->schedule()->call(fn () => null)->everyMinute()->description('Once')->withoutOverlapping()->onOneServer();
        // Another server takes this minute's lock first.
        (new CacheSchedulingMutex($this->app->make('cache')))->create($task, Date::now());
        $fake = $this->runSchedule();
        $this->assertSame([], $fake->scheduledRuns());

        // With a condition of its own, a skip may be real. The condition has to stop the task
        // itself: Laravel 12 fires no event when another server has the lock.
        $task->skip(fn () => true);
        $this->assertSame(['skipped'], array_column($this->runSchedule()->scheduledRuns(), 'status'));
    }

    public function test_a_background_task_is_reported_by_the_process_that_finishes_it(): void
    {
        $task = $this->schedule()->exec(self::php('exit(0);'))->everyMinute()->runInBackground();
        $fake = $this->fake();
        $monitor = $this->client()->schedule();

        $monitor->starting($task);
        $started = $_ENV['FAULTBOX_SCHEDULED_RUN'];
        $this->assertFalse($monitor->finished($task)); // Laravel's "finished" means started here
        $this->assertArrayNotHasKey('FAULTBOX_SCHEDULED_RUN', $_ENV, "the next task mustn't inherit it");
        $this->client()->flush();
        $this->assertSame([], $fake->scheduledRuns());

        putenv('FAULTBOX_SCHEDULED_RUN=' . $started);
        Artisan::call('schedule:finish', ['id' => $task->mutexName(), 'code' => 2]);
        Artisan::call('schedule:finish', ['id' => $task->mutexName(), 'code' => 2]);
        $this->client()->flush();
        $runs = $fake->scheduledRuns();
        $this->assertCount(1, $runs);
        $this->assertSame(['failed', 2], [$runs[0]['status'], $runs[0]['exit_code']]);
        $this->assertSame(explode(' ', $started)[0], $runs[0]['id']);
    }

    public function test_results_of_infrequent_tasks_are_sent_before_the_next_task_starts(): void
    {
        $fake = $this->fake();
        $sent = [];
        $note = function () use ($fake, &$sent) {
            $sent[] = count($fake->scheduledRuns());
        };
        $this->schedule()->call($note)->everyMinute()->description('A');
        $this->schedule()->call($note)->daily()->at('02:00')->description('B');
        $this->schedule()->call($note)->everyMinute()->description('C'); // could take an hour
        $this->runSchedule($fake);

        $this->assertSame([0, 0, 2], $sent);
        $this->assertCount(3, $fake->scheduledRuns());
    }

    public function test_it_can_be_turned_off_and_told_what_to_ignore(): void
    {
        $this->schedule()->job(new SucceedingJob())->everyMinute();
        $this->schedule()->call(fn () => null)->everyMinute()->description('Kept');
        $this->app['config']->set('faultbox.schedule.ignore', ['faultbox:*', 'Faultbox\Laravel\Tests\*']);
        $fake = $this->refreshClient()->fake();
        $this->runSchedule($fake);
        $this->assertSame(['Closure'], array_column(array_column($fake->scheduledRuns(), 'task'), 'name'));

        $this->app['config']->set('faultbox.schedule.enabled', false);
        $fake = $this->refreshClient()->fake();
        $this->runSchedule($fake);
        $this->assertSame([], $fake->scheduledRuns());
        $this->assertNull($this->client()->schedule());
    }
}
