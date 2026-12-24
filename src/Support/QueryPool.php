<?php

namespace Faultbox\Laravel\Support;

/**
 * Pools noted queries across processes, like RequestPool: every request
 * appends a few short lines, and the process that finds the pool due takes
 * everything. Statements are long and the same in every request, so each is
 * written once and referred to by its number after that.
 *
 * The file starts with the time it was last emptied, then a fixed area with a
 * hash of each statement in the order of their numbers, then the lines.
 */
final class QueryPool
{
    /** Past this size the pool is due whatever the time, so it can't grow without limit. */
    private const MAX_BYTES = 4 << 20;

    private const TIME_BYTES = 18;

    private const HASH_BYTES = 8;

    /** Numbers in all, and those left for statements before the rest count as "(other)". */
    private const SLOTS = 2_048;

    private const SHAPES = 2_000;

    private const START = self::TIME_BYTES + self::SLOTS * self::HASH_BYTES;

    public function __construct(private readonly string $path, private readonly float $interval)
    {
    }

    /**
     * Adds notes. Returns every pooled line when they're due (and empties the
     * pool), an empty list otherwise. A statement's line, ["s", connection,
     * statement], comes before the notes that refer to it.
     *
     * @param  list<array{0: string, 1: string}>  $shapes connection and statement
     * @param  list<array>  $notes see QueryMonitor::drain()
     * @return iterable<array>
     *
     * @throws \RuntimeException when the pool file can't be used
     */
    public function add(array $shapes, array $notes, float $now): iterable
    {
        if ($this->interval <= 0) { // pooling off: send with every flush
            return [...array_map(static fn (array $s) => ['s', ...$s], $shapes), ...$notes];
        }
        $pooled = $this->append($shapes, $notes, $now);

        return $pooled === null ? [] : self::decode($pooled);
    }

    private function append(array $shapes, array $notes, float $now): ?string
    {
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new \RuntimeException('The pool file cannot be opened.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new \RuntimeException('The pool file cannot be locked.');
            }
            $size = (int) (fstat($handle)['size'] ?? 0);
            if ($size < self::START) { // new, or cut short by a full disk
                self::reset($handle, $now);
                $size = self::START;
            }
            rewind($handle);
            $head = (string) stream_get_contents($handle, self::START);
            $since = (float) $head;
            $known = substr($head, self::TIME_BYTES);
            $used = intdiv(strlen(rtrim($known, "\0")) + self::HASH_BYTES - 1, self::HASH_BYTES);
            [$lines, $hashes] = self::lines($shapes, $notes, $known, $used);

            // A pool from the future means the clock moved back: send it.
            if ($now - $since < $this->interval && $now >= $since && $size + strlen($lines) <= self::MAX_BYTES) {
                fseek($handle, 0, SEEK_END);
                fwrite($handle, $lines);
                if ($hashes !== '') { // last: a number without its statement would be worse than the reverse
                    fseek($handle, self::TIME_BYTES + $used * self::HASH_BYTES);
                    fwrite($handle, $hashes);
                }

                return null;
            }
            // Read and emptied under one lock, so no other process's line is lost.
            $pooled = (string) stream_get_contents($handle);
            self::reset($handle, $now);

            return $pooled . $lines;
        } finally {
            fclose($handle); // also unlocks
        }
    }

    /** @param resource $handle */
    private static function reset($handle, float $now): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, str_pad(sprintf('%.6F', $now), self::TIME_BYTES - 1) . "\n");
        ftruncate($handle, self::START); // the rest is zeros
        fflush($handle);
    }

    /**
     * The notes with the pool's numbers, after the statements it didn't have.
     *
     * @return array{0: string, 1: string} lines, and the hashes to add
     */
    private static function lines(array $shapes, array $notes, string $known, int $used): array
    {
        $lines = $hashes = '';
        $number = static function (string $connection, string $sql) use (&$number, &$lines, &$hashes, &$known, &$used): int {
            $hash = hash('xxh64', $connection . "\0" . $sql, true);
            for ($at = 0; ($at = strpos($known, $hash, $at)) !== false; $at++) {
                if ($at % self::HASH_BYTES === 0) {
                    return intdiv($at, self::HASH_BYTES);
                }
            }
            if ($used >= self::SHAPES && ($sql !== SqlShape::OTHER || $used >= self::SLOTS - 1) && $connection . $sql !== SqlShape::OTHER . SqlShape::OTHER) {
                return $number($sql === SqlShape::OTHER ? SqlShape::OTHER : $connection, SqlShape::OTHER);
            }
            $known = substr_replace($known, $hash, $used * self::HASH_BYTES, self::HASH_BYTES);
            $hashes .= $hash;
            $lines .= self::line(['s', $connection, $sql]);

            return $used++;
        };
        $numbers = array_map(static fn (array $s) => $number($s[0], $s[1]), $shapes);
        foreach ($notes as $note) {
            switch ($note[0]) {
                case 'q':
                    foreach ($note[2] as $i => $total) {
                        $note[2][$i][0] = $numbers[$total[0]];
                    }
                    break;
                case 'r':
                case 'x':
                    $note[2] = $numbers[$note[2]];
            }
            $lines .= self::line($note);
        }

        return [$lines, $hashes];
    }

    private static function line(array $line): string
    {
        return json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    /** One line at a time, so a busy minute isn't in memory twice. */
    private static function decode(string $pooled): \Generator
    {
        for ($from = 0; ($to = strpos($pooled, "\n", $from)) !== false; $from = $to + 1) {
            $line = json_decode(substr($pooled, $from, $to - $from), true);
            if (is_array($line)) {
                yield $line;
            }
        }
    }
}
