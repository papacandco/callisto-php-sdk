<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests;

use Callisto\Sdk\Support\SecretMasker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pattern masker shared by the source window (SDK-02) and the request
 * redaction (SDK-03, SDK-09).
 */
class SecretMaskerTest extends TestCase
{
    /** @return array<string, array{string, string}> line => expected */
    public static function lines(): array
    {
        return [
            'callisto secret key' => [
                "\$x = foo('sk_000102030405060708090a0b0c0d0e0f1011121314151617');",
                "\$x = foo('[Filtered]');",
            ],
            'callisto access key' => [
                'call(pk_00112233445566778899aabbccddeeff);',
                'call([Filtered]);',
            ],
            'aws access key id' => [
                "use(\"AKIAIOSFODNN7EXAMPLE\");",
                "use(\"[Filtered]\");",
            ],
            'bearer keeps the word' => [
                '// sent as Bearer abc.def.ghi to the gateway',
                '// sent as Bearer [Filtered] to the gateway',
            ],
            'private key line is masked whole' => [
                "\$pem = \"-----BEGIN RSA PRIVATE KEY-----\";",
                '[Filtered]',
            ],
            'url credentials keep the user' => [
                "\$dsn = 'postgres://app:hunter2@db:5432/x';",
                "\$dsn = 'postgres://app:[Filtered]@db:5432/x';",
            ],
            'php variable assignment' => [
                "\$password = \"hunter2\";",
                "\$password = \"[Filtered]\";",
            ],
            'array arrow' => [
                "'api_key' => 'abc123',",
                "'api_key' => '[Filtered]',",
            ],
            'json colon' => [
                '{"token": "abc", "page": 2}',
                '{"token": "[Filtered]", "page": 2}',
            ],
            'env bare value' => [
                'DB_PASSWORD=hunter2',
                'DB_PASSWORD=[Filtered]',
            ],
            'header with scheme' => [
                "curl -H 'Authorization: Bearer abc.def'",
                "curl -H 'Authorization: [Filtered]'",
            ],
            'key as a whole word' => [
                "\$key = 'abc';",
                "\$key = '[Filtered]';",
            ],
            'key as a dash segment' => [
                'x-key: zzz',
                'x-key: [Filtered]',
            ],
            'named argument' => [
                "new Client(clientId: 'cid', apiKey: 'live-key');",
                "new Client(clientId: 'cid', apiKey: '[Filtered]');",
            ],
            'credential and signature' => [
                "\$credential = 'c'; \$signature = 's';",
                "\$credential = '[Filtered]'; \$signature = '[Filtered]';",
            ],
            'long opaque quoted string' => [
                "\$x = 'QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVowMTIzNDU2Nzg5';",
                "\$x = '[Filtered]';",
            ],
        ];
    }

    #[DataProvider('lines')]
    public function testMasksTheSecretPart(string $line, string $expected): void
    {
        $this->assertSame($expected, SecretMasker::maskLine($line));
    }

    /** @return array<string, array{string}> */
    public static function untouched(): array
    {
        return [
            'keyboard is not key' => ["\$keyboard = 'qwerty';"],
            'monkey is not key' => ["\$monkey = 'banana';"],
            'variable reference' => ['$this->accessKey = $accessKey;'],
            'foreach key' => ['foreach ($map as $key => $value) {'],
            'comparison' => ['if ($token === null) {'],
            'null default' => ['private ?string $token = null;'],
            'function call' => ["\$token = getenv('TOKEN');"],
            'static access' => ['return Token::class;'],
            'short quoted string' => ["\$name = 'checkout';"],
            'plain url' => ["\$url = 'https://api.callistosignal.com/v1';"],
            'empty string' => ["\$password = '';"],
        ];
    }

    #[DataProvider('untouched')]
    public function testLeavesOrdinaryCodeAlone(string $line): void
    {
        $this->assertSame($line, SecretMasker::maskLine($line));
    }

    /** @return array<string, array{string, bool}> */
    public static function keys(): array
    {
        return [
            'key' => ['key', true],
            'api_key' => ['api_key', true],
            'x-key' => ['x-key', true],
            'KEY uppercase' => ['KEY', true],
            'access_key' => ['access_key', true],
            'x-access-key' => ['x-access-key', true],
            'accessKey' => ['accessKey', true],
            'private-key' => ['private-key', true],
            'privatekey' => ['privatekey', true],
            'bearer' => ['bearer', true],
            'credentials' => ['credentials', true],
            'x-signature' => ['X-Signature', true],
            'token' => ['token', true],
            'authorization' => ['Authorization', true],
            'keyboard' => ['keyboard', false],
            'monkey' => ['monkey', false],
            'keys' => ['keys', false],
            'page' => ['page', false],
            'accept' => ['Accept', false],
        ];
    }

    #[DataProvider('keys')]
    public function testSensitiveKeyPattern(string $key, bool $sensitive): void
    {
        $this->assertSame($sensitive, SecretMasker::isSensitiveKey($key), $key);
    }

    public function testValuesShapedLikeSecretsAreFilteredWhole(): void
    {
        $this->assertSame('[Filtered]', SecretMasker::maskValue('Bearer abc'));
        $this->assertSame('[Filtered]', SecretMasker::maskValue('bearer abc'));
        $this->assertSame('[Filtered]', SecretMasker::maskValue('sk_000102030405060708090a0b0c0d0e0f1011121314151617'));
        $this->assertSame('[Filtered]', SecretMasker::maskValue('pk_00112233445566778899aabbccddeeff'));
        $this->assertSame('[Filtered]', SecretMasker::maskValue('sk_live_abcdefghijklmnop1234'));
        $this->assertSame('2', SecretMasker::maskValue('2'));
        $this->assertSame('text/html', SecretMasker::maskValue('text/html'));
        // An embedded key is masked in place.
        $this->assertSame('use [Filtered] here', SecretMasker::maskValue('use sk_00112233445566778899aabbccddeeff here'));
    }

    public function testPrivateKeyBlockIsMaskedAcrossTheWindow(): void
    {
        [$pre, $line, $post] = SecretMasker::maskSourceWindow(
            ['$a = 1;', '$pem = <<<PEM', '-----BEGIN PRIVATE KEY-----', 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7'],
            'c2hvcnQ=',
            ['-----END PRIVATE KEY-----', 'PEM;', 'throw $e;'],
        );

        $this->assertSame(['$a = 1;', '$pem = <<<PEM', '[Filtered]', '[Filtered]'], $pre);
        $this->assertSame('[Filtered]', $line);
        $this->assertSame(['[Filtered]', 'PEM;', 'throw $e;'], $post);
    }

    public function testKeyBodyWhoseBeginLineIsAboveTheWindowIsMasked(): void
    {
        [$pre, $line] = SecretMasker::maskSourceWindow(
            ['MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7'],
            'throw $e;',
            [],
        );

        $this->assertSame(['[Filtered]'], $pre);
        $this->assertSame('throw $e;', $line);
    }
}
