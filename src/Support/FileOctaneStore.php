<?php

namespace Faultbox\Laravel\Support;

/**
 * One small file per worker in a directory only the app's user can read. The
 * default store: it needs nothing installed, but faultbox:flush must run on
 * the same machine (or container) as Octane.
 */
final class FileOctaneStore implements OctaneStore
{
    public function __construct(private readonly string $directory)
    {
    }

    public static function defaultDirectory(string $key): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'faultbox-octane-' . $key;
    }

    public function put(string $id, array $record): void
    {
        $json = json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE);
        $path = $this->path($id);
        if ($json === false) {
            throw new \RuntimeException('The Octane worker record cannot be encoded.');
        }
        if (@file_put_contents($path, $json, LOCK_EX) !== false) {
            return;
        }
        // First use, or something cleaned the temp directory.
        if ((! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory))
            || @file_put_contents($path, $json, LOCK_EX) === false) {
            throw new \RuntimeException('The Octane worker record cannot be written.');
        }
    }

    public function get(string $id): ?array
    {
        $handle = @fopen($this->path($id), 'r');
        if ($handle === false) {
            return null;
        }
        try {
            flock($handle, LOCK_SH); // never read a half-written record
            $record = json_decode((string) stream_get_contents($handle), true);
        } finally {
            fclose($handle);
        }

        return is_array($record) ? $record : null;
    }

    public function all(): array
    {
        $records = [];
        foreach (@scandir($this->directory) ?: [] as $file) {
            $id = basename($file, '.json');
            if ($id !== $file && Uuid::valid($id) && ($record = $this->get($id)) !== null) {
                $records[$id] = $record;
            }
        }

        return $records;
    }

    public function forget(string $id): void
    {
        @unlink($this->path($id));
    }

    private function path(string $id): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $id . '.json';
    }
}
