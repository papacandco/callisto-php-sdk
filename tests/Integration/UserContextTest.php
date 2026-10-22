<?php

declare(strict_types=1);

namespace Callisto\Sdk\Tests\Integration;

use Callisto\Sdk\ErrorReporter;
use Callisto\Sdk\Framework\Bowphp\CallistoErrorHandler;
use Callisto\Sdk\Framework\Laravel\CallistoServiceProvider;
use Callisto\Sdk\Framework\Symfony\CallistoExceptionListener;
use Callisto\Sdk\Integration\CallistoIntegration;
use Callisto\Sdk\Tests\Support\RecordingSender;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Pentest 2026-10-17: SDK-06 (no user leaks from one request to the next in a
 * persistent runtime) and SDK-13 (the user's e-mail is opt-in).
 */
class UserContextTest extends TestCase
{
    private const DSN = 'https://app.callistosignal.com/ingest/abc?key=deadbeef';

    protected function setUp(): void
    {
        putenv('CALLISTO_SEND_DEFAULT_PII');
    }

    protected function tearDown(): void
    {
        putenv('CALLISTO_SEND_DEFAULT_PII');
    }

    private function integration(RecordingSender $sender, ?bool $sendDefaultPii = null): CallistoIntegration
    {
        return CallistoIntegration::fromReporter(
            new ErrorReporter(self::DSN, 'production', $sender, null, $sendDefaultPii)
        );
    }

    private static function user(int $id, string $email): object
    {
        return new class ($id, $email) {
            public function __construct(public int $id, public string $email)
            {
            }
        };
    }

    // SDK-06 -------------------------------------------------------------

    public function testAnonymousCaptureDoesNotInheritThePreviousUser(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);

        // Request A, authenticated.
        $integration->captureUnhandled(new RuntimeException('a'), null, ['id' => '41', 'email' => 'a@example.com']);
        // Request B, anonymous, same long-lived reporter.
        $integration->captureUnhandled(new RuntimeException('b'));

        $this->assertSame(['id' => '41'], $sender->payloads[0]['user']);
        $this->assertArrayNotHasKey('user', $sender->payloads[1]);
    }

    public function testEndRequestClearsTheUser(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);
        $integration->setUser(['id' => '7']);
        $integration->endRequest();

        $integration->reporter()->captureMessage('later');
        $this->assertArrayNotHasKey('user', $sender->last());
    }

    public function testLaravelClearsTheUserWhenTheApplicationTerminates(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);
        $currentUser = self::user(41, 'a@example.com');

        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository(['services' => ['callisto' => ['dsn' => self::DSN]]]));
        $handler = new class {
            /** @var list<callable> */
            public array $callbacks = [];

            public function reportable(callable $callback): void
            {
                $this->callbacks[] = $callback;
            }
        };
        $app->instance(ExceptionHandler::class, $handler);
        $auth = new class ($currentUser) {
            public function __construct(public ?object $user)
            {
            }

            public function guard(?string $name = null): object
            {
                return new class ($this->user) {
                    public function __construct(private ?object $user)
                    {
                    }

                    public function user(): ?object
                    {
                        return $this->user;
                    }
                };
            }
        };
        $app->instance('auth', $auth);

        $provider = new CallistoServiceProvider($app);
        $provider->register();
        $app->instance(CallistoIntegration::class, $integration);
        $provider->boot();
        $this->assertCount(1, $handler->callbacks);

        // Request A: authenticated user, an error is reported.
        ($handler->callbacks[0])(new RuntimeException('a'));
        $this->assertSame(['id' => '41'], $sender->last()['user']);

        // End of request A.
        $app->terminate();
        $integration->reporter()->captureMessage('between requests');
        $this->assertArrayNotHasKey('user', $sender->last());

        // Request B: anonymous.
        $auth->user = null;
        ($handler->callbacks[0])(new RuntimeException('b'));
        $this->assertArrayNotHasKey('user', $sender->last());
    }

    public function testSymfonyReportsTheTokenUserAndClearsItOnTerminate(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);
        $tokenStorage = new class {
            public ?object $user = null;

            public function getToken(): ?object
            {
                if ($this->user === null) {
                    return null;
                }

                return new class ($this->user) {
                    public function __construct(private object $user)
                    {
                    }

                    public function getUser(): object
                    {
                        return $this->user;
                    }
                };
            }
        };
        $listener = new CallistoExceptionListener($integration, $tokenStorage);

        $tokenStorage->user = new class {
            public string $email = 'a@example.com';

            public function getUserIdentifier(): string
            {
                return 'awa';
            }
        };
        $listener->onKernelException(self::event(new RuntimeException('a')));
        $this->assertSame(['id' => 'awa'], $sender->last()['user']);

        $listener->onKernelTerminate(new \stdClass());
        $integration->reporter()->captureMessage('between requests');
        $this->assertArrayNotHasKey('user', $sender->last());

        $tokenStorage->user = null;
        $listener->onKernelException(self::event(new RuntimeException('b')));
        $this->assertArrayNotHasKey('user', $sender->last());
    }

    public function testSymfonyWithoutTokenStorageSendsNoUser(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);
        $integration->setUser(['id' => 'stale']);

        (new CallistoExceptionListener($integration))->onKernelException(self::event(new RuntimeException('x')));
        $this->assertArrayNotHasKey('user', $sender->last());
    }

    public function testBowReportsTheGivenUserAndNoneOtherwise(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);

        CallistoErrorHandler::report(new RuntimeException('a'), $integration, self::user(41, 'a@example.com'));
        $this->assertSame(['id' => '41'], $sender->last()['user']);

        CallistoErrorHandler::report(new RuntimeException('b'), $integration);
        $this->assertArrayNotHasKey('user', $sender->last());
    }

    // SDK-13 -------------------------------------------------------------

    public function testEmailIsNotSentByDefault(): void
    {
        $sender = new RecordingSender();
        $integration = $this->integration($sender);
        $this->assertFalse($integration->reporter()->sendsDefaultPii());

        $integration->captureUnhandled(
            new RuntimeException('x'),
            null,
            CallistoIntegration::user(self::user(41, 'a@example.com')),
        );

        $this->assertSame(['id' => '41'], $sender->last()['user']);
        // The source windows quote this test's own literal: leave them out.
        $this->assertStringNotContainsString(
            'a@example.com',
            (string) json_encode(\Callisto\Sdk\Tests\ReporterTest::withoutSource($sender->last())),
        );
    }

    public function testEmailOnlyUserSendsNoUserByDefault(): void
    {
        $sender = new RecordingSender();
        $this->integration($sender)->captureUnhandled(new RuntimeException('x'), null, ['email' => 'a@example.com']);
        $this->assertArrayNotHasKey('user', $sender->last());
    }

    public function testEmailIsSentWithSendDefaultPii(): void
    {
        $sender = new RecordingSender();
        $this->integration($sender, sendDefaultPii: true)->captureUnhandled(
            new RuntimeException('x'),
            null,
            ['id' => '41', 'email' => 'a@example.com'],
        );
        $this->assertSame(['id' => '41', 'email' => 'a@example.com'], $sender->last()['user']);
    }

    public function testSendDefaultPiiFromEnvironment(): void
    {
        putenv('CALLISTO_SEND_DEFAULT_PII=true');
        $sender = new RecordingSender();
        $integration = CallistoIntegration::fromReporter(new ErrorReporter(self::DSN, null, $sender));
        $this->assertTrue($integration->reporter()->sendsDefaultPii());

        $integration->captureUnhandled(new RuntimeException('x'), null, ['id' => '41', 'email' => 'a@example.com']);
        $this->assertSame('a@example.com', $sender->last()['user']['email']);
    }

    public function testExplicitSetUserIsSentAsGiven(): void
    {
        // A user the application sets itself is its own decision.
        $sender = new RecordingSender();
        $integration = $this->integration($sender);
        $integration->setUser(['id' => '41', 'email' => 'a@example.com']);
        $integration->reporter()->captureMessage('x');
        $this->assertSame(['id' => '41', 'email' => 'a@example.com'], $sender->last()['user']);
    }

    private static function event(Throwable $e): object
    {
        return new class ($e) {
            public function __construct(private Throwable $throwable)
            {
            }

            public function getThrowable(): Throwable
            {
                return $this->throwable;
            }
        };
    }
}
