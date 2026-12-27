<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\AuthKeys;
use App\Factory\SecretFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Waffle\Commons\Auth\Exception\InvalidTokenException;
use Waffle\Commons\Auth\Jwt\JwtConfig;
use Waffle\Commons\Auth\Jwt\JwtValidator;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Auth\Uab\AuthBridgeSigner;
use Waffle\Commons\Auth\Uab\AuthBridgeVerifier;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Utils\Codec\Base64Url;

/**
 * S-A04-03 : une clé par usage. Le secret du pont (WAFFLE_AUTH_SECRET) est la
 * racine des clés d'authentification, APP_SECRET celle de la clé CSRF ; chacune
 * dérive par HKDF-SHA256 sous son propre contexte, et un secret explicite propre à
 * un usage ne remplace que la clé de cet usage.
 *
 * Les secrets sont fabriqués (hash, random_bytes) plutôt qu'écrits en clair : un
 * littéral de secret est refusé par le linter, y compris dans les tests.
 */
final class PerPurposeKeysTest extends AbstractTestCase
{
    /** Les contextes HKDF, figés : en changer un invalide les jetons de cet usage. */
    private const array LABELS = [
        'assertion' => 'waffle-commons/auth/assertion/v1',
        'jwt' => 'waffle-commons/auth/jwt-hs256/v1',
        'oauthTransaction' => 'waffle-commons/auth/oauth-transaction/v1',
    ];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ([
            'APP_SECRET',
            'WAFFLE_AUTH_SECRET',
            'WAFFLE_CSRF_SECRET',
            'WAFFLE_AUTH_ASSERTION_SECRET',
            'WAFFLE_AUTH_JWT_SECRET',
            'WAFFLE_AUTH_OAUTH_SECRET',
        ] as $variable) {
            putenv($variable);
        }

        parent::tearDown();
    }

    /**
     * Les quatre usages reçoivent quatre clés. Les deux racines diffèrent : une racine du
     * pont égale à APP_SECRET refuse le démarrage en production (AuthKeySeparationTest).
     */
    #[Test]
    public function every_purpose_gets_its_own_key(): void
    {
        $root = self::strong('racine');
        $config = new ArrayConfig(['waffle.secret' => self::strong('application'), 'waffle.auth.secret' => $root]);

        $keys = SecretFactory::authKeys($config, Constant::ENV_PROD);
        $all = [...self::keysOf($keys), 'csrf' => SecretFactory::csrf($config, Constant::ENV_PROD)];

        self::assertCount(4, array_unique($all));
        foreach ($all as $purpose => $key) {
            self::assertNotSame($root, $key, $purpose);
            self::assertSame(32, strlen($key), $purpose);
            self::assertStringNotContainsString($key, $root, $purpose);
        }
    }

    /** Chaque clé est HKDF-SHA256(racine, 32 octets, son contexte) : stable pour une racine. */
    #[Test]
    public function each_key_is_stable_for_one_root(): void
    {
        $root = self::strong('stable');
        $config = new ArrayConfig(['waffle.auth.secret' => $root]);

        $first = self::keysOf(SecretFactory::authKeys($config, Constant::ENV_PROD));
        $second = self::keysOf(SecretFactory::authKeys($config, Constant::ENV_DEV));

        self::assertSame($first, $second);
        self::assertSame(
            array_map(static fn(string $label): string => hash_hkdf('sha256', $root, 32, $label), self::LABELS),
            $first,
        );
    }

    #[Test]
    public function changing_the_root_changes_every_key(): void
    {
        $before = self::keysOf(SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('avant'),
        ]), Constant::ENV_PROD));
        $after = self::keysOf(SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('après'),
        ]), Constant::ENV_PROD));

        self::assertSame([], array_intersect($before, $after));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function explicitSecrets(): iterable
    {
        yield 'assertion (clé de config)' => ['assertion', 'waffle.auth.assertion_secret', ''];
        yield 'assertion (environnement)' => ['assertion', '', 'WAFFLE_AUTH_ASSERTION_SECRET'];
        yield 'jwt (clé de config)' => ['jwt', 'waffle.auth.jwt.secret', ''];
        yield 'jwt (environnement)' => ['jwt', '', 'WAFFLE_AUTH_JWT_SECRET'];
        yield 'oauth (clé de config)' => ['oauthTransaction', 'waffle.auth.oauth.transaction_secret', ''];
        yield 'oauth (environnement)' => ['oauthTransaction', '', 'WAFFLE_AUTH_OAUTH_SECRET'];
    }

    #[Test]
    #[DataProvider('explicitSecrets')]
    public function an_explicit_secret_overrides_its_purpose_only(
        string $purpose,
        string $configKey,
        string $envKey,
    ): void {
        $root = self::strong('racine');
        $explicit = bin2hex(random_bytes(32));
        $values = ['waffle.auth.secret' => $root];
        if ($configKey !== '') {
            $values[$configKey] = $explicit;
        }
        if ($envKey !== '') {
            putenv($envKey . '=' . $explicit);
        }

        $derived = self::keysOf(SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => $root,
        ]), Constant::ENV_PROD));
        $keys = self::keysOf(SecretFactory::authKeys(new ArrayConfig($values), Constant::ENV_PROD));

        $expected = $derived;
        $expected[$purpose] = $explicit;
        self::assertSame($expected, $keys);
    }

    /** Un WAFFLE_CSRF_SECRET explicite ne touche aucune clé d'authentification, et réciproquement. */
    #[Test]
    public function the_csrf_secret_and_the_auth_keys_are_independent(): void
    {
        $root = self::strong('racine');
        $application = self::strong('application');
        $plain = new ArrayConfig(['waffle.secret' => $application, 'waffle.auth.secret' => $root]);
        $withCsrf = new ArrayConfig([
            'waffle.secret' => $application,
            'waffle.auth.secret' => $root,
            'waffle.security.csrf.secret' => bin2hex(random_bytes(32)),
        ]);
        $withJwt = new ArrayConfig([
            'waffle.secret' => $application,
            'waffle.auth.secret' => $root,
            'waffle.auth.jwt.secret' => bin2hex(random_bytes(32)),
        ]);

        self::assertSame(
            self::keysOf(SecretFactory::authKeys($plain, Constant::ENV_PROD)),
            self::keysOf(SecretFactory::authKeys($withCsrf, Constant::ENV_PROD)),
        );
        self::assertSame(
            SecretFactory::csrf($plain, Constant::ENV_PROD),
            SecretFactory::csrf($withJwt, Constant::ENV_PROD),
        );
    }

    /**
     * La règle de matière de clé d'auth (StaticKeyResolver, AuthBridgeSigner : 32 octets,
     * 10 distincts, aucune séquence de 8 répétée) accepte la clé dérivée de chaque usage,
     * sur un grand nombre de racines tirées au hasard.
     */
    #[Test]
    public function every_derived_key_passes_the_auth_key_material_rule(): void
    {
        for ($round = 0; $round < 1000; $round++) {
            $config = new ArrayConfig(['waffle.auth.secret' => bin2hex(random_bytes(32))]);
            $keys = SecretFactory::authKeys($config, Constant::ENV_PROD);

            foreach (self::keysOf($keys) as $key) {
                new StaticKeyResolver(['HS256' => $key]);
                new AuthBridgeSigner($key);
            }
        }

        $this->addToAssertionCount(1);
    }

    /** Une étiquette d'assertion n'est jamais une signature JWT valable, et inversement. */
    #[Test]
    public function an_assertion_key_does_not_sign_a_valid_jwt(): void
    {
        $keys = SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => bin2hex(random_bytes(32)),
        ]), Constant::ENV_PROD);
        $validator = new JwtValidator(
            config: new JwtConfig(algorithms: ['HS256'], issuer: 'https://iss.test', audience: 'aud-test'),
            keys: new StaticKeyResolver(['HS256' => $keys->jwt]),
        );

        self::assertSame('demo', $validator->validate(self::jwt($keys->jwt))->subject);

        $this->expectException(InvalidTokenException::class);
        $validator->validate(self::jwt($keys->assertion));
    }

    /** Le côté entrant et le côté sortant du pont partagent la clé d'assertion. */
    #[Test]
    public function the_signer_and_the_verifier_share_the_assertion_key(): void
    {
        $keys = SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => bin2hex(random_bytes(32)),
        ]), Constant::ENV_PROD);

        $signer = new AuthBridgeSigner($keys->assertion);
        $verifier = new AuthBridgeVerifier($keys->assertion);

        self::assertSame(
            $signer->hashClientIp('10.0.0.1'),
            new AuthBridgeSigner($keys->assertion)->hashClientIp('10.0.0.1'),
        );
        self::assertNotSame(
            $signer->hashClientIp('10.0.0.1'),
            new AuthBridgeSigner($keys->jwt)->hashClientIp('10.0.0.1'),
        );
        self::assertInstanceOf(AuthBridgeVerifier::class, $verifier);
    }

    /** Un var_dump() des clés ne montre que les noms des usages. */
    #[Test]
    public function the_keys_never_appear_in_a_dump(): void
    {
        $keys = SecretFactory::authKeys(new ArrayConfig([
            'waffle.auth.secret' => self::strong('dump'),
        ]), Constant::ENV_PROD);

        $dump = print_r($keys, return: true);

        foreach (self::keysOf($keys) as $key) {
            self::assertStringNotContainsString($key, $dump);
        }
        self::assertStringContainsString('oauthTransaction', $dump);
    }

    /** En production, un secret explicite faible arrête le démarrage, sans la valeur. */
    #[Test]
    public function production_refuses_a_weak_explicit_purpose_secret(): void
    {
        $config = new ArrayConfig([
            'waffle.auth.secret' => self::strong('racine'),
            'waffle.auth.jwt.secret' => str_repeat('j', 64),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_AUTH_JWT_SECRET est trop faible pour la production/');

        SecretFactory::authKeys($config, Constant::ENV_PROD);
    }

    /** En production, un secret explicite aux octets décodés répétés arrête le démarrage. */
    #[Test]
    public function production_refuses_an_explicit_purpose_secret_auth_would_refuse(): void
    {
        $config = new ArrayConfig([
            'waffle.auth.secret' => self::strong('racine'),
            'waffle.auth.assertion_secret' => SecretFactoryTest::keyWithAHiddenRepeat(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_AUTH_ASSERTION_SECRET est trop faible pour la production/');

        SecretFactory::authKeys($config, Constant::ENV_PROD);
    }

    /** Hors production, un secret explicite refusé cède la place à la dérivation, et le journal le dit. */
    #[Test]
    public function outside_production_a_refused_explicit_secret_gives_way_to_derivation(): void
    {
        $root = self::strong('racine');
        $refused = str_repeat('o', 40);
        $logger = new RecordingLogger();

        $keys = SecretFactory::authKeys(
            new ArrayConfig(['waffle.auth.secret' => $root, 'waffle.auth.oauth.transaction_secret' => $refused]),
            Constant::ENV_DEV,
            $logger,
        );

        self::assertSame(hash_hkdf('sha256', $root, 32, self::LABELS['oauthTransaction']), $keys->oauthTransaction);
        self::assertSame(['warning'], $logger->levels);
        $message = implode("\n", $logger->messages);
        self::assertStringContainsString('WAFFLE_AUTH_OAUTH_SECRET', $message);
        self::assertStringNotContainsString($refused, $message);
    }

    /** @return array{assertion: string, jwt: string, oauthTransaction: string} */
    private static function keysOf(AuthKeys $keys): array
    {
        return ['assertion' => $keys->assertion, 'jwt' => $keys->jwt, 'oauthTransaction' => $keys->oauthTransaction];
    }

    /** Un JWT HS256 minimal, signé avec `$key`. */
    private static function jwt(#[\SensitiveParameter] string $key): string
    {
        $now = time();
        $signingInput =
            Base64Url::encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.'
            . Base64Url::encode(json_encode([
                'sub' => 'demo',
                'iss' => 'https://iss.test',
                'aud' => 'aud-test',
                'iat' => $now,
                'exp' => $now + 60,
            ], JSON_THROW_ON_ERROR));

        return $signingInput . '.' . Base64Url::encode(hash_hmac('sha256', $signingInput, $key, binary: true));
    }

    /**
     * Un secret fort et déterministe : 65 caractères hexadécimaux, sans motif.
     *
     * @return non-empty-string
     */
    private static function strong(string $seed): string
    {
        return 'k' . hash('sha256', $seed);
    }
}
