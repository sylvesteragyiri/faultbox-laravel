<?php

namespace Faultbox\Laravel;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A server-sent events response that can't hold an Octane worker for ever.
 * PHP only notices that the browser has gone when it writes, so this sends a
 * heartbeat, checks the connection after every write, and ends the stream
 * after its lifetime. The browser's EventSource then reconnects by itself.
 *
 * @internal Use Faultbox::stream().
 */
final class EventStream
{
    /**
     * @param callable(): (string|array|false|null) $poll the next message, null for none yet, false to end
     * @param \Closure(string): void $ended told why the stream ended
     * @param (\Closure(string): bool)|null $write false once the client is gone (tests)
     * @param (\Closure(): float)|null $clock
     * @param (\Closure(float): void)|null $sleep
     */
    public static function response(
        callable $poll,
        \Closure $ended,
        float $interval = 1.0,
        float $heartbeat = 15.0,
        float $lifetime = 300.0,
        ?\Closure $write = null,
        ?\Closure $clock = null,
        ?\Closure $sleep = null,
    ): StreamedResponse {
        $write ??= self::write(...);
        $clock ??= static fn (): float => microtime(true);
        $sleep ??= static fn (float $seconds) => usleep((int) ($seconds * 1_000_000));
        $interval = max(0.01, $interval);

        return new StreamedResponse(static function () use ($poll, $ended, $interval, $heartbeat, $lifetime, $write, $clock, $sleep) {
            $started = $wrote = $clock();
            if (! $write("retry: 1000\n\n")) {
                $ended(OctaneMonitor::CLIENT_GONE);

                return;
            }
            while (true) {
                $message = $poll();
                if ($message === false) {
                    $ended(OctaneMonitor::COMPLETED);

                    return;
                }
                $now = $clock();
                $frame = match (true) {
                    $message !== null => self::frame($message),
                    $now - $wrote >= $heartbeat => ": heartbeat\n\n",
                    default => null,
                };
                if ($frame !== null) {
                    $wrote = $now;
                    if (! $write($frame)) {
                        $ended(OctaneMonitor::CLIENT_GONE);

                        return;
                    }
                }
                if ($lifetime > 0 && $now - $started >= $lifetime) {
                    $ended(OctaneMonitor::LIFETIME);

                    return;
                }
                if ($message === null) {
                    $sleep($interval);
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no', // nginx would hold messages back
        ]);
    }

    private static function frame(string|array $message): string
    {
        $data = is_array($message) ? json_encode($message, JSON_THROW_ON_ERROR) : $message;

        return 'data: ' . implode("\ndata: ", preg_split('/\r\n|\r|\n/', $data)) . "\n\n";
    }

    private static function write(string $frame): bool
    {
        echo $frame;
        while (ob_get_level() > 0 && @ob_end_flush()) {
            // Send it now, not when a buffer is full.
        }
        flush();

        return connection_aborted() === 0;
    }
}
