<?php

namespace Faultbox\Laravel\Support;

/**
 * Pools noted requests across processes. FilePool rewrites its whole file on
 * every flush, which is too much for something every request does with
 * hundreds of routes. This one only appends a short line per request, without
 * reading the rest; the process that finds the pool due takes everything.
 *
 * The first line is the time the pool was last emptied.
 */
final class RequestPool
{
    /** Past this size the pool is due whatever the time, so it can't grow without limit. */
    private const MAX_BYTES = 2 << 20;

    /**
     * Past this size no more breakdowns are added. An app where every request
     * fails has more than enough examples by then, and would otherwise fill
     * the pool, and send it, many times a minute.
     */
    private const MAX_DETAIL_BYTES = 512 << 10;

    private const HEADER_BYTES = 18;

    public function __construct(private readonly string $path, private readonly float $interval)
    {
    }

    /**
     * Adds notes. Returns every pooled note when they're due (and empties
     * the pool), an empty list otherwise.
     *
     * @param  list<array>  $notes
     * @return iterable<array>
     *
     * @throws \RuntimeException when the pool file can't be used
     */
    public function add(array $notes, float $now): iterable
    {
        if ($this->interval <= 0) {
            return $notes; // pooling off: send with every flush
        }
        $pooled = $this->append(self::encode($notes), $now, static fn () => self::encode(array_map(static fn (array $note) => array_slice($note, 0, 7), $notes)));

        return $pooled === null ? [] : self::decode($pooled);
    }

    private static function encode(array $notes): string
    {
        $lines = '';
        foreach ($notes as $note) {
            $lines .= json_encode($note, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        }

        return $lines;
    }

    /** @param \Closure(): string $short the same lines without breakdowns */
    private function append(string $lines, float $now, \Closure $short): ?string
    {
        $handle = @fopen($this->path, 'a+b');
        if ($handle === false) {
            throw new \RuntimeException('The pool file cannot be opened.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new \RuntimeException('The pool file cannot be locked.');
            }
            $size = (int) (fstat($handle)['size'] ?? 0);
            if ($size === 0) {
                fwrite($handle, self::header($now) . $lines);

                return null;
            }
            if ($size + strlen($lines) > self::MAX_DETAIL_BYTES) {
                $lines = $short();
            }
            rewind($handle);
            $since = (float) fread($handle, self::HEADER_BYTES);
            // A pool from the future means the clock moved back: send it.
            if ($now - $since < $this->interval && $now >= $since && $size + strlen($lines) <= self::MAX_BYTES) {
                fwrite($handle, $lines);

                return null;
            }
            // Read and emptied under one lock, so no other process's line is lost.
            $pooled = (string) stream_get_contents($handle);
            ftruncate($handle, 0);
            fwrite($handle, self::header($now));

            return $pooled . $lines;
        } finally {
            fclose($handle); // also unlocks
        }
    }

    private static function header(float $now): string
    {
        return str_pad(sprintf('%.6F', $now), self::HEADER_BYTES - 1) . "\n";
    }

    /** One line at a time, so a busy minute isn't in memory twice. */
    private static function decode(string $pooled): \Generator
    {
        for ($from = 0; ($to = strpos($pooled, "\n", $from)) !== false; $from = $to + 1) {
            $note = json_decode(substr($pooled, $from, $to - $from), true);
            if (is_array($note)) {
                yield $note;
            }
        }
    }
}
