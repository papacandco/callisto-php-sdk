<?php

declare(strict_types=1);

namespace Callisto\Sdk\Support;

use Throwable;

/**
 * Emit a configuration warning (E_USER_WARNING) without ever throwing into the
 * host: frameworks such as Laravel turn every warning into an ErrorException
 * from their error handler, which would make the SDK constructor throw.
 * Callers must never put a key, secret or DSN in the message.
 *
 * @internal
 */
final class Warning
{
    public static function emit(string $message): void
    {
        try {
            trigger_error($message, E_USER_WARNING);
        } catch (Throwable) {
            // The host's error handler converted the warning; never propagate it.
        }
    }
}
