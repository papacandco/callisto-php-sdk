<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests;

use Callisto\Sdk\Logs\Logger;
use Callisto\Sdk\Tests\Support\RecordingLogsSender;
use PHPUnit\Framework\TestCase;

/**
 * At most Logger::MAX_VALUES_PER_RECORD encoded values per record, across all
 * attributes and nesting levels, so a small structure that reuses one big
 * array at every level cannot blow up the encoder.
 */
class LoggerBudgetTest extends TestCase
{
    private RecordingLogsSender $sender;

    protected function setUp(): void
    {
        $this->sender = new RecordingLogsSender();
    }

    private function logger(): Logger
    {
        return new Logger(
            accessKey: LoggerTest::PK,
            secret: LoggerTest::SK,
            endpoint: 'https://logs.test/v1/logs',
            sender: $this->sender,
        );
    }

    /**
     * Encoded values in a list of {key, value} attributes: every AnyValue,
     * containers included; a stringified container counts what it holds.
     *
     * @param list<array{key: string, value: array<string, mixed>}> $attributes
     */
    private static function countAttributes(array $attributes): int
    {
        $n = 0;
        foreach ($attributes as $kv) {
            $n += self::countAny($kv['value']);
        }

        return $n;
    }

    /** @param array<string, mixed> $any */
    private static function countAny(array $any): int
    {
        if (isset($any['arrayValue'])) {
            $n = 1;
            foreach ($any['arrayValue']['values'] as $v) {
                $n += $v === [] ? 1 : self::countAny($v);
            }

            return $n;
        }
        if (isset($any['kvlistValue'])) {
            return 1 + self::countAttributes($any['kvlistValue']['values']);
        }

        return 1;
    }

    /** One 128-element array referenced 128 times at each of $levels levels. */
    private static function explosive(int $levels): array
    {
        $node = range(1, 128);
        for ($i = 1; $i < $levels; $i++) {
            $node = array_fill(0, 128, $node);
        }

        return $node;
    }

    public function testReusedArrayAtFiveLevelsEncodesQuicklyWithinTheBudget(): void
    {
        $logger = $this->logger();
        $attributes = ['a' => self::explosive(5), 'b' => self::explosive(5)];

        $start = hrtime(true);
        $logger->info('boom', $attributes);
        $logger->flush();
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $this->assertLessThan(100, $elapsedMs, 'encoding must stay well under 100 ms');
        $record = $this->sender->records()[0];
        $count = self::countAttributes($record['attributes']);
        $this->assertLessThanOrEqual(Logger::MAX_VALUES_PER_RECORD, $count);
        $this->assertGreaterThan(Logger::MAX_VALUES_PER_RECORD - 10, $count, 'the budget is used, not wasted');
        // The first attribute spent everything: the second one is dropped.
        $this->assertSame(['a'], array_column($record['attributes'], 'key'));
        $this->assertLessThan(200_000, strlen($this->sender->requests[0]['body']));
    }

    public function testTooDeepReusedStructureIsDroppedNotSerializedWhole(): void
    {
        // Eight levels: below level 5 the value would be json_encoded whole
        // (128^3 values); it does not fit the budget, so it is dropped.
        $deep = self::explosive(3);
        for ($i = 0; $i < 5; $i++) {
            $deep = ['n' => $deep];
        }
        $logger = $this->logger();

        $start = hrtime(true);
        $logger->info('deep', ['d' => $deep, 'after' => 'x']);
        $logger->flush();
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $this->assertLessThan(100, $elapsedMs);
        $body = $this->sender->requests[0]['body'];
        $this->assertLessThan(100_000, strlen($body));
        $record = $this->sender->records()[0];
        $this->assertLessThanOrEqual(Logger::MAX_VALUES_PER_RECORD, self::countAttributes($record['attributes']));
        $this->assertNotContains('after', array_column($record['attributes'], 'key'), 'later attributes are dropped');
    }

    public function testOrdinaryRecordsAreUntouched(): void
    {
        $logger = $this->logger();
        $logger->info('x', ['list' => range(1, 300), 'map' => ['a' => 1, 'b' => [true, null]], 'n' => 1]);
        $logger->flush();

        $attrs = [];
        foreach ($this->sender->records()[0]['attributes'] as $kv) {
            $attrs[$kv['key']] = $kv['value'];
        }
        $this->assertCount(300, $attrs['list']['arrayValue']['values']);
        $this->assertSame(['intValue' => '1'], $attrs['n']);
        $this->assertCount(2, $attrs['map']['kvlistValue']['values']);
    }
}
