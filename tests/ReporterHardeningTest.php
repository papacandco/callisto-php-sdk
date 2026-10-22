<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests;

use Callisto\Sdk\Callisto;
use Callisto\Sdk\Client;
use Callisto\Sdk\ErrorReporter;
use Callisto\Sdk\Exception\ValidationException;
use Callisto\Sdk\Tests\Fixtures\LeakyCode;
use Callisto\Sdk\Tests\Support\CollectsWarnings;
use Callisto\Sdk\Tests\Support\RecordingSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pentest 2026-10-17 fixes in the error reporter: SDK-02 (masked source
 * window, opt-out), SDK-03/09 (key and value redaction, recursive), SDK-04
 * (https DSN), SDK-10 (relative frame paths).
 */
class ReporterHardeningTest extends TestCase
{
    use CollectsWarnings;

    private const DSN = 'https://app.callistosignal.com/ingest/abc?key=deadbeef';

    private RecordingSender $sender;

    protected function setUp(): void
    {
        $this->sender = new RecordingSender();
        putenv('CALLISTO_SEND_SOURCE_CONTEXT');
        putenv('CALLISTO_SEND_DEFAULT_PII');
    }

    protected function tearDown(): void
    {
        putenv('CALLISTO_SEND_SOURCE_CONTEXT');
        putenv('CALLISTO_SEND_DEFAULT_PII');
        Callisto::reset();
    }

    private function reporter(?bool $sendSourceContext = null): ErrorReporter
    {
        return new ErrorReporter(self::DSN, 'production', $this->sender, $sendSourceContext);
    }

    private function captureLeakyCode(ErrorReporter $reporter): void
    {
        try {
            LeakyCode::charge();
        } catch (RuntimeException $e) {
            $reporter->captureException($e);
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function requestBlock(array $request): array
    {
        $this->reporter()->captureException(
            new ValidationException('x'),
            'error',
            null,
            ['method' => 'GET', 'path' => '/x'] + $request,
        );

        return $this->sender->last()['request'];
    }

    // SDK-02 -------------------------------------------------------------

    public function testSourceWindowIsMasked(): void
    {
        $this->captureLeakyCode($this->reporter());

        $frame = $this->sender->last()['stacktrace'][0];
        $this->assertStringContainsString('throw new RuntimeException', $frame['context_line']);
        $window = implode("\n", [...$frame['pre_context'], $frame['context_line'], ...$frame['post_context']]);

        foreach ([
            'sk_000102030405060708090a0b0c0d0e0f1011121314151617',
            'eyJhbGciOiJIUzI1NiJ9.fake.token',
            'hunter2-fake',
            'AKIAIOSFODNN7EXAMPLE',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $window);
        }
        $this->assertStringContainsString("\$secret = '[Filtered]';", $window);
        $this->assertStringContainsString("'Authorization' => '[Filtered]'", $window);
        $this->assertStringContainsString('postgres://app:[Filtered]@db.internal', $window);
        // keyboard is not a key: left readable.
        $this->assertStringContainsString("\$keyboard = 'qwerty-layout';", $window);
    }

    public function testSourceContextCanBeTurnedOff(): void
    {
        $this->captureLeakyCode($this->reporter(sendSourceContext: false));

        foreach ($this->sender->last()['stacktrace'] as $frame) {
            $this->assertArrayNotHasKey('context_line', $frame);
            $this->assertArrayNotHasKey('pre_context', $frame);
            $this->assertArrayNotHasKey('post_context', $frame);
        }
        $this->assertSame(LeakyCode::class . '::charge', $this->sender->last()['stacktrace'][0]['function']);
    }

    /** @return array<string, array{string, bool}> */
    public static function sourceContextEnv(): array
    {
        return [
            'false' => ['false', false],
            '0' => ['0', false],
            'off' => ['off', false],
            'true' => ['true', true],
            'unset' => ['', true],
        ];
    }

    #[DataProvider('sourceContextEnv')]
    public function testSourceContextFromEnvironment(string $value, bool $expected): void
    {
        putenv($value === '' ? 'CALLISTO_SEND_SOURCE_CONTEXT' : 'CALLISTO_SEND_SOURCE_CONTEXT=' . $value);
        $reporter = $this->reporter();
        $this->assertSame($expected, $reporter->sendsSourceContext());

        $this->captureLeakyCode($reporter);
        $this->assertSame($expected, array_key_exists('context_line', $this->sender->last()['stacktrace'][0]));
    }

    public function testArgumentWinsOverEnvironment(): void
    {
        putenv('CALLISTO_SEND_SOURCE_CONTEXT=false');
        $this->assertTrue($this->reporter(sendSourceContext: true)->sendsSourceContext());
    }

    public function testClientAndFacadePassTheOptionThrough(): void
    {
        $client = new Client(clientId: 'cid', apiKey: 'key', errorDsn: self::DSN, sendSourceContext: false);
        $this->assertFalse($client->errorReporter()->sendsSourceContext());

        Callisto::init(self::DSN, sender: $this->sender, sendSourceContext: false);
        $this->assertFalse(Callisto::reporter()?->sendsSourceContext());
    }

    // SDK-03 / SDK-09 ----------------------------------------------------

    public function testKeyQueryAndHeaderNamesAreRedacted(): void
    {
        $req = $this->requestBlock([
            'query' => [
                'key' => 'k-1',
                'access_key' => 'ak-1',
                'private_key' => 'pk-1',
                'signature' => 'sig-1',
                'credential' => 'cred-1',
                'keyboard' => 'azerty',
                'monkey' => 'banana',
            ],
            'headers' => [
                'x-access-key' => 'ak-2',
                'x-key' => 'k-2',
                'bearer' => 'b-2',
                'accept' => 'text/html',
            ],
        ]);

        foreach (['key', 'access_key', 'private_key', 'signature', 'credential'] as $name) {
            $this->assertSame('[Filtered]', $req['query_string'][$name], $name);
        }
        $this->assertSame('azerty', $req['query_string']['keyboard']);
        $this->assertSame('banana', $req['query_string']['monkey']);
        $this->assertSame('[Filtered]', $req['headers']['X-Access-Key']);
        $this->assertSame('[Filtered]', $req['headers']['X-Key']);
        $this->assertSame('[Filtered]', $req['headers']['Bearer']);
        $this->assertSame('text/html', $req['headers']['Accept']);
    }

    public function testSecretShapedValuesAreRedactedWhateverTheKey(): void
    {
        $req = $this->requestBlock([
            'query' => [
                'ref' => 'sk_000102030405060708090a0b0c0d0e0f1011121314151617',
                'client' => 'pk_00112233445566778899aabbccddeeff',
                'page' => '2',
            ],
            'headers' => [
                'x-upstream' => 'Bearer upstream-token-1',
                'x-forwarded-auth' => ['Bearer a', 'ok'],
            ],
        ]);

        $this->assertSame('[Filtered]', $req['query_string']['ref']);
        $this->assertSame('[Filtered]', $req['query_string']['client']);
        $this->assertSame('2', $req['query_string']['page']);
        $this->assertSame('[Filtered]', $req['headers']['X-Upstream']);
        $this->assertSame('[Filtered], ok', $req['headers']['X-Forwarded-Auth']);
    }

    public function testRedactionIsRecursive(): void
    {
        $req = $this->requestBlock([
            'query' => [
                // a[password]=x&a[page]=3&a[deep][token]=y
                'a' => ['password' => 'p-1', 'page' => '3', 'deep' => ['token' => 't-1', 'ok' => 'fine']],
                // filter={"token":"x","nested":{"api_key":"k"},"q":"shoes"}
                'filter' => '{"token":"t-2","nested":{"api_key":"k-2"},"q":"shoes"}',
                'list' => ['plain', ['secret' => 's-3']],
            ],
        ]);

        $a = json_decode($req['query_string']['a'], true);
        $this->assertSame(
            ['password' => '[Filtered]', 'page' => '3', 'deep' => ['token' => '[Filtered]', 'ok' => 'fine']],
            $a,
        );
        $filter = json_decode($req['query_string']['filter'], true);
        $this->assertSame(['token' => '[Filtered]', 'nested' => ['api_key' => '[Filtered]'], 'q' => 'shoes'], $filter);
        $this->assertSame(['plain', ['secret' => '[Filtered]']], json_decode($req['query_string']['list'], true));

        $encoded = (string) json_encode(ReporterTest::withoutSource($this->sender->last()));
        foreach (['p-1', 't-1', 't-2', 'k-2', 's-3'] as $secret) {
            $this->assertStringNotContainsString('"' . $secret . '"', $encoded);
            $this->assertStringNotContainsString($secret . '\\"', $encoded);
        }
    }

    public function testUrlCredentialsAreMasked(): void
    {
        $req = $this->requestBlock(['url' => 'https://admin:hunter2@host/orders?token=abc']);
        $this->assertSame('https://admin:[Filtered]@host/orders', $req['url']);
    }

    // SDK-04 -------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function acceptedDsns(): array
    {
        return [
            'https' => ['https://ingest.callistosignal.com/apps/1?key=ab'],
            'http localhost' => ['http://localhost:8080/apps/1?key=ab'],
            'http 127.0.0.1' => ['http://127.0.0.1/apps/1?key=ab'],
            'http ::1' => ['http://[::1]:8080/apps/1?key=ab'],
            'http *.localhost' => ['http://ingest.callisto.localhost/apps/1?key=ab'],
        ];
    }

    #[DataProvider('acceptedDsns')]
    public function testHttpsOrLocalHttpDsnIsAccepted(string $dsn): void
    {
        [$reporter, $warnings] = self::collectWarnings(fn () => new ErrorReporter($dsn, null, $this->sender));
        $this->assertTrue($reporter->isEnabled());
        $this->assertSame([], $warnings);
    }

    /** @return array<string, array{string}> */
    public static function insecureDsns(): array
    {
        return [
            'http remote' => ['http://ingest.callistosignal.com/apps/1?key=deadbeef'],
            'http lookalike' => ['http://localhost.evil.com/apps/1?key=deadbeef'],
            'http private ip' => ['http://10.0.0.5/apps/1?key=deadbeef'],
        ];
    }

    #[DataProvider('insecureDsns')]
    public function testPlainHttpDsnDisablesTheReporterWithOneWarning(string $dsn): void
    {
        [$reporter, $warnings] = self::collectWarnings(fn () => new ErrorReporter($dsn, null, $this->sender));

        $this->assertFalse($reporter->isEnabled());
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('https', $warnings[0]);
        $this->assertStringNotContainsString('deadbeef', $warnings[0]);

        $reporter->captureException(new RuntimeException('x'));
        $this->assertSame([], $this->sender->payloads);
    }

    public function testClientWithHttpDsnDoesNotThrow(): void
    {
        [$client, $warnings] = self::collectWarnings(
            static fn () => new Client(clientId: 'cid', apiKey: 'key', errorDsn: 'http://ingest.example.com/apps/1?key=ab')
        );
        $this->assertFalse($client->errorReporter()->isEnabled());
        $this->assertCount(1, $warnings);
    }

    // SDK-10 -------------------------------------------------------------

    public function testEveryFramePathIsRelativeToTheProjectRoot(): void
    {
        $this->captureLeakyCode($this->reporter());

        $root = dirname(__DIR__) . '/';
        $frames = $this->sender->last()['stacktrace'];
        $this->assertSame('tests/Fixtures/LeakyCode.php', $frames[0]['file']);
        $this->assertSame('tests/ReporterHardeningTest.php', $frames[1]['file']);
        foreach ($frames as $frame) {
            if ($frame['file'] !== null) {
                $this->assertStringStartsNotWith($root, $frame['file']);
                $this->assertStringStartsNotWith('/', $frame['file'], 'frames under the project root are relative');
            }
        }
    }
}
