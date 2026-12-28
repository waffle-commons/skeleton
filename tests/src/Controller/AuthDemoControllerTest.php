<?php

declare(strict_types=1);

namespace AppTests\Controller;

use App\Controller\AuthDemoController;
use App\Factory\AppKernelFactory;
use App\Factory\AuthKeys;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Auth\Exception\AuthenticationException;
use Waffle\Commons\Auth\Identity\UserIdentity;
use Waffle\Commons\Contracts\Auth\AuthenticationBridgeInterface;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundException;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

/**
 * Vitrine du Pont d'Authentification Universel (RFC-021).
 *
 * Deux gardes portent la sécurité de la démo : l'émetteur de jetons n'existe pas
 * hors `dev` (404, jamais 403 — ne pas révéler qu'un émetteur est déployé), et
 * la route protégée est fail-closed sans identité vérifiée (401).
 */
final class AuthDemoControllerTest extends AbstractTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        putenv('WAFFLE_AUTH_SECRET');

        parent::tearDown();
    }

    private function controller(): AuthDemoController
    {
        $controller = new AuthDemoController();
        $controller->setResponseFactory(new ResponseFactory());

        return $controller;
    }

    /**
     * @param array<string, string> $values
     */
    private function config(array $values): ConfigInterface
    {
        return new class($values) implements ConfigInterface {
            /**
             * @param array<string, string> $values
             */
            public function __construct(
                private readonly array $values,
            ) {}

            #[\Override]
            public function getInt(string $key, ?int $default = null): ?int
            {
                return $default;
            }

            #[\Override]
            public function getString(string $key, ?string $default = null): ?string
            {
                return $this->values[$key] ?? $default;
            }

            /**
             * @param array<array-key, string|int|float|bool|array|null>|null $default
             *
             * @return array<array-key, string|int|float|bool|array|null>|null
             */
            #[\Override]
            public function getArray(string $key, ?array $default = null): ?array
            {
                return $default;
            }

            #[\Override]
            public function getBool(string $key, ?bool $default = null): ?bool
            {
                return $default;
            }
        };
    }

    #[Test]
    public function the_demo_token_endpoint_does_not_exist_outside_dev(): void
    {
        $config = $this->config(['waffle.env' => Constant::ENV_PROD]);

        $this->expectException(RouteNotFoundException::class);

        $this->controller()->demoToken($config, self::keys(bin2hex(random_bytes(32))));
    }

    /**
     * S-A04-03 : en dev sans WAFFLE_AUTH_SECRET, la clé est tirée au hasard une fois, au
     * démarrage du kernel. Le contrôleur reçoit ces clés-là par injection : deux requêtes
     * signent avec la même clé, et le jeton passe le vérificateur du kernel. Avant, chaque
     * requête tirait sa propre racine, et le jeton de démonstration n'était jamais valable.
     */
    #[Test]
    public function in_dev_without_a_secret_the_demo_token_validates_against_the_kernel(): void
    {
        putenv('WAFFLE_AUTH_SECRET');
        $kernel = AppKernelFactory::create(env: Constant::ENV_DEV, debug: true);
        $keys = $kernel->container->get(AuthKeys::class);
        self::assertInstanceOf(AuthKeys::class, $keys);

        $resolver = $kernel->container->get(ArgumentResolverInterface::class);
        self::assertInstanceOf(ArgumentResolverInterface::class, $resolver);
        $request = new ServerRequestFactory()->createServerRequest('POST', 'https://localhost/auth/demo-token');
        self::assertContains($keys, $resolver->resolve($this->controller(), 'demoToken', $request, []));

        $bridge = $kernel->container->get(AuthenticationBridgeInterface::class);
        self::assertInstanceOf(AuthenticationBridgeInterface::class, $bridge);
        $config = $this->config([
            'waffle.env' => Constant::ENV_DEV,
            'waffle.auth.jwt.issuer' => 'https://waffle-dev.local',
            'waffle.auth.jwt.audience' => 'waffle-skeleton',
        ]);

        foreach ([1, 2] as $round) {
            $token = self::token($this->controller()->demoToken($config, $keys));
            $identity = $bridge->authenticate(
                new ServerRequestFactory()
                    ->createServerRequest('GET', 'https://localhost/api/me')
                    ->withHeader('Authorization', 'Bearer ' . $token),
            );

            self::assertSame('demo-user', $identity?->subject, 'requête ' . $round);
        }
    }

    private static function token(ResponseInterface $response): string
    {
        /** @var array{token: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);

        return $payload['token'];
    }

    /**
     * Les clés du pont que SecretFactory dérive de `$root`.
     *
     * @param non-empty-string $root
     */
    private static function keys(#[\SensitiveParameter] string $root): AuthKeys
    {
        return new AuthKeys(
            assertion: hash_hkdf('sha256', $root, 32, 'waffle-commons/auth/assertion/v1'),
            jwt: hash_hkdf('sha256', $root, 32, 'waffle-commons/auth/jwt-hs256/v1'),
            oauthTransaction: hash_hkdf('sha256', $root, 32, 'waffle-commons/auth/oauth-transaction/v1'),
        );
    }

    #[Test]
    public function the_demo_token_is_a_verifiable_hs256_jws(): void
    {
        // Clé dérivée plutôt qu'écrite en clair : un littéral de secret est
        // refusé par le linter, y compris dans les tests.
        // S-A04-03 : le jeton est signé avec la clé JWT dérivée du secret du pont, jamais
        // avec le secret lui-même.
        $bridgeSecret = bin2hex(random_bytes(32));
        $signingKey = hash_hkdf('sha256', $bridgeSecret, 32, 'waffle-commons/auth/jwt-hs256/v1');
        $response = $this->controller()->demoToken($this->config([
            'waffle.env' => Constant::ENV_DEV,
            'waffle.auth.jwt.issuer' => 'https://waffle-dev.local',
            'waffle.auth.jwt.audience' => 'waffle-skeleton',
        ]), self::keys($bridgeSecret));

        self::assertSame(200, $response->getStatusCode());

        /** @var array{token: string, type: string, expires_in: int, hint: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Bearer', $payload['type']);
        self::assertSame(300, $payload['expires_in']);

        // La signature JWS couvre l'« entrée de signature » : tout ce qui précède
        // le dernier point. On découpe par opérations de chaîne plutôt que par
        // indexation, ce qui garde chaque segment typé `string`.
        $token = $payload['token'];
        self::assertSame(2, substr_count($token, '.'));

        $lastDot = (int) strrpos($token, '.');
        $signingInput = substr($token, 0, $lastDot);
        $signature = substr($token, $lastDot + 1);
        $claimsPart = substr($signingInput, (int) strpos($signingInput, '.') + 1);

        $expected = rtrim(
            strtr(base64_encode(hash_hmac('sha256', $signingInput, $signingKey, binary: true)), from: '+/', to: '-_'),
            characters: '=',
        );
        self::assertSame($expected, $signature);
        self::assertNotSame(
            rtrim(
                strtr(
                    base64_encode(hash_hmac('sha256', $signingInput, $bridgeSecret, binary: true)),
                    from: '+/',
                    to: '-_',
                ),
                characters: '=',
            ),
            $signature,
        );

        /** @var array{sub: string, email: string, roles: list<string>, iss: string, aud: string} $claims */
        $claims = json_decode(
            (string) base64_decode(strtr($claimsPart, from: '-_', to: '+/'), strict: true),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame('demo-user', $claims['sub']);
        self::assertSame(['ROLE_DEMO'], $claims['roles']);
        self::assertSame('https://waffle-dev.local', $claims['iss']);
    }

    #[Test]
    public function the_protected_route_returns_the_verified_identity(): void
    {
        $request = new ServerRequestFactory()
            ->createServerRequest('GET', 'https://localhost/api/me')
            ->withAttribute(
                AuthConstant::REQUEST_ATTRIBUTE,
                new UserIdentity('demo-user', 'demo@waffle.dev', ['ROLE_DEMO']),
            );

        $response = $this->controller()->me($request);

        self::assertSame(200, $response->getStatusCode());

        /** @var array{subject: string, email: string, roles: list<string>, authenticated_by: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('demo-user', $payload['subject']);
        self::assertSame('demo@waffle.dev', $payload['email']);
        self::assertSame(['ROLE_DEMO'], $payload['roles']);
        self::assertSame('universal-authentication-bridge', $payload['authenticated_by']);
    }

    #[Test]
    public function the_protected_route_fails_closed_without_an_identity(): void
    {
        $request = new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/api/me');

        $this->expectException(AuthenticationException::class);

        $this->controller()->me($request);
    }
}
