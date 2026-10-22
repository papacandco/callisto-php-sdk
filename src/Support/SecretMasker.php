<?php

declare(strict_types=1);

namespace Callisto\Sdk\Support;

/**
 * Pattern masking for what the error reporter sends: the source window around
 * each frame (SDK-02) and the inbound request's query string and headers
 * (SDK-03, SDK-09). The secret part is replaced with "[Filtered]"; the rest of
 * the line stays readable.
 *
 * Every regex is a plain alternation or a bounded character run, so none of
 * them can backtrack catastrophically. When PCRE fails anyway (backtrack or
 * JIT limit), the whole line is masked: the masker fails closed.
 *
 * @internal not part of the public API; the patterns are shared by every
 *           Callisto SDK and may grow without notice.
 */
final class SecretMasker
{
    public const FILTERED = '[Filtered]';

    /**
     * Key names whose value is never sent. `key` alone only counts as a whole
     * word or a `-` / `_` separated segment (`key`, `api_key`, `x-key`), so
     * `keyboard` and `monkey` are left alone.
     */
    public const SENSITIVE_KEY_PATTERN = '/authoriz|authentic|auth[-_]?(?:pw|user|pass)|cookie|secret|token'
        . '|password|passwd|api[-_]?key|access[-_]?key|private[-_]?key|(?<![a-z0-9])key(?![a-z0-9])'
        . '|bearer|credential|signature|csrf|session/i';

    /** Exact header names that are always sensitive. */
    private const SENSITIVE_KEYS = [
        'authorization', 'cookie', 'set-cookie', 'proxy-authorization',
        'x-api-key', 'x-csrf-token', 'x-xsrf-token',
        'php-auth-pw', 'php-auth-user',
    ];

    private const PRIVATE_KEY_BEGIN = '/-----BEGIN [A-Z ]*PRIVATE KEY-----/';
    private const PRIVATE_KEY_END = '/-----END [A-Z ]*PRIVATE KEY-----/';

    /** A line that is nothing but a long base64 run: the body of a PEM key. */
    private const BARE_BASE64_LINE = '/^\s*[A-Za-z0-9+\/=]{40,}\s*$/';

    /**
     * `name <op> value` where op is `=>`, `=` (not `==`, `=~`) or `:` (not `::`).
     * The name may be quoted; the value is a quoted string or a bare token,
     * an auth scheme included (`Authorization: Bearer abc` masks `Bearer abc`).
     */
    private const ASSIGNMENT = '/(?<![A-Za-z0-9_$])(["\']?)([$@]?[A-Za-z_][A-Za-z0-9_.\-]*)\1'
        . '(\s*(?:=>|=(?![=~])|:(?!:))\s*)'
        . '("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|`(?:[^`\\\\]|\\\\.)*`'
        . '|(?:(?i:bearer|basic|digest|token)\s+)?[^\s\'"`,;()\[\]{}<>]++(?!\())/';

    /** Values that are code, not secrets: left as they are after a sensitive name. */
    private const NOT_A_SECRET = ['null', 'true', 'false', 'none', 'nil', 'undefined'];

    /**
     * Mask one line of text (a source line, a header or query value).
     */
    public static function maskLine(string $line): string
    {
        if ($line === '') {
            return $line;
        }
        if (preg_match(self::PRIVATE_KEY_BEGIN, $line) === 1) {
            return self::FILTERED;
        }

        $masked = preg_replace_callback(self::ASSIGNMENT, [self::class, 'maskAssignment'], $line);
        if ($masked === null) {
            return self::FILTERED;
        }

        $masked = preg_replace(
            [
                // URL credentials: keep the user, hide the password.
                '~(://[^\s/:@\'"]+):([^\s/@\'"]+)@~',
                // Bearer tokens: keep the word.
                '/\b(Bearer)\s+\S+/i',
                // Callisto keys and AWS access key ids.
                '/sk_[0-9a-fA-F]{16,}/',
                '/pk_[0-9a-fA-F]{16,}/',
                '/AKIA[0-9A-Z]{16}/',
                // Long opaque quoted strings (tokens, base64, hex): keep the quotes.
                '/(["\'])[A-Za-z0-9+\/=_\-]{40,}\1/',
            ],
            [
                '$1:' . self::FILTERED . '@',
                '$1 ' . self::FILTERED,
                self::FILTERED,
                self::FILTERED,
                self::FILTERED,
                '$1' . self::FILTERED . '$1',
            ],
            $masked,
        );

        return $masked ?? self::FILTERED;
    }

    /**
     * Mask a source window. Besides {@see maskLine} on each line, every line of
     * a PEM private key block is masked, from its BEGIN line to its END line,
     * and so is any line made only of a long base64 run (a key body whose
     * BEGIN line sits above the window).
     *
     * @param list<string> $pre
     * @param list<string> $post
     * @return array{0: list<string>, 1: string, 2: list<string>}
     */
    public static function maskSourceWindow(array $pre, string $line, array $post): array
    {
        $lines = [...$pre, $line, ...$post];
        $inKey = false;
        foreach ($lines as $i => $text) {
            $text = (string) $text;
            if (preg_match(self::PRIVATE_KEY_BEGIN, $text) === 1) {
                $inKey = preg_match(self::PRIVATE_KEY_END, $text) !== 1;
                $lines[$i] = self::FILTERED;
                continue;
            }
            if ($inKey) {
                if (preg_match(self::PRIVATE_KEY_END, $text) === 1) {
                    $inKey = false;
                }
                $lines[$i] = self::FILTERED;
                continue;
            }
            if (preg_match(self::BARE_BASE64_LINE, $text) === 1) {
                $lines[$i] = self::FILTERED;
                continue;
            }
            $lines[$i] = self::maskLine($text);
        }

        $count = count($pre);

        return [
            array_slice($lines, 0, $count),
            $lines[$count],
            array_slice($lines, $count + 1),
        ];
    }

    /**
     * Mask a header or query value whatever its key: a `Bearer …` value or a
     * `sk_…` / `pk_…` key is filtered entirely, anything else goes through
     * {@see maskLine}.
     */
    public static function maskValue(string $value): string
    {
        if (preg_match('/^\s*bearer\s/i', $value) === 1
            || preg_match('/^\s*(?:sk|pk)_[A-Za-z0-9_\-]{16,}\s*$/', $value) === 1
        ) {
            return self::FILTERED;
        }

        return self::maskLine($value);
    }

    /** Whether a header / query / attribute name must have its value filtered. */
    public static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        if (in_array($lower, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        return preg_match(self::SENSITIVE_KEY_PATTERN, $lower) === 1;
    }

    /** @param array<int, string> $m */
    private static function maskAssignment(array $m): string
    {
        [$whole, $quote, $name, $operator, $value] = $m;
        if (!self::isSensitiveKey(ltrim($name, '$@'))) {
            return $whole;
        }

        $first = $value[0] ?? '';
        if ($first === '"' || $first === "'" || $first === '`') {
            if (strlen($value) <= 2) {
                return $whole; // empty string: nothing to hide
            }

            return $quote . $name . $quote . $operator . $first . self::FILTERED . $first;
        }

        // A bare token: a variable or a keyword is code, not a secret literal.
        if ($first === '$' || in_array(strtolower($value), self::NOT_A_SECRET, true)) {
            return $whole;
        }

        return $quote . $name . $quote . $operator . self::FILTERED;
    }
}
