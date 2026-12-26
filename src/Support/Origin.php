<?php

namespace Faultbox\Laravel\Support;

/**
 * The line of the app that led to where it's asked, such as
 * app/Models/User.php:42. Arguments are never read.
 *
 * @internal
 */
final class Origin
{
    /** @param string $basePath the app's directory */
    public static function find(string $basePath): ?string
    {
        $base = rtrim(str_replace('\\', '/', $basePath), '/') . '/';
        $package = str_replace('\\', '/', dirname(__DIR__)) . '/';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 100) as $frame) {
            $file = str_replace('\\', '/', $frame['file'] ?? '');
            $line = ':' . ($frame['line'] ?? 0);
            if (preg_match('~/[0-9a-f]{32,128}\.php$~D', $file) === 1) { // a compiled Blade view
                [$file, $line] = [self::bladeSource($frame['file']), '']; // the compiled line says nothing
            }
            if (! str_starts_with($file, $base) || str_contains($file, '/vendor/') || str_starts_with($file, $package)) {
                continue;
            }
            $file = substr($file, strlen($base));
            if ($file === 'artisan' || $file === 'public/index.php') {
                continue;
            }

            return preg_match('/^[^\s\p{C}:\/\\\\?#][^\p{C}:\\\\?#]*$/uD', $file) === 1 && strlen($file . $line) <= 255 ? $file . $line : null;
        }

        return null;
    }

    /** Blade ends a compiled view with a comment naming its source. */
    private static function bladeSource(string $file): string
    {
        $tail = @file_get_contents($file, false, null, max(0, (int) @filesize($file) - 1024));

        return is_string($tail) && preg_match('~/\*\*PATH (.+?) ENDPATH\*\*/~', $tail, $m) === 1 ? str_replace('\\', '/', $m[1]) : '';
    }
}
