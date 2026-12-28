<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\InsecureSessionCookieException;
use App\Exception\NonAtomicWebAuthnStoreException;
use App\Exception\WeakSecretException;
use App\Factory\AppKernelFactory;
use App\Kernel;
use App\Middleware\OnlyOnPathsMiddleware;
use App\Middleware\RefusedCredentialsMiddleware;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Server\MiddlewareInterface;
use RuntimeException;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Http\ClientIpResolverInterface;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware;
use Waffle\Commons\Security\Middleware\AnonymousSessionMiddleware;
use Waffle\Commons\Security\Middleware\CsrfMiddleware;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Security\Middleware\SecurityMiddleware;
use Waffle\Commons\Telemetry\Middleware\MetricsMiddleware;
use Waffle\Commons\Telemetry\Middleware\TracingMiddleware;

/**
 * L'ordre de la pile telle que l'AppKernelFactory l'assemble, sous les garde-fous de
 * la production (environnement `wiring`, tests/config/app_wiring.yaml) : les
 * secrets sont tirés pour le test et effacés ensuite.
 */
final class KernelWiringTest extends AbstractTestCase
{
    private const string ENV = 'wiring';

    private const string COOKIE_KEY = 'waffle.security.cookie.secure';

    #[\Override]
    protected function setUp(): void
    {
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_AUTH_SECRET');
    }

    /** Le limiteur pré-authentification entoure le pont, le limiteur principal le suit. */
    #[Test]
    public function the_pre_authentication_limiter_sits_right_before_authentication(): void
    {
        $stack = self::stack();
        $refused = self::indexOf($stack, RefusedCredentialsMiddleware::class);
        $authentication = self::indexOf($stack, AuthenticationMiddleware::class);
        $limiters = self::indexesOf($stack, RateLimitMiddleware::class);

        self::assertGreaterThan(self::indexOf($stack, AnonymousSessionMiddleware::class), $refused);
        self::assertSame($authentication, $refused + 1);
        self::assertSame([$authentication + 1], $limiters);
    }

    /**
     * Chaque journal d'un refus nomme le client derrière les proxys de confiance, comme le limiteur.
     *
     * @param class-string<MiddlewareInterface> $class
     */
    #[Test]
    #[DataProvider('middlewaresThatLogARefusal')]
    public function a_refusal_log_names_the_client_behind_the_trusted_proxies(string $class): void
    {
        $stack = self::stack();
        $middleware = $stack[self::indexOf($stack, $class)] ?? null;
        self::assertInstanceOf($class, $middleware);

        self::assertInstanceOf(
            ClientIpResolverInterface::class,
            new \ReflectionProperty($class, 'clientIp')->getValue($middleware),
        );
    }

    /** @return iterable<string, array{class-string<MiddlewareInterface>}> */
    public static function middlewaresThatLogARefusal(): iterable
    {
        yield 'metrics' => [MetricsMiddleware::class];
        yield 'probes' => [ProbeMiddleware::class];
        yield 'authentication' => [AuthenticationMiddleware::class];
        yield 'csrf' => [CsrfMiddleware::class];
        yield 'security' => [SecurityMiddleware::class];
    }

    /** S-A02-09 : le seau de /readyz est juste devant les sondes. */
    #[Test]
    public function the_readiness_bucket_sits_right_before_the_probes(): void
    {
        $stack = self::stack();

        self::assertSame(
            self::indexOf($stack, OnlyOnPathsMiddleware::class) + 1,
            self::indexOf($stack, ProbeMiddleware::class),
        );
    }

    /** Les réponses d'erreur portent aussi les en-têtes de sécurité. */
    #[Test]
    public function secure_headers_wrap_the_error_handler(): void
    {
        $stack = self::stack();

        self::assertSame(0, self::indexOf($stack, SecureHeadersMiddleware::class));
        self::assertSame(1, self::indexOf($stack, ErrorHandlerMiddleware::class));
    }

    /**
     * Le traçage compte le statut que reçoit le client : le même gestionnaire d'erreurs le suit
     * immédiatement, sans quoi une exception rendue en 4xx serait comptée 500 dans
     * waffle_http_requests_total.
     */
    #[Test]
    public function the_same_error_handler_follows_the_tracing_middleware(): void
    {
        $stack = self::stack();
        $outer = self::indexOf($stack, ErrorHandlerMiddleware::class);
        $inner = self::indexOf($stack, TracingMiddleware::class) + 1;

        self::assertSame([$outer, $inner], self::indexesOf($stack, ErrorHandlerMiddleware::class));
        self::assertSame($stack[$outer], $stack[$inner]);
    }

    /** S-A02-08 : `waffle.security.cookie.secure` force l'attribut Secure du cookie de session. */
    #[Test]
    public function the_session_cookie_is_forced_secure_by_the_configuration(): void
    {
        $session = self::stack()[self::indexOf(self::stack(), AnonymousSessionMiddleware::class)];
        self::assertInstanceOf(AnonymousSessionMiddleware::class, $session);

        self::assertTrue(self::forcesSecure($session));
    }

    /**
     * S-A02-08 : en production, le kernel ne démarre pas sans `waffle.security.cookie.secure`
     * (tests/config/app_insecure.yaml ne le pose pas) : derrière un proxy qui termine TLS,
     * la requête arrive en http et le SID partirait sans l'attribut Secure.
     */
    #[Test]
    public function outside_development_the_kernel_refuses_to_boot_without_a_secure_session_cookie(): void
    {
        $this->expectException(InsecureSessionCookieException::class);
        $this->expectExceptionMessageMatches('/waffle\.security\.cookie\.secure/');

        AppKernelFactory::create(env: 'insecure', debug: false);
    }

    /**
     * S-WA-03 : en production, le kernel ne démarre pas sur un cache sans comparaison
     * atomique (tests/config/app_nonatomic.yaml garde le cache `array`) : le compteur
     * de signatures WebAuthn pourrait y reculer.
     */
    #[Test]
    public function outside_development_the_kernel_refuses_to_boot_on_a_non_atomic_webauthn_store(): void
    {
        $this->expectException(NonAtomicWebAuthnStoreException::class);

        AppKernelFactory::create(env: 'nonatomic', debug: false);
    }

    /**
     * S-A04-07 : en production, un WAFFLE_AUTH_SECRET que la règle unique (KeyMaterial)
     * refuse arrête le démarrage sur notre message français, jamais sur l'exception
     * anglaise d'auth.
     */
    #[Test]
    public function outside_development_the_kernel_refuses_in_french_an_auth_secret_auth_would_refuse(): void
    {
        putenv('WAFFLE_AUTH_SECRET=' . SecretFactoryTest::keyWithAHiddenRepeat());

        $this->expectException(WeakSecretException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_AUTH_SECRET est trop faible pour la production/');

        AppKernelFactory::create(env: self::ENV, debug: false);
    }

    /**
     * @param array<string, bool> $values
     */
    #[Test]
    #[DataProvider('insecureCookieConfigurations')]
    public function outside_development_an_insecure_session_cookie_refuses_the_boot(array $values): void
    {
        $this->expectException(InsecureSessionCookieException::class);
        $this->expectExceptionMessageMatches('/waffle\.security\.cookie\.secure/');

        AppKernelFactory::anonymousSessionMiddleware(new SecurityContext(), new ArrayConfig($values), self::ENV);
    }

    /** @return iterable<string, array{array<string, bool>}> */
    public static function insecureCookieConfigurations(): iterable
    {
        yield 'clé absente' => [[]];
        yield 'clé à false' => [[self::COOKIE_KEY => false]];
    }

    #[Test]
    public function in_development_the_session_cookie_keeps_its_configured_value(): void
    {
        self::assertFalse(self::forcesSecure(AppKernelFactory::anonymousSessionMiddleware(
            new SecurityContext(),
            new ArrayConfig([]),
            Constant::ENV_DEV,
        )));
        self::assertFalse(self::forcesSecure(AppKernelFactory::anonymousSessionMiddleware(
            new SecurityContext(),
            new ArrayConfig([self::COOKIE_KEY => false]),
            Constant::ENV_TEST,
        )));
        self::assertTrue(self::forcesSecure(AppKernelFactory::anonymousSessionMiddleware(
            new SecurityContext(),
            new ArrayConfig([self::COOKIE_KEY => true]),
            self::ENV,
        )));
    }

    /** S-A02-03 : hors développement, une liste d'hôtes de confiance vide refuse le démarrage. */
    #[Test]
    public function outside_development_an_empty_trusted_host_list_refuses_the_boot(): void
    {
        $this->expectException(InvalidTrustedHostsException::class);

        AppKernelFactory::trustedHostMiddleware([], self::ENV);
    }

    #[Test]
    public function in_development_an_empty_trusted_host_list_is_allowed(): void
    {
        self::assertInstanceOf(TrustedHostMiddleware::class, AppKernelFactory::trustedHostMiddleware(
            [],
            Constant::ENV_DEV,
        ));
        self::assertInstanceOf(TrustedHostMiddleware::class, AppKernelFactory::trustedHostMiddleware(
            ['localhost'],
            self::ENV,
        ));
    }

    private static function forcesSecure(AnonymousSessionMiddleware $session): bool
    {
        return (
            new \ReflectionProperty(AnonymousSessionMiddleware::class, 'forceSecureCookie')->getValue($session) === true
        );
    }

    /** @return list<MiddlewareInterface> */
    private static function stack(): array
    {
        $kernel = AppKernelFactory::create(env: self::ENV, debug: false);
        self::assertInstanceOf(Kernel::class, $kernel);

        return array_values($kernel->middlewareStack->getMiddlewares());
    }

    /**
     * @param list<MiddlewareInterface> $stack
     * @param class-string $class
     */
    private static function indexOf(array $stack, string $class): int
    {
        $indexes = self::indexesOf($stack, $class);
        if ($indexes === []) {
            throw new RuntimeException($class . ' manque dans la pile.');
        }

        return $indexes[0];
    }

    /**
     * @param list<MiddlewareInterface> $stack
     * @param class-string $class
     *
     * @return list<int>
     */
    private static function indexesOf(array $stack, string $class): array
    {
        return array_keys(array_filter(
            $stack,
            static fn(MiddlewareInterface $middleware): bool => $middleware instanceof $class,
        ));
    }
}
