<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests;

use Callisto\Sdk\Client;
use Callisto\Sdk\Logs\Logger;
use Callisto\Sdk\Tests\Support\CollectsWarnings;
use Callisto\Sdk\Tests\Support\RecordingLogsSender;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pentest 2026-10-17: SDK-04 (https-only logs endpoint) and SDK-05 (the
 * messaging client never throws because of the logs settings; the standalone
 * Logger still fails fast).
 */
class LogsConfigurationTest extends TestCase
{
    use CollectsWarnings;

    private const PK = LoggerTest::PK;
    private const SK = LoggerTest::SK;

    private const ENV = [
        'CALLISTO_LOGS_ACCESS_KEY', 'CALLISTO_LOGS_SECRET', 'CALLISTO_LOGS_ENDPOINT',
        'CALLISTO_CLIENT_ID', 'CALLISTO_API_KEY',
    ];

    private RecordingLogsSender $sender;

    protected function setUp(): void
    {
        $this->clearEnv();
        $this->sender = new RecordingLogsSender();
    }

    protected function tearDown(): void
    {
        $this->clearEnv();
    }

    private function clearEnv(): void
    {
        foreach (self::ENV as $name) {
            putenv($name);
        }
    }

    // SDK-04 -------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function acceptedEndpoints(): array
    {
        return [
            'https' => ['https://logs.callistosignal.com/v1/logs'],
            'http localhost' => ['http://localhost:4318/v1/logs'],
            'http 127.0.0.1' => ['http://127.0.0.1:4318/v1/logs'],
            'http ::1' => ['http://[::1]:4318/v1/logs'],
            'http *.localhost' => ['http://logs.callisto.localhost/v1/logs'],
            'uppercase scheme and host' => ['HTTP://LOCALHOST:4318/v1/logs'],
        ];
    }

    #[DataProvider('acceptedEndpoints')]
    public function testHttpsOrLocalHttpEndpointIsAccepted(string $endpoint): void
    {
        $logger = new Logger(accessKey: self::PK, secret: self::SK, endpoint: $endpoint, sender: $this->sender);
        $logger->info('x');
        $logger->flush();

        $this->assertSame($endpoint, $this->sender->requests[0]['url']);
    }

    /** @return array<string, array{string}> */
    public static function insecureEndpoints(): array
    {
        return [
            'http remote' => ['http://logs.callistosignal.com/v1/logs'],
            'http lookalike' => ['http://localhost.evil.com/v1/logs'],
            'http private ip' => ['http://10.0.0.5:4318/v1/logs'],
            'ftp' => ['ftp://logs.test/v1/logs'],
        ];
    }

    #[DataProvider('insecureEndpoints')]
    public function testStandaloneLoggerRejectsAnInsecureEndpoint(string $endpoint): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('https');
        new Logger(accessKey: self::PK, secret: self::SK, endpoint: $endpoint, sender: $this->sender);
    }

    public function testStandaloneLoggerRejectsAnInsecureEndpointFromTheEnvironment(): void
    {
        putenv('CALLISTO_LOGS_ACCESS_KEY=' . self::PK);
        putenv('CALLISTO_LOGS_SECRET=' . self::SK);
        putenv('CALLISTO_LOGS_ENDPOINT=http://logs.example.com/v1/logs');

        $this->expectException(InvalidArgumentException::class);
        new Logger(sender: $this->sender);
    }

    // SDK-05 -------------------------------------------------------------

    /** @return array<string, array{array<string, string>}> */
    public static function badLogsEnvironment(): array
    {
        return [
            'half pair (key only)' => [['CALLISTO_LOGS_ACCESS_KEY' => self::PK]],
            'half pair (secret only)' => [['CALLISTO_LOGS_SECRET' => self::SK]],
            'malformed key' => [[
                'CALLISTO_LOGS_ACCESS_KEY' => 'pk_NOT-A-KEY-0011',
                'CALLISTO_LOGS_SECRET' => self::SK,
            ]],
            'malformed secret' => [[
                'CALLISTO_LOGS_ACCESS_KEY' => self::PK,
                'CALLISTO_LOGS_SECRET' => 'sk_THIS-IS-THE-SECRET-VALUE',
            ]],
            'bad endpoint' => [[
                'CALLISTO_LOGS_ACCESS_KEY' => self::PK,
                'CALLISTO_LOGS_SECRET' => self::SK,
                'CALLISTO_LOGS_ENDPOINT' => 'not a url',
            ]],
            'plain http endpoint' => [[
                'CALLISTO_LOGS_ACCESS_KEY' => self::PK,
                'CALLISTO_LOGS_SECRET' => self::SK,
                'CALLISTO_LOGS_ENDPOINT' => 'http://logs.example.com/v1/logs',
            ]],
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('badLogsEnvironment')]
    public function testClientWithBadLogsEnvironmentDoesNotThrowAndWarnsOnce(array $env): void
    {
        foreach ($env as $name => $value) {
            putenv($name . '=' . $value);
        }

        [$client, $warnings] = self::collectWarnings(
            fn () => new Client(clientId: 'cid', apiKey: 'key', logsSender: $this->sender)
        );

        $this->assertInstanceOf(Client::class, $client);
        $this->assertFalse($client->logs->isEnabled());
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Callisto: logs disabled', $warnings[0]);
        foreach ($env as $value) {
            if (str_starts_with($value, 'pk_') || str_starts_with($value, 'sk_')) {
                $this->assertStringNotContainsString($value, $warnings[0]);
            }
        }
        $this->assertStringNotContainsString(self::SK, $warnings[0]);
        $this->assertStringNotContainsString(self::PK, $warnings[0]);

        // The logger is a no-op, and messaging is untouched.
        $client->logs->error('x');
        $client->flush();
        $client->close();
        $this->assertSame([], $this->sender->requests);
        $this->assertInstanceOf(\Callisto\Sdk\Resource\Sms::class, $client->sms());
    }

    public function testClientWithBadLogsArgumentsDoesNotThrow(): void
    {
        [$client, $warnings] = self::collectWarnings(fn () => new Client(
            clientId: 'cid',
            apiKey: 'key',
            logsAccessKey: self::PK,
            logsSecret: 'sk_THIS-IS-THE-SECRET-VALUE',
            logsSender: $this->sender,
        ));

        $this->assertFalse($client->logs->isEnabled());
        $this->assertCount(1, $warnings);
        $this->assertStringNotContainsString('sk_THIS-IS-THE-SECRET-VALUE', $warnings[0]);
    }

    public function testDisabledLoggerIgnoresTheEnvironment(): void
    {
        putenv('CALLISTO_LOGS_ACCESS_KEY=' . self::PK);
        putenv('CALLISTO_LOGS_SECRET=' . self::SK);
        putenv('CALLISTO_LOGS_ENDPOINT=http://logs.example.com/v1/logs');

        $logger = Logger::disabled();
        $this->assertFalse($logger->isEnabled());
        $logger->info('x');
        $logger->flush();
        $this->assertSame(0, $logger->droppedCount());
    }

    public function testValidLogsEnvironmentStillEnablesTheClientLogger(): void
    {
        putenv('CALLISTO_LOGS_ACCESS_KEY=' . self::PK);
        putenv('CALLISTO_LOGS_SECRET=' . self::SK);

        [$client, $warnings] = self::collectWarnings(
            fn () => new Client(clientId: 'cid', apiKey: 'key', logsSender: $this->sender)
        );
        $this->assertTrue($client->logs->isEnabled());
        $this->assertSame([], $warnings);
    }

    public function testMissingMessagingCredentialsStillThrow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('clientId and apiKey are required');
        new Client(logsAccessKey: self::PK);
    }

    public function testWarningNeverThrowsEvenWhenTheHostConvertsWarnings(): void
    {
        putenv('CALLISTO_LOGS_ACCESS_KEY=' . self::PK);

        // Laravel-style handler: every warning becomes an ErrorException.
        set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $no, $file, $line);
        });
        try {
            $client = new Client(clientId: 'cid', apiKey: 'key', logsSender: $this->sender);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($client->logs->isEnabled());
    }
}
