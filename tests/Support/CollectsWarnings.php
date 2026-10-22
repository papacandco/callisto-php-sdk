<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests\Support;

/**
 * Run a callable while recording the E_USER_WARNINGs it emits.
 */
trait CollectsWarnings
{
    /**
     * @template T
     * @param callable(): T $fn
     * @return array{0: T, 1: list<string>} the callable's result and the warnings
     */
    private static function collectWarnings(callable $fn): array
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            $result = $fn();
        } finally {
            restore_error_handler();
        }

        return [$result, $warnings];
    }
}
