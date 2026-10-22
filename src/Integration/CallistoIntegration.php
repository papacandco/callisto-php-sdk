<?php

declare(strict_types=1);

namespace Callisto\Sdk\Integration;

use Callisto\Sdk\Error\Sender;
use Callisto\Sdk\ErrorReporter;
use Throwable;

/**
 * Framework-neutral glue between a framework's exception pipeline and the
 * {@see ErrorReporter}. The per-framework bridges (Laravel service provider,
 * Symfony listener, BowPHP middleware) are thin shells that catch a throwable,
 * read the inbound request, and hand it here — so all the real decisions
 * (what's worth reporting, how to attach request/user) live in one tested place.
 *
 * Error reporting is decoupled from the API client: an app can enable it with
 * just a DSN (CALLISTO_APP_ERROR_DSN), no client id / api key required.
 */
final class CallistoIntegration
{
    public function __construct(
        private readonly ErrorReporter $reporter
    ) {
    }

    public static function fromReporter(ErrorReporter $reporter): self
    {
        return new self($reporter);
    }

    /**
     * Build from the environment: CALLISTO_APP_ERROR_DSN (required for reporting to
     * be active) and CALLISTO_ENVIRONMENT (optional tag). When the DSN is absent
     * the resulting integration is a cheap no-op.
     */
    public static function fromEnv(?Sender $sender = null): self
    {
        $dsn = getenv('CALLISTO_APP_ERROR_DSN') ?: null;
        $environment = getenv('CALLISTO_ENVIRONMENT') ?: null;

        return new self(new ErrorReporter($dsn, $environment, $sender));
    }

    /** The wrapped reporter (advanced use). */
    public function reporter(): ErrorReporter
    {
        return $this->reporter;
    }

    /** Whether reporting is active (a valid DSN was supplied). */
    public function isEnabled(): bool
    {
        return $this->reporter->isEnabled();
    }

    /**
     * Set or clear the user context attached to subsequent events.
     *
     * @param array<string, mixed>|null $user
     */
    public function setUser(?array $user): void
    {
        $this->reporter->setUser($user);
    }

    /**
     * Report a framework-caught exception (best-effort, never throws). No-ops
     * when reporting is disabled or {@see shouldReport} rejects the throwable.
     * The source window stays on unless `sendSourceContext` is off (these are
     * real application exceptions whose request carries no body), so the
     * dashboard shows the failing code with the error line in focus.
     *
     * The user is set on every capture, to null when the request has none: in
     * a persistent runtime (Octane, RoadRunner, a queue worker) the reporter
     * outlives the request, and an anonymous request must not inherit the
     * previous request's user. The e-mail is dropped unless `sendDefaultPii`
     * is on; the id is kept.
     *
     * @param array{method:string,path:string}|null $request inbound request
     * @param array<string, mixed>|null             $user    affected user
     */
    public function captureUnhandled(
        Throwable $e,
        ?array $request = null,
        ?array $user = null,
        string $level = 'error',
    ): void {
        if (!$this->reporter->isEnabled() || !self::shouldReport($e)) {
            return;
        }

        $this->reporter->setUser($this->eventUser($user));
        $this->reporter->captureException($e, $level, null, $request);
    }

    /**
     * Clear the user context. The framework bridges call it when a request ends
     * (Laravel `terminating`, Symfony `kernel.terminate`).
     */
    public function endRequest(): void
    {
        $this->reporter->setUser(null);
    }

    /**
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>|null
     */
    private function eventUser(?array $user): ?array
    {
        if ($user === null) {
            return null;
        }
        if (!$this->reporter->sendsDefaultPii()) {
            unset($user['email']);
        }

        return $user === [] ? null : $user;
    }

    /**
     * Whether an exception is worth sending to an error tracker. Client-error
     * HTTP exceptions (4xx) — 404s, validation failures, auth redirects — are
     * routine routing noise, so they are skipped. Laravel, Symfony and BowPHP
     * all expose getStatusCode() on those, so this stays framework-neutral via a
     * duck-typed check. Server errors (>= 500) and ordinary exceptions report.
     */
    public static function shouldReport(Throwable $e): bool
    {
        if (method_exists($e, 'getStatusCode')) {
            /** @var mixed $status */
            $status = $e->getStatusCode();
            if (is_int($status) && $status >= 400 && $status < 500) {
                return false;
            }
        }

        return true;
    }

    /**
     * Shape an inbound request into the reporter's contract, or null when method
     * or path is missing. Optional url/query/headers/ip are packaged RAW —
     * redaction is the reporter's responsibility.
     *
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $headers
     * @return array{method:string,path:string,url?:string,query?:array<string,mixed>,headers?:array<string,mixed>,ip?:string}|null
     */
    public static function request(
        ?string $method,
        ?string $path,
        ?string $url = null,
        ?array $query = null,
        ?array $headers = null,
        ?string $ip = null,
    ): ?array {
        $method = $method !== null ? trim($method) : '';
        $path = $path !== null ? trim($path) : '';
        if ($method === '' || $path === '') {
            return null;
        }

        $req = ['method' => strtoupper($method), 'path' => $path];
        if ($url !== null && $url !== '') {
            $req['url'] = $url;
        }
        if ($query !== null && $query !== []) {
            $req['query'] = $query;
        }
        if ($headers !== null && $headers !== []) {
            $req['headers'] = $headers;
        }
        if ($ip !== null && $ip !== '') {
            $req['ip'] = $ip;
        }

        return $req;
    }

    /**
     * Distil a framework user object into the reporter's {id, email} shape, or
     * null when nothing usable is present. {@see captureUnhandled} drops the
     * e-mail again unless `sendDefaultPii` is on. Duck-typed so it works across
     * frameworks: it prefers the Laravel Authenticatable contract
     * (getAuthIdentifier()), falling back to a public ->id, plus a public ->email.
     *
     * @return array<string, mixed>|null
     */
    public static function user(?object $user): ?array
    {
        if ($user === null) {
            return null;
        }

        $id = null;
        if (method_exists($user, 'getAuthIdentifier')) {
            $id = $user->getAuthIdentifier();
        } elseif (isset($user->id)) {
            $id = $user->id;
        }

        $data = [];
        if ($id !== null && $id !== '') {
            $data['id'] = (string) $id;
        }
        if (isset($user->email) && is_string($user->email) && $user->email !== '') {
            $data['email'] = $user->email;
        }

        return $data === [] ? null : $data;
    }
}
