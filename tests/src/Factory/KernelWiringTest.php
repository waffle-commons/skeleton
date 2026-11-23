<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\AppKernelFactory;
use App\Kernel;
use App\Middleware\OnlyOnPathsMiddleware;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Server\MiddlewareInterface;
use RuntimeException;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware;
use Waffle\Commons\Security\Middleware\AnonymousSessionMiddleware;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;

/**
 * L'ordre de la pile telle que l'AppKernelFactory l'assemble, sous les garde-fous de
 * la production (environnement `wiring`, tests/config/app_wiring.yaml) : les
 * secrets sont tirés pour le test et effacés ensuite.
 */
final class KernelWiringTest extends AbstractTestCase
{
    private const string ENV = 'wiring';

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

    /** S-A06-01 : le limiteur pré-authentification compte avant que le pont ne lève. */
    #[Test]
    public function the_pre_authentication_limiter_sits_before_authentication(): void
    {
        $stack = self::stack();
        $session = self::indexOf($stack, AnonymousSessionMiddleware::class);
        $authentication = self::indexOf($stack, AuthenticationMiddleware::class);
        $limiters = self::indexesOf($stack, RateLimitMiddleware::class);

        self::assertCount(2, $limiters);
        self::assertGreaterThan($session, $limiters[0]);
        self::assertLessThan($authentication, $limiters[0]);
        self::assertGreaterThan($authentication, $limiters[1]);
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

    /** S-A02-08 : `waffle.security.cookie.secure` force l'attribut Secure du cookie de session. */
    #[Test]
    public function the_session_cookie_is_forced_secure_by_the_configuration(): void
    {
        $session = self::stack()[self::indexOf(self::stack(), AnonymousSessionMiddleware::class)];

        self::assertTrue(new \ReflectionProperty(AnonymousSessionMiddleware::class, 'forceSecureCookie')->getValue(
            $session,
        ));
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
