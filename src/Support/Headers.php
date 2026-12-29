<?php

namespace Faultbox\Laravel\Support;

/**
 * Reads config('faultbox.headers'): extra headers for every delivery, for a
 * proxy in front of Faultbox. Takes "Name: value, Other: value" (as in .env)
 * or an array of names and values. An unusable header is left out, never fatal.
 */
final class Headers
{
    /** A header name. The first character is stricter than HTTP, so that "at 10:30" isn't one. */
    private const NAME = "[A-Za-z][A-Za-z0-9!#$%&'*+.^_`|~-]*";

    /** These describe the body or carry the project's key, so the package sets them. */
    private const RESERVED = [
        'connection', 'content-encoding', 'content-length', 'content-type',
        'expect', 'transfer-encoding', 'x-faultbox-key',
    ];

    /**
     * Problems name the header but never quote its value, which may be a secret.
     *
     * @return array{headers: array<string, string>, problems: list<string>}
     */
    public static function parse(mixed $config): array
    {
        if (is_string($config)) {
            // A comma or line break only separates headers when a name follows
            // it, so values may contain commas and URLs.
            $config = preg_split('/\s*[,\r\n]\s*(?=' . self::NAME . '\s*:(?!\/\/))/', trim($config, ", \t\r\n"), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $headers = $problems = [];
        $position = 0;
        foreach (is_array($config) ? $config : [] as $name => $value) {
            $position++;
            if (is_int($name) && is_string($value)) { // "Name: value"
                // Without a colon the text may be a secret on its own: don't take it for a name.
                [$name, $value] = str_contains($value, ':') ? explode(':', $value, 2) : ['', ''];
            }
            $name = trim((string) $name);
            $value = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';

            if (! preg_match('/^' . self::NAME . '$/D', $name)) {
                $problems[] = "Header $position isn't written as \"Name: value\".";
            } elseif (in_array(strtolower($name), self::RESERVED, true)) {
                $problems[] = "$name can't be changed: the package sets it.";
            } elseif ($value === '') {
                $problems[] = "$name has no value.";
            } elseif (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value)) {
                $problems[] = "$name has a line break or control character in its value.";
            } else {
                $headers[strtolower($name)] = [$name, $value];
            }
        }

        return ['headers' => array_column($headers, 1, 0), 'problems' => $problems];
    }
}
