<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\RateLimitFactory;
use App\Factory\RateLimitObservers;
use App\Middleware\RefusedCredentialsMiddleware;
use App\Security\RefusalBucket;
use App\Security\RefusalMarks;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\CountingAuthentication;
use AppTests\Fixture\RecordingLogger;
use AppTests\Fixture\TestRedis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Waffle\Commons\Auth\Authenticator\ApiKeyAuthenticator;
use Waffle\Commons\Auth\Identity\UserIdentity;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationExceptionInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;

/**
 * Le limiteur pré-authentification, devant le pont réel : seuls les identifiants refusés
 * comptent, par IP cliente ; le seau vide, une requête qui porte un identifiant reçoit 429
 * sans être évaluée. Ses clés vivent dans le Redis de REDIS_DSN, sous un préfixe
 * `waffle:test:<hasard>:` propre au test et effacé ensuite.
 */
#[CoversClass(RefusedCredentialsMiddleware::class)]
#[CoversClass(RefusalBucket::class)]
#[CoversClass(RefusalMarks::class)]
final class PreAuthenticationRateLimitTest extends AbstractTestCase
{
    private const string KEY = 'waffle.security.rate_limit.';

    private ?string $prefix = null;

    private SecurityContext $context;

    /** @var array{alice: string, bob: string, carol: string} Une clé d'API par sujet. */
    private array $keys;

    private CountingAuthentication $application;

    #[\Override]
    protected function setUp(): void
    {
        $this->keys = [
            'alice' => bin2hex(random_bytes(32)),
            'bob' => bin2hex(random_bytes(32)),
            'carol' => bin2hex(random_bytes(32)),
        ];
        $this->context = new SecurityContext();
        $this->application = new CountingAuthentication($this->context, $this->scheme());
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->prefix !== null) {
            TestRedis::purge($this->prefix);
            $this->prefix = null;
        }
    }

    #[Test]
    public function nothing_is_built_when_the_limiter_or_this_bucket_is_off(): void
    {
        self::assertNull($this->build(new ArrayConfig([self::KEY . 'enabled' => false])));
        self::assertNull($this->build(new ArrayConfig([
            self::KEY . 'enabled' => true,
            self::KEY . 'pre_auth.enabled' => false,
        ])));
    }

    #[Test]
    public function once_the_bucket_is_empty_a_credential_is_refused_before_it_is_checked(): void
    {
        $limiter = $this->limiter(['capacity' => 2]);
        $address = self::documentationIp();

        self::assertSame(2, $this->refusals($limiter, $address, 2));
        $stopped = $limiter->process(self::request($address, 'devinette'), $this->application);

        self::assertSame(429, $stopped->getStatusCode());
        self::assertSame(2, $this->application->calls);
        // L'attente dure une période au plus, et chaque clé écrite s'efface d'elle-même.
        self::assertGreaterThanOrEqual(1, (int) $stopped->getHeaderLine('Retry-After'));
        self::assertLessThanOrEqual(60, (int) $stopped->getHeaderLine('Retry-After'));
        self::assertSame(0, TestRedis::persistent((string) $this->prefix));
    }

    /** Plusieurs sujets derrière une même IP ne se bloquent pas entre eux : un succès ne coûte rien. */
    #[Test]
    public function accepted_credentials_behind_one_address_cost_nothing(): void
    {
        $limiter = $this->limiter(['capacity' => 1]);
        $address = self::documentationIp();

        foreach ($this->keys as $key) {
            $this->context->reset();
            $response = $limiter->process(self::request($address, $key), $this->application);

            self::assertSame(200, $response->getStatusCode());
            // Rien n'est compté ici : les en-têtes de quota restent ceux du seau principal.
            self::assertFalse($response->hasHeader('RateLimit-Limit'));
        }

        self::assertSame(0, TestRedis::count((string) $this->prefix));
    }

    /** Ce que coûte l'arrêt : l'adresse attend, identifiant valide compris ; le reste passe. */
    #[Test]
    public function a_stop_holds_for_one_address_and_for_credentials_only(): void
    {
        $limiter = $this->limiter(['capacity' => 1]);
        $address = self::documentationIp();
        self::assertSame(1, $this->refusals($limiter, $address, 1));

        $statuses = [];
        foreach ([
            [$address, $this->keys['alice']],
            [$address, null],
            [self::documentationIp(), $this->keys['bob']],
        ] as [
            $from,
            $key,
        ]) {
            $this->context->reset();
            $statuses[] = $limiter->process(self::request($from, $key), $this->application)->getStatusCode();
        }

        self::assertSame([429, 200, 200], $statuses);
    }

    /** Un essai évalué en parallèle, le seau déjà vide, reçoit l'attente entière et non celle du prochain jeton. */
    #[Test]
    public function a_refusal_on_an_empty_bucket_announces_the_whole_wait(): void
    {
        $limiter = $this->limiter(['capacity' => 1]);
        $address = self::documentationIp();
        $late = new CountingAuthentication($this->context, $this->scheme(), function () use ($limiter, $address): void {
            $this->refusals($limiter, $address, 1);
        });

        $response = $limiter->process(self::request($address, 'devinette'), $late);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('60', $response->getHeaderLine('Retry-After'));
    }

    #[Test]
    public function each_stopped_request_is_logged_and_counted(): void
    {
        $logger = new RecordingLogger();
        $metrics = $this->createMock(MetricsRegistryInterface::class);
        $metrics->expects($this->once())->method('increment')->with(RateLimitMiddleware::DENIALS_METRIC, 1.0, [
            'mode' => RateLimitMiddleware::DENIAL_MODE_LIMIT,
        ]);
        $limiter = $this->limiter(['capacity' => 1], new RateLimitObservers($logger, $metrics));
        $address = self::documentationIp();

        $this->refusals($limiter, $address, 1);
        $limiter->process(self::request($address, 'devinette'), $this->application);

        self::assertSame(['warning'], $logger->levels);
        self::assertSame($address, $logger->contexts[0]['ip'] ?? null);
    }

    /** Redis en panne : « open » laisse le pont répondre, « closed » répond 503 avant lui. */
    #[Test]
    public function a_storage_outage_follows_the_failure_mode(): void
    {
        $outage = [self::KEY . 'enabled' => true, self::KEY . 'redis_dsn' => 'redis://127.0.0.1:1'];
        $open = $this->build(new ArrayConfig($outage));
        $closed = $this->build(new ArrayConfig([...$outage, self::KEY . 'on_storage_failure' => 'closed']));
        self::assertNotNull($open);
        self::assertNotNull($closed);
        $address = self::documentationIp();

        self::assertSame(3, $this->refusals($open, $address, 3));
        self::assertSame(
            503,
            $closed->process(self::request($address, $this->keys['alice']), $this->application)->getStatusCode(),
        );
        self::assertSame(3, $this->application->calls);
    }

    /** Sans clé `pre_auth.*`, dix refus par minute : ce seau ne reprend plus la capacité du seau principal. */
    #[Test]
    public function ten_refusals_a_minute_are_allowed_by_default(): void
    {
        $limiter = $this->build(new ArrayConfig([...$this->live(), self::KEY . 'capacity' => 2]));
        self::assertNotNull($limiter);

        self::assertSame(10, $this->refusals($limiter, self::documentationIp(), 12));
    }

    /** Combien des `$attempts` essais, d'identifiant inconnu, atteignent le pont et y sont refusés. */
    private function refusals(RefusedCredentialsMiddleware $limiter, string $address, int $attempts): int
    {
        $refusals = 0;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            try {
                $limiter->process(self::request($address, 'devinette-' . $attempt), $this->application);
            } catch (AuthenticationExceptionInterface) {
                $refusals++;
            }
        }

        return $refusals;
    }

    /** @param array<string, int> $preAuth Les clés de `pre_auth`. */
    private function limiter(array $preAuth, ?RateLimitObservers $observers = null): RefusedCredentialsMiddleware
    {
        $values = $this->live();
        foreach ($preAuth as $key => $value) {
            $values[self::KEY . 'pre_auth.' . $key] = $value;
        }

        $limiter = $this->build(new ArrayConfig($values), $observers);
        self::assertNotNull($limiter);

        return $limiter;
    }

    private function build(ArrayConfig $config, ?RateLimitObservers $observers = null): ?RefusedCredentialsMiddleware
    {
        return RateLimitFactory::preAuthentication(
            $config,
            $this->context,
            new ResponseFactory(),
            $observers ?? new RateLimitObservers(new NullLogger()),
            [$this->scheme()],
        );
    }

    /** @return array<string, string|bool> Le limiteur actif sur le Redis de test, sous un préfixe neuf. */
    private function live(): array
    {
        $this->prefix = TestRedis::prefix();

        return [
            self::KEY . 'enabled' => true,
            self::KEY . 'redis_dsn' => TestRedis::dsn(),
            self::KEY . 'redis_prefix' => $this->prefix,
        ];
    }

    private function scheme(): ApiKeyAuthenticator
    {
        $entries = [];
        foreach ($this->keys as $subject => $key) {
            $entries[$key] = new UserIdentity(
                subject: $subject,
                email: $subject . '@example.org',
                roles: ['ROLE_USER'],
            );
        }

        return new ApiKeyAuthenticator($entries);
    }

    private static function request(string $address, #[\SensitiveParameter] ?string $key): ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/', [
            'REMOTE_ADDR' => $address,
        ]);

        return $key === null ? $request : $request->withHeader(AuthConstant::API_KEY_HEADER, $key);
    }

    /** Une IPv6 de documentation (RFC 3849) dans un /64 neuf. */
    private static function documentationIp(): string
    {
        return sprintf('2001:db8:%x:%x::1', random_int(0, 0xffff), random_int(0, 0xffff));
    }
}
