<?php

namespace Faultbox\Laravel;

use Faultbox\Laravel\Support\Uuid;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;

/**
 * Records the app's scheduled tasks (M9): every run with how it ended and
 * how long it took, every skip, and the schedule itself, so the server can
 * tell when a task that should have run didn't.
 *
 * Outcomes:
 *  - succeeded: exit code 0, or the callback returned normally;
 *  - failed: another exit code, or it threw;
 *  - skipped: it was due, but a condition, a pause or an earlier run that
 *    was still going (withoutOverlapping) kept it from running.
 *
 * Only a command's name is sent, never its arguments: also not in the error
 * Laravel makes for a failed command, which quotes the whole command line.
 *
 * A task that runs in the background ends in another process
 * (schedule:finish), which inherits its start through an environment
 * variable.
 */
final class ScheduleMonitor
{
    /** Task names ignored unless configured otherwise. */
    public const DEFAULT_IGNORE = ['faultbox:*'];

    /** Carries a background task's run ID and start to schedule:finish. */
    private const STARTED = 'FAULTBOX_SCHEDULED_RUN';

    /** Runs kept at most between flushes. */
    private const MAX_BUFFERED = 500;

    /** Tasks sent at most: the server's limit per list. */
    private const MAX_TASKS = 500;

    /** The schedule is sent when it changes, and otherwise this often (seconds). */
    private const RESEND = 3600;

    /** The results of tasks that run less often than this (seconds) are sent at once. */
    private const PROMPT = 300;

    /** @var array<int, array{id: string, started_at: float, started: int|float}> running tasks, by spl_object_id */
    private array $running = [];

    /** @var array<int, string> each task's key, by spl_object_id */
    private array $keys = [];

    /** @var list<array> */
    private array $runs = [];

    /** @var list<array> */
    private array $tasks = [];

    private int $dropped = 0;

    /**
     * @param  \Closure(): Schedule  $schedule
     * @param  list<string>  $ignore  task names; * is a wildcard
     * @param  string  $timezone  the app's, for tasks without their own
     * @param  string  $marker  a file that remembers which schedule was sent, and when
     */
    public function __construct(
        private readonly \Closure $schedule,
        private readonly array $ignore,
        private readonly string $timezone,
        private readonly string $marker,
    ) {
    }

    /** The scheduler starts: queue the whole schedule if it's new or was last sent an hour ago. */
    public function scheduleStarting(string $environment): void
    {
        $tasks = [];
        foreach (($this->schedule)()->events() as $task) {
            // Tasks limited to other environments never run here.
            if (count($tasks) < self::MAX_TASKS && $task->runsInEnvironment($environment) && ! $this->ignored($task)) {
                $tasks[] = $this->task($task);
            }
        }
        if ($tasks !== [] && $this->due(array_column($tasks, 'key'))) {
            $this->tasks = $tasks;
        }
    }

    public function starting(Event $task): void
    {
        if ($this->ignored($task)) {
            return;
        }
        $run = ['id' => Uuid::v7(), 'started_at' => microtime(true), 'started' => hrtime(true)];
        $this->running[spl_object_id($task)] = $run;
        if ($task->runInBackground) {
            // Symfony Process hands $_ENV to the processes it starts.
            $_ENV[self::STARTED] = $run['id'] . ' ' . sprintf('%.3F', $run['started_at']);
        }
    }

    /** The task returned. Reports whether its result should be sent at once. */
    public function finished(Event $task): bool
    {
        $run = $this->take($task);
        if ($run === null) {
            return false;
        }
        // Laravel calls a task that overlapped "finished". Versions without
        // the flag leave its exit code empty.
        if ($task->skippedBecauseOverlapping ?? ($task->exitCode === null && ! $task->runInBackground)) {
            return $this->record($task, $run, 'skipped', reason: 'overlap');
        }
        if ($task->runInBackground) {
            return false; // it has only started; backgroundFinished reports it
        }

        return $this->record($task, $run, $task->exitCode === 0 ? 'succeeded' : 'failed', $task->exitCode);
    }

    /**
     * The task failed. After an exit code other than 0, finished() has
     * recorded the run already; this one is for tasks that threw.
     */
    public function failed(Event $task, \Throwable $e): bool
    {
        $run = $this->take($task);
        if ($run === null) {
            return false;
        }
        $error = ['type' => get_class($e), 'message' => mb_strcut($e->getMessage(), 0, 1000)];

        return $this->record($task, $run, 'failed', $task->exitCode, $error);
    }

    public function skipped(Event $task): void
    {
        if ($this->ignored($task) || $this->ranElsewhere($task)) {
            return;
        }
        $overlap = $task->withoutOverlapping && $task->mutex->exists($task);
        $this->record($task, self::now(), 'skipped', reason: $overlap ? 'overlap' : 'condition');
    }

    /** A background task ended; this is the schedule:finish process. */
    public function backgroundFinished(Event $task): bool
    {
        $started = getenv(self::STARTED);
        if ($this->ignored($task) || ! is_string($started) || ! preg_match('/^([0-9a-f-]{36}) (\d+\.\d+)$/', $started, $m)) {
            return false;
        }
        putenv(self::STARTED); // tasks sharing a mutex name fire this event once each
        $at = (float) $m[2];
        $run = ['id' => $m[1], 'started_at' => $at, 'started' => hrtime(true) - (int) (max(0.0, microtime(true) - $at) * 1e9)];

        return $this->record($task, $run, $task->exitCode === 0 ? 'succeeded' : 'failed', $task->exitCode);
    }

    /**
     * Laravel reports a scheduled command that failed with an exception that
     * quotes its whole command line. Keeps only the command's name.
     */
    public static function withoutArguments(string $message): string
    {
        if (! preg_match('/^Scheduled command \[(.*)\] failed with exit code \[(-?\d*)\]\.$/s', $message, $m)) {
            return $message;
        }

        return 'Scheduled command [' . self::commandName($m[1]) . '] failed with exit code [' . $m[2] . '].';
    }

    /** @return list<array> runs and skips, ready for a telemetry batch */
    public function drainRuns(): array
    {
        [$runs, $this->runs] = [$this->runs, []];

        return $runs;
    }

    /** @return list<array> the schedule, when it's due to be sent */
    public function drainTasks(): array
    {
        [$tasks, $this->tasks] = [$this->tasks, []];

        return $tasks;
    }

    public function dropped(): int
    {
        return $this->dropped;
    }

    /** The task's running entry, which this ends. */
    private function take(Event $task): ?array
    {
        unset($_ENV[self::STARTED]);
        $run = $this->running[spl_object_id($task)] ?? null;
        unset($this->running[spl_object_id($task)]);

        return $run;
    }

    private static function now(): array
    {
        return ['id' => Uuid::v7(), 'started_at' => microtime(true), 'started' => hrtime(true)];
    }

    /**
     * Buffers a result. The scheduler runs its tasks one after the other and
     * the buffer goes out when it ends, so a daily task would look late while
     * a long one after it runs: true asks for a flush now. Frequent tasks
     * can wait, as the next minute's scheduler reports them again.
     */
    private function record(Event $task, array $run, string $status, ?int $exitCode = null, ?array $error = null, string $reason = ''): bool
    {
        if (count($this->runs) >= self::MAX_BUFFERED) {
            $this->dropped++;

            return true;
        }
        $item = [
            'id' => $run['id'],
            'task' => $this->task($task),
            'status' => $status,
            'started_at' => self::timestamp($run['started_at']),
            'duration_ms' => $status === 'skipped' ? 0 : max(0, intdiv((int) (hrtime(true) - $run['started']), 1_000_000)),
        ];
        if ($exitCode !== null) {
            $item['exit_code'] = max(-1, min(255, $exitCode));
        }
        if ($error !== null) {
            $item['error'] = $error;
        }
        if ($reason !== '') {
            $item['skip_reason'] = $reason;
        }
        $this->runs[] = $item;

        return $status !== 'skipped' && $this->interval($task) >= self::PROMPT;
    }

    /** What the server knows a task by. */
    private function task(Event $task): array
    {
        [$kind, $name, $description] = $this->describe($task);
        $item = [
            'key' => $this->key($task),
            'kind' => $kind,
            'name' => $name,
            'expression' => $task->getExpression(),
            'timezone' => $this->timezoneOf($task),
        ];
        if ($description !== '') {
            $item['description'] = $description;
        }
        if ($task->repeatSeconds !== null) {
            $item['repeat_seconds'] = (int) $task->repeatSeconds;
        }
        try {
            $item['next_due_at'] = self::timestamp((float) $task->nextRunDate(Date::now())->getTimestamp());
        } catch (\Throwable) {
            // An expression that never comes round, such as February 30.
        }

        return $item;
    }

    /**
     * A key that's the same on every server and in every process: a hash of
     * what the task runs and when. Tasks that look the same are numbered.
     */
    private function key(Event $task): string
    {
        $id = spl_object_id($task);
        if (! isset($this->keys[$id])) {
            $this->keys = $seen = [];
            foreach (($this->schedule)()->events() as $other) {
                $hash = $this->hash($other);
                $seen[$hash] = ($seen[$hash] ?? 0) + 1;
                $this->keys[spl_object_id($other)] = $seen[$hash] === 1 ? $hash : self::shortHash($hash . $seen[$hash]);
            }
            $this->keys[$id] ??= $this->hash($task); // not on the schedule: a test, or one built by hand
        }

        return $this->keys[$id];
    }

    private function hash(Event $task): string
    {
        [$kind, $name, $description] = $this->describe($task);
        // Two runs of one command with different arguments are two tasks. The
        // PHP path is left out, as it differs between servers; so is where a
        // closure is defined, which changes whenever the file does.
        $what = $task instanceof CallbackEvent ? (string) $task->description : self::withoutBinaries((string) $task->command);

        return self::shortHash(implode("\0", [$kind, $name, $what, $task->getExpression(), (string) $task->repeatSeconds, $this->timezoneOf($task)]));
    }

    private static function shortHash(string $s): string
    {
        return substr(hash('sha256', $s), 0, 32);
    }

    /** @return array{0: string, 1: string, 2: string} kind, name and description */
    private function describe(Event $task): array
    {
        $description = is_string($task->description) ? self::text($task->description) : '';
        if (! $task instanceof CallbackEvent) {
            $command = (string) $task->command;

            return [self::withoutBinaries($command) === $command ? 'exec' : 'command', self::commandName($command), $description];
        }
        // Schedule::job() names its task after the job's class.
        if ($description !== '' && self::isClassName($description) && class_exists($description)) {
            return ['job', ltrim($description, '\\'), ''];
        }
        $callback = (fn () => $this->callback)->call($task);
        if (is_array($callback) && isset($callback[0], $callback[1]) && is_string($callback[1])) {
            $callback = (is_object($callback[0]) ? get_class($callback[0]) : $callback[0]) . '@' . $callback[1];
        }
        if (is_object($callback) && ! $callback instanceof \Closure) {
            $callback = get_class($callback);
        }
        if (is_string($callback) && preg_match('/^[A-Za-z0-9_\\\\:@]{1,255}$/', $callback)) {
            return ['call', ltrim($callback, '\\'), $description];
        }
        if ($description === '' && $callback instanceof \Closure) {
            $at = new \ReflectionFunction($callback);
            $file = str_replace('\\', '/', (string) $at->getFileName());
            $base = str_replace('\\', '/', base_path()) . '/';
            $description = (str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file)) . ':' . $at->getStartLine();
        }

        return ['call', 'Closure', $description];
    }

    /** What a command line runs: the artisan command, or the program. */
    private static function commandName(string $command): string
    {
        $short = self::withoutBinaries($command);
        if ($short === $command) {
            return $command === '' ? 'callback' : self::program($command);
        }
        $name = strtok($short, ' ');

        return is_string($name) && preg_match('/^[A-Za-z0-9:_.-]{1,128}$/', $name) ? $name : 'command';
    }

    /** An artisan command line without the PHP and artisan paths; others are returned as they are. */
    private static function withoutBinaries(string $command): string
    {
        $prefix = Application::formatCommandString('');

        return str_starts_with($command, $prefix) ? substr($command, strlen($prefix)) : $command;
    }

    /** The program a shell command starts, without its path; "shell" when that isn't plain. */
    private static function program(string $command): string
    {
        if (preg_match('/^\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s"\']+))(?:\s|$)/', $command, $m)) {
            $name = basename(str_replace('\\', '/', end($m)));
            if (preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $name)) {
                return $name;
            }
        }

        return 'shell';
    }

    /** A description, on one line and without email addresses. */
    private static function text(string $s): string
    {
        $s = trim((string) preg_replace(['/\s+/u', '/[^\s@]+@[^\s@]+\.[^\s@]+/'], [' ', '[redacted]'], $s));

        return mb_strcut($s, 0, 200);
    }

    private static function isClassName(string $s): bool
    {
        return strlen($s) <= 255 && preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*$/', $s) === 1;
    }

    private function ignored(Event $task): bool
    {
        [, $name] = $this->describe($task);
        foreach ($this->ignore as $pattern) {
            if (fnmatch($pattern, $name, FNM_NOESCAPE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Laravel fires the same event when a condition stops a task and when
     * another server got to it first (onOneServer), and the other server
     * reports that run. With no conditions of its own it can only be the
     * latter, or an overlap, which can't be told apart here.
     */
    private function ranElsewhere(Event $task): bool
    {
        if (! $task->onOneServer) {
            return false;
        }
        $conditions = (fn () => count($this->filters) + count($this->rejects))->call($task);

        return $conditions - ($task->withoutOverlapping ? 1 : 0) <= 0; // withoutOverlapping adds one
    }

    /** Seconds between two runs, 0 when unknown. */
    private function interval(Event $task): int
    {
        try {
            $now = Date::now();

            return $task->nextRunDate($now, 1)->getTimestamp() - $task->nextRunDate($now)->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function timezoneOf(Event $task): string
    {
        $timezone = $task->timezone ?: $this->timezone;

        return $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone;
    }

    /** Whether to send the schedule now. Every scheduler run is a new process, so a file remembers. */
    private function due(array $keys): bool
    {
        $hash = self::shortHash(implode(',', $keys));
        $now = time();
        [$sent, $at] = explode(' ', (string) @file_get_contents($this->marker)) + ['', '0'];
        if ($sent === $hash && $now - (int) $at < self::RESEND && $now >= (int) $at) {
            return false;
        }
        if (@file_put_contents($this->marker, $hash . ' ' . $now, LOCK_EX) === false) {
            return (int) date('i') === 0; // no temp directory: once an hour, not every minute
        }

        return true;
    }

    private static function timestamp(float $at): string
    {
        return \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $at), new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
