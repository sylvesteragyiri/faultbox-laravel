<?php

namespace Faultbox\Laravel\Support;

/**
 * Turns a statement into its shape: values become "?", comments go, and
 * lists of values become one, so that queries differing only in their values
 * count as the same. Runs in the app, so no value ever leaves it.
 *
 * It knows how each database quotes. In MySQL "x" is a value and \' doesn't
 * end one; in the others "x" is a name and a backslash is only a backslash.
 */
final class SqlShape
{
    /** What isn't recognizably SQL, or is past a cap. */
    public const OTHER = '(other)';

    /** Longer statements are cut before they are read; what's cut is values in practice. */
    private const MAX_INPUT = 16 << 10;

    public const MAX_BYTES = 2_000;

    private const BACKSLASH = ['mysql', 'mariadb', 'singlestore'];

    private const KNOWN = ['mysql', 'mariadb', 'singlestore', 'pgsql', 'sqlite', 'sqlsrv'];

    /** @var array<string, string> compiled patterns by driver */
    private static array $patterns = [];

    public static function of(string $sql, string $driver): string
    {
        // Some drivers report commands that aren't SQL (MongoDB's), values included.
        if (! in_array($driver, self::KNOWN, true)
            && preg_match('/^[\s(]*(select|insert|update|delete|with|merge|replace|call|begin|create|alter|drop|truncate)\b/i', $sql) !== 1) {
            return self::OTHER;
        }
        $cut = strlen($sql) > self::MAX_INPUT;
        if ($cut) {
            $sql = substr($sql, 0, self::MAX_INPUT);
        }
        $pattern = self::$patterns[$driver] ??= self::pattern($driver);
        $sql = preg_replace_callback($pattern, static function (array $m): string {
            $token = $m[0];

            return match (true) {
                ctype_space($token[0]), ! empty($m['comment']) => ' ',
                // Only what looks like a name is kept, as on the server.
                $token[0] === '"' && empty($m['value']) => preg_match('/^"[A-Za-z0-9_$.]{1,64}"$/D', $token) === 1 ? $token : '?',
                $token[0] === '`', $token[0] === '[' => $token,
                default => '?',
            };
        }, $sql);
        if ($sql === null) {
            return self::OTHER; // PCRE gave up: rather nothing than a value
        }
        if ($cut) {
            $sql = preg_replace('/,\s*\([^()]*$/D', '', $sql) ?? self::OTHER;
        }
        foreach ([
            '/\s{2,}/' => ' ',
            '/\(\s?\?(?:\s?,\s?\?)+\s?\)/' => '(?)',                                          // in (?, ?, ?)
            '/(\((?:[^()]|\(\))*+\))(?:\s?,\s?\1)+/' => '$1',                                   // values (...), (...)
            '/(\bwhen (?:[^\s?]+ = )?\? then \?)(?: \1)+/i' => '$1',                            // case when ? then ? when ? then ?
        ] as $search => $replace) {
            $sql = preg_replace($search, $replace, $sql);
            if ($sql === null) {
                return self::OTHER;
            }
        }
        $sql = trim(mb_strcut(mb_scrub($sql, 'UTF-8'), 0, self::MAX_BYTES, 'UTF-8'));

        return $sql === '' ? self::OTHER : $sql;
    }

    /** One alternation, so that a quote in a comment, or the reverse, is read right. */
    private static function pattern(string $driver): string
    {
        $backslash = in_array($driver, self::BACKSLASH, true);
        // An unterminated literal runs to the end.
        $escaped = static fn (string $q) => $q . '(?:[^' . $q . '\\\\]|\\\\.|' . $q . $q . ')*+(?:' . $q . '|\\\\?\z)';
        $plain = static fn (string $q) => $q . '(?:[^' . $q . ']|' . $q . $q . ')*+(?:' . $q . '|\z)';
        $comments = ['(?<nested>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&nested))*+(?:\*/|\z))', '--[^\n]*'];
        if ($backslash) {
            // Without the space after it, "--" is two minus signs.
            $comments = ['/\*.*?(?:\*/|\z)', '--(?=\s|\z)[^\n]*', '\#[^\n]*'];
        }
        $prefix = '(?:(?<![\w$])(?:[xXbBnN]|[uU]&))?';
        $values = $backslash
            ? [$prefix . $escaped("'"), $escaped('"')]
            : ['(?<![\w$])[eE]' . $escaped("'"), $prefix . $plain("'")];
        if ($driver === 'pgsql') {
            $values[] = '(?<![\w$])(?<tag>\$(?:[A-Za-z_]\w*)?\$).*?(?:\k<tag>|\z)';
        }
        array_push(
            $values,
            '(?<![\w$@.\x80-\xff])(?:0[xX][0-9a-fA-F]+|(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?)', // numbers
            '(?<=[^\w$@\x80-\xff]\.)\d+',
            '(?<![:\w]):[A-Za-z_]\w*', // :name placeholders, but not ::casts
        );
        $names = [$plain('"'), $plain('`')];
        if ($driver === 'sqlsrv') {
            $names[] = '\[[^\]\n]*\]';
        }

        return '~(?<comment>' . implode('|', $comments) . ')|(?<value>' . implode('|', $values) . ')|' . implode('|', $names) . '|\s+~s';
    }
}
