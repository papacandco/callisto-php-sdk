<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests\Fixtures;

use RuntimeException;

/**
 * Application code with secrets hard-coded around the line that throws: the
 * source window the reporter sends must not carry them (SDK-02). Every value
 * below is a fake test vector.
 */
final class LeakyCode
{
    public static function charge(): void
    {
        $secret = 'sk_000102030405060708090a0b0c0d0e0f1011121314151617';
        $headers = ['Authorization' => 'Bearer eyJhbGciOiJIUzI1NiJ9.fake.token'];
        $dsn = 'postgres://app:hunter2-fake@db.internal:5432/app';
        $aws = 'AKIAIOSFODNN7EXAMPLE';
        $keyboard = 'qwerty-layout';
        throw new RuntimeException('charge failed for ' . count($headers) . strlen($secret . $dsn . $aws . $keyboard));
    }
}
