<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\RateLimitFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\TestRedis;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Waffle\Commons\Auth\AuthenticationBridge;
use Waffle\Commons\Auth\Authenticator\JwtAuthenticator;
use Waffle\Commons\Auth\Jwt\JwtConfig;
use Waffle\Commons\Auth\Jwt\JwtValidator;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationExceptionInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;

/**
 * Le limiteur pré-authentification (S-A06-01) : monté devant le pont
 * d'authentification, il compte chaque tentative par IP cliente, y compris celles
 * dont l'identifiant est refusé (le pont lève avant le limiteur post-authentification).
 * Ses seaux vivent dans le Redis de REDIS_DSN, sous un préfixe `waffle:test:<hasard>:`
 * propre au test et effacé ensuite.
 */
final class PreAuthenticationRateLimitTest extends AbstractTestCase
{
    private const string KEY = 'waffle.security.rate_limit.';

    private ?string $prefix = null;

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->prefix !== null) {
            TestRedis::purge($this->prefix);
            $this->prefix = null;
        }
    }

    #[Test]
    public function nothing_is_built_when_the_limiter_is_disabled(): void
    {
        self::assertNull(RateLimitFactory::preAuthentication(
            new ArrayConfig([self::KEY . 'enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
        self::assertNull(RateLimitFactory::preAuthentication(
            new ArrayConfig([self::KEY . 'enabled' => true, self::KEY . 'pre_auth.enabled' => false]),
            new SecurityContext(),
            new ResponseFactory(),
            new NullLogger(),
        ));
    }

    #[Test]
    public function repeated_rejected_credentials_reach_429(): void
    {
        $context = new SecurityContext();
        $this->prefix = TestRedis::prefix();
        $limiter = RateLimitFactory::preAuthentication(
            new ArrayConfig([
                self::KEY . 'enabled' => true,
                self::KEY . 'redis_dsn' => TestRedis::dsn(),
                self::KEY . 'redis_prefix' => $this->prefix,
                self::KEY . 'pre_auth.capacity' => 2,
            ]),
            $context,
            new ResponseFactory(),
            new NullLogger(),
        );
        self::assertInstanceOf(RateLimitMiddleware::class, $limiter);

        $authentication = self::authentication($context);
        $request = new ServerRequestFactory()
            ->createServerRequest('GET', 'https://localhost/', ['REMOTE_ADDR' => self::documentationIp()])
            ->withHeader('Authorization', 'Bearer pas.un.jeton');

        $refusals = 0;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $limiter->process($request, $authentication);
            } catch (AuthenticationExceptionInterface) {
                $refusals++;
            }
        }

        self::assertSame(2, $refusals);
        self::assertSame(429, $limiter->process($request, $authentication)->getStatusCode());
        // Le seau pré-authentification vit sous le préfixe du test, suffixé `preauth:`.
        self::assertSame(1, TestRedis::count($this->prefix . 'preauth:'));
    }

    /** Le pont réel, derrière le limiteur : un jeton invalide y est refusé par une exception. */
    private static function authentication(SecurityContext $context): RequestHandlerInterface
    {
        $middleware = new AuthenticationMiddleware(new AuthenticationBridge($context, [
            new JwtAuthenticator(new JwtValidator(
                config: new JwtConfig(algorithms: ['HS256'], issuer: 'https://test.local', audience: 'test'),
                keys: new StaticKeyResolver(['HS256' => bin2hex(random_bytes(32))]),
            )),
        ]), new NullLogger());

        return new class($middleware) implements RequestHandlerInterface {
            public function __construct(
                private readonly AuthenticationMiddleware $middleware,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->middleware->process($request, new class implements RequestHandlerInterface {
                    #[\Override]
                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        return new ResponseFactory()->createResponse(200);
                    }
                });
            }
        };
    }

    /** Une IPv6 de documentation (RFC 3849) dans un /64 neuf. */
    private static function documentationIp(): string
    {
        return sprintf('2001:db8:%x:%x::1', random_int(0, 0xffff), random_int(0, 0xffff));
    }
}
