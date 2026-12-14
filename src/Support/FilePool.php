<?php

namespace Faultbox\Laravel\Support;

/**
 * Data shared by every PHP process on the machine (or container) in one
 * small locked file, and handed to whichever process finds it due. PHP-FPM
 * keeps nothing between requests, so without this every request would send
 * its own totals. CachePool and OutgoingPool decide what goes in it.
 */
final class FilePool
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * Merges into the pool under an exclusive lock: one local file read and
     * write. Returns the pool's contents and empties it when it was last
     * emptied at least $interval seconds ago, null otherwise.
     *
     * @param  \Closure(array): array  $merge  gets the pooled data ([] when new), returns it with the additions
     * @param  \Closure(array): float  $interval  seconds between sends, given the merged data
     *
     * @throws \RuntimeException when the pool file can't be used
     */
    public function update(float $now, \Closure $merge, \Closure $interval): ?array
    {
        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('The pool file cannot be opened.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new \RuntimeException('The pool file cannot be locked.');
            }
            $data = json_decode((string) stream_get_contents($handle), true);
            if (! is_array($data) || ! is_numeric($data['since'] ?? null)) {
                $data = ['since' => $now];
            }
            $since = (float) $data['since'];
            unset($data['since']);
            $data = $merge($data);
            // A pool from the future means the clock moved back: send it.
            $due = $now - $since >= $interval($data) || $now < $since;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($due ? ['since' => $now] : ['since' => $since] + $data));
            fflush($handle);
            flock($handle, LOCK_UN);

            return $due ? $data : null;
        } finally {
            fclose($handle);
        }
    }

    /** Where a pool lives: one file per kind, Faultbox server, project key and environment. */
    public static function defaultPath(string $kind, string $key): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'faultbox-' . $kind . '-' . $key . '.json';
    }
}
