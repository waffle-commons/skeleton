<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\UnusableAuthSecretException;
use App\Factory\SecretFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Waffle\Commons\Auth\Exception\MissingAuthSecretException;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Security\Csrf\CsrfTokenManager;

/**
 * APP_SECRET, secret racine : la clé CSRF en dérive (HKDF-SHA256) quand
 * WAFFLE_CSRF_SECRET est vide, la même dans chaque worker ; le secret du pont
 * d'authentification reste explicite. La production refuse de démarrer sans
 * secret valable.
 *
 * Les secrets sont fabriqués (str_repeat) plutôt qu'écrits en clair : un littéral
 * de secret est refusé par le linter, y compris dans les tests.
 */
final class SecretFactoryTest extends AbstractTestCase
{
    /** HKDF-SHA256(APP_SECRET = 64 × « k », sel vide, info « waffle-commons/csrf/v1 », 32 octets). */
    private const string CSRF_KEY_OF_64_K = 'f384243a6e3ce37742a3d58e6a33d7b024a39d6477e34b986c1c5fbc7d0ffa67';

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_CSRF_SECRET');
        putenv('WAFFLE_AUTH_SECRET');

        parent::tearDown();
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
    public function the_csrf_key_is_hkdf_sha256_of_app_secret(): void
    {
        $config = $this->config(['waffle.secret' => str_repeat('k', 64)]);

        // Vecteur figé : changer l'algorithme, la longueur ou le contexte invaliderait
        // tous les jetons en circulation, et doit donc être une décision explicite.
        // 64 × « k » est trop faible pour la production : le vecteur est lu hors
        // production, où la dérivation est la même.
        self::assertSame(self::CSRF_KEY_OF_64_K, bin2hex(SecretFactory::csrf($config, Constant::ENV_DEV)));
    }

    #[Test]
    public function every_worker_derives_the_same_csrf_key(): void
    {
        // Chaque appel tient lieu d'un worker qui démarre : la clé ne doit plus être
        // tirée au hasard, en développement comme en production.
        $config = $this->config(['waffle.secret' => self::strong('r')]);

        self::assertSame(
            SecretFactory::csrf($config, Constant::ENV_DEV),
            SecretFactory::csrf($config, Constant::ENV_DEV),
        );
        self::assertSame(
            SecretFactory::csrf($config, Constant::ENV_PROD),
            SecretFactory::csrf($config, Constant::ENV_DEV),
        );
    }

    /**
     * Deux gestionnaires tiennent lieu de deux workers, construits comme le fait
     * AppKernelFactory : avec le même APP_SECRET, un jeton émis par l'un est accepté
     * par l'autre ; une application dont l'APP_SECRET diffère le refuse.
     */
    #[Test]
    public function a_csrf_token_issued_by_one_worker_validates_on_another(): void
    {
        $config = $this->config(['waffle.secret' => str_repeat('r', 40)]);
        $issuer = new CsrfTokenManager(secret: SecretFactory::csrf($config, Constant::ENV_DEV));
        $verifier = new CsrfTokenManager(secret: SecretFactory::csrf($config, Constant::ENV_DEV));
        $otherApp = new CsrfTokenManager(secret: SecretFactory::csrf($this->config(['waffle.secret' => str_repeat(
            'o',
            40,
        )]), Constant::ENV_DEV));

        $sessionId = bin2hex(random_bytes(16));
        $token = $issuer->issue('form:demo', $sessionId)->getValue();

        self::assertTrue($verifier->validate('form:demo', $sessionId, $token));
        self::assertFalse($otherApp->validate('form:demo', $sessionId, $token));
    }

    #[Test]
    public function the_csrf_key_is_never_app_secret_itself(): void
    {
        // Une « dérivation » par troncature recopierait 32 octets du secret racine.
        $root = self::strong('r') . self::strong('s');
        $key = SecretFactory::csrf($this->config(['waffle.secret' => $root]), Constant::ENV_PROD);

        self::assertSame(32, strlen($key));
        self::assertStringNotContainsString($key, $root);
    }

    #[Test]
    public function an_explicit_csrf_secret_wins_over_app_secret(): void
    {
        $explicit = self::strong('c');
        $config = $this->config([
            'waffle.secret' => self::strong('r'),
            'waffle.security.csrf.secret' => $explicit,
        ]);

        self::assertSame($explicit, SecretFactory::csrf($config, Constant::ENV_PROD));
    }

    #[Test]
    public function the_process_environment_is_read_when_the_config_keys_are_empty(): void
    {
        $config = $this->config(['waffle.secret' => '', 'waffle.security.csrf.secret' => '']);

        putenv('APP_SECRET=' . str_repeat('k', 64));
        self::assertSame(self::CSRF_KEY_OF_64_K, bin2hex(SecretFactory::csrf($config, Constant::ENV_DEV)));

        $explicit = self::strong('e');
        putenv('WAFFLE_CSRF_SECRET=' . $explicit);
        self::assertSame($explicit, SecretFactory::csrf($config, Constant::ENV_PROD));
    }

    #[Test]
    public function production_refuses_a_short_explicit_csrf_secret_even_with_app_secret(): void
    {
        $config = $this->config([
            'waffle.secret' => self::strong('r'),
            'waffle.security.csrf.secret' => str_repeat('c', 20),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_CSRF_SECRET est trop faible pour la production/');

        SecretFactory::csrf($config, Constant::ENV_PROD);
    }

    #[Test]
    public function outside_production_a_short_explicit_csrf_secret_gives_way_to_app_secret(): void
    {
        // Un .env d'avant la dérivation garde WAFFLE_CSRF_SECRET=ChangeMeInProduction
        // (20 octets) : en développement, la clé dérive alors d'APP_SECRET.
        $root = str_repeat('r', 32);
        $withShort = $this->config(['waffle.secret' => $root, 'waffle.security.csrf.secret' => str_repeat('c', 20)]);
        $withoutCsrf = $this->config(['waffle.secret' => $root]);

        self::assertSame(
            SecretFactory::csrf($withoutCsrf, Constant::ENV_DEV),
            SecretFactory::csrf($withShort, Constant::ENV_DEV),
        );
    }

    #[Test]
    public function production_refuses_an_app_secret_shorter_than_32_bytes(): void
    {
        $config = $this->config(['waffle.secret' => str_repeat('r', 31)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_SECRET est trop faible pour la production/');

        SecretFactory::csrf($config, Constant::ENV_PROD);
    }

    #[Test]
    public function production_refuses_to_boot_without_any_csrf_secret(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_SECRET.*WAFFLE_CSRF_SECRET/');

        SecretFactory::csrf($this->config([]), Constant::ENV_PROD);
    }

    #[Test]
    public function outside_production_without_any_secret_the_csrf_key_is_random_per_process(): void
    {
        $first = SecretFactory::csrf($this->config([]), Constant::ENV_DEV);

        self::assertSame(32, strlen($first));
        self::assertNotSame($first, SecretFactory::csrf($this->config([]), Constant::ENV_DEV));
    }

    #[Test]
    public function the_auth_secret_comes_from_its_config_key_then_the_environment(): void
    {
        $fromConfig = self::strong('a');
        self::assertSame($fromConfig, SecretFactory::auth($this->config([
            'waffle.auth.secret' => $fromConfig,
        ]), Constant::ENV_PROD));

        $fromEnv = self::strong('b');
        putenv('WAFFLE_AUTH_SECRET=' . $fromEnv);
        self::assertSame($fromEnv, SecretFactory::auth($this->config([
            'waffle.auth.secret' => '',
        ]), Constant::ENV_PROD));
    }

    #[Test]
    public function the_auth_secret_never_derives_from_app_secret(): void
    {
        // Les autres services du pont partagent ce secret : APP_SECRET, propre à
        // l'application, ne peut pas le remplacer.
        $config = $this->config(['waffle.secret' => str_repeat('r', 64)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/pont d\'authentification/');

        SecretFactory::auth($config, Constant::ENV_PROD);
    }

    #[Test]
    public function outside_production_without_an_auth_secret_it_is_random_per_process(): void
    {
        $first = SecretFactory::auth($this->config([]), Constant::ENV_DEV);

        self::assertSame(32, strlen($first));
        self::assertNotSame($first, SecretFactory::auth($this->config([]), Constant::ENV_DEV));
    }

    /**
     * Tout environnement autre que `dev` et `test` est traité comme la production :
     * `staging`, une faute de frappe ou une casse différente n'ouvrent pas le repli
     * sur un secret éphémère.
     *
     * @return iterable<string, array{string}>
     */
    public static function productionLikeEnvironments(): iterable
    {
        yield 'staging' => [Constant::ENV_STAGING];
        yield 'production' => ['production'];
        yield 'Prod' => ['Prod'];
        yield 'vide' => [''];
    }

    #[Test]
    #[DataProvider('productionLikeEnvironments')]
    public function a_production_like_environment_refuses_a_missing_csrf_secret(string $env): void
    {
        $this->expectException(RuntimeException::class);

        SecretFactory::csrf($this->config([]), $env);
    }

    #[Test]
    #[DataProvider('productionLikeEnvironments')]
    public function a_production_like_environment_refuses_a_missing_auth_secret(string $env): void
    {
        $this->expectException(RuntimeException::class);

        SecretFactory::auth($this->config([]), $env);
    }

    #[Test]
    public function only_dev_and_test_count_as_development(): void
    {
        self::assertFalse(SecretFactory::isProduction(Constant::ENV_DEV));
        self::assertFalse(SecretFactory::isProduction(Constant::ENV_TEST));
        self::assertTrue(SecretFactory::isProduction(Constant::ENV_PROD));
        self::assertTrue(SecretFactory::isProduction(Constant::ENV_STAGING));
        self::assertTrue(SecretFactory::isProduction('Dev'));
    }

    /**
     * S-A04-07 : le marqueur public de .env.example atteint les 32 octets (un projet
     * qui le garde démarre en développement avec la même clé dans chaque worker),
     * mais la production le refuse (valeur d'exemple), quelle que soit la clé qui le porte.
     *
     * @return iterable<string, array{string}>
     */
    public static function secretKeys(): iterable
    {
        yield 'APP_SECRET' => ['waffle.secret'];
        yield 'WAFFLE_CSRF_SECRET' => ['waffle.security.csrf.secret'];
        yield 'WAFFLE_AUTH_SECRET' => ['waffle.auth.secret'];
    }

    #[Test]
    #[DataProvider('secretKeys')]
    public function production_refuses_the_public_placeholder_by_value(string $key): void
    {
        $valid = self::strong('v');
        $config = $this->config([
            'waffle.secret' => $valid,
            'waffle.auth.secret' => $valid,
            $key => SecretFactory::PLACEHOLDER,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/est trop faible pour la production/');

        $key === 'waffle.auth.secret'
            ? SecretFactory::auth($config, Constant::ENV_PROD)
            : SecretFactory::csrf($config, Constant::ENV_PROD);
    }

    /**
     * La clé CSRF ne passe que par CsrfTokenManager, qui n'exige que 32 octets : en
     * développement, le marqueur garde une seule clé pour tous les workers.
     */
    #[Test]
    public function in_development_the_placeholder_is_one_csrf_key_for_every_worker(): void
    {
        self::assertGreaterThanOrEqual(32, strlen(SecretFactory::PLACEHOLDER));
        $config = $this->config(['waffle.secret' => SecretFactory::PLACEHOLDER]);

        $key = SecretFactory::csrf($config, Constant::ENV_DEV);
        self::assertSame($key, SecretFactory::csrf($config, Constant::ENV_DEV));
        new CsrfTokenManager(secret: $key);
    }

    /**
     * Le secret du pont signe aussi les JWT HS256 : StaticKeyResolver (auth) refuse le
     * marqueur (« changeme ») et toute clé trop pauvre. En développement, un tel secret
     * vaut absent : un secret aléatoire propre au processus le remplace, et le journal
     * le signale, au lieu d'un démarrage qui échoue.
     *
     * @return iterable<string, array{string}>
     */
    public static function secretsAuthRefuses(): iterable
    {
        yield 'le marqueur de .env.example' => [SecretFactory::PLACEHOLDER];
        yield '32 fois le même caractère' => [str_repeat('a', 32)];
        yield '32 caractères hexadécimaux (16 octets)' => [bin2hex(random_bytes(16))];
    }

    #[Test]
    #[DataProvider('secretsAuthRefuses')]
    public function in_development_an_auth_secret_auth_would_refuse_falls_back_to_a_random_one(string $refused): void
    {
        $logger = new RecordingLogger();
        $config = $this->config(['waffle.auth.secret' => $refused]);

        $secret = SecretFactory::auth($config, Constant::ENV_DEV, $logger);

        self::assertNotSame($refused, $secret);
        self::assertSame(32, strlen($secret));
        new StaticKeyResolver(['HS256' => $secret]);
        self::assertSame(['warning'], $logger->levels);
        $message = implode("\n", $logger->messages);
        self::assertStringContainsString('WAFFLE_AUTH_SECRET', $message);
        self::assertStringNotContainsString($refused, $message);
    }

    #[Test]
    public function in_development_a_usable_auth_secret_is_kept_without_a_warning(): void
    {
        $logger = new RecordingLogger();
        $usable = bin2hex(random_bytes(32));

        self::assertSame($usable, SecretFactory::auth(
            $this->config(['waffle.auth.secret' => $usable]),
            Constant::ENV_TEST,
            $logger,
        ));
        self::assertSame([], $logger->levels);
    }

    /**
     * S-A04-07 : en production, un secret doit porter de l'entropie, pas seulement
     * 32 caractères. Les valeurs refusées sont fabriquées, jamais écrites en clair.
     *
     * @return iterable<string, array{string}>
     */
    public static function weakSecrets(): iterable
    {
        yield '32 fois le même caractère' => [str_repeat('a', 32)];
        yield '64 fois le même caractère' => [str_repeat('a', 64)];
        yield 'ChangeMe répété' => [str_repeat('ChangeMeInProduction', 2)];
        yield 'ChangeMe répété, séparé' => ['ChangeMeInProduction-ChangeMeInProduction'];
        yield 'le marqueur public' => [SecretFactory::PLACEHOLDER];
        yield '128 bits en hexadécimal' => [bin2hex(random_bytes(16))];
        yield 'base64 de 24 octets' => [base64_encode(random_bytes(24))];
        yield 'motif répété' => [str_repeat(substr(hash('sha256', 'motif'), 0, 16), 4)];
        yield 'peu de caractères distincts' => [strtr(bin2hex(random_bytes(32)), 'abcdef89', '01234567')];
    }

    /**
     * S-A04-07 : la règle est une heuristique de forme, pas une mesure d'entropie.
     * Le message de refus dit ce qui est vérifié, sans promettre de bits aléatoires.
     */
    #[Test]
    public function the_refusal_states_the_enforced_shape_not_an_entropy(): void
    {
        try {
            SecretFactory::auth($this->config(['waffle.auth.secret' => str_repeat('a', 64)]), Constant::ENV_PROD);
            self::fail('Secret faible accepté.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                'au moins 64 caractères hexadécimaux ou 43 caractères base64',
                $e->getMessage(),
            );
            self::assertStringNotContainsString('bits', $e->getMessage());
        }
    }

    /** S-A04-07 : une phrase de passe choisie peut passer la règle ; c'est pourquoi Setup tire le secret. */
    #[Test]
    public function a_chosen_passphrase_can_still_pass(): void
    {
        self::assertTrue(SecretFactory::isStrong('Correct-Horse-Battery-Staple-Mon-Chat-Est-Gris-2026'));
    }

    #[Test]
    #[DataProvider('weakSecrets')]
    public function production_refuses_a_weak_auth_secret(string $weak): void
    {
        self::assertFalse(SecretFactory::isStrong($weak));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_AUTH_SECRET est trop faible pour la production/');

        SecretFactory::auth($this->config(['waffle.auth.secret' => $weak]), Constant::ENV_PROD);
    }

    #[Test]
    #[DataProvider('weakSecrets')]
    public function production_refuses_a_weak_csrf_or_app_secret(string $weak): void
    {
        try {
            SecretFactory::csrf($this->config(['waffle.secret' => $weak]), Constant::ENV_PROD);
            self::fail('APP_SECRET faible accepté.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('APP_SECRET est trop faible pour la production', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/WAFFLE_CSRF_SECRET est trop faible pour la production/');

        SecretFactory::csrf($this->config([
            'waffle.secret' => self::strong(),
            'waffle.security.csrf.secret' => $weak,
        ]), Constant::ENV_PROD);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function strongSecrets(): iterable
    {
        yield 'openssl rand -hex 32' => [bin2hex(random_bytes(32))];
        yield 'openssl rand -base64 32' => [base64_encode(random_bytes(32))];
        yield 'base64url sans remplissage' => [rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')];
    }

    #[Test]
    #[DataProvider('strongSecrets')]
    public function production_accepts_a_generated_secret(string $strong): void
    {
        self::assertTrue(SecretFactory::isStrong($strong));
        self::assertSame($strong, SecretFactory::auth($this->config([
            'waffle.auth.secret' => $strong,
        ]), Constant::ENV_PROD));
        self::assertSame(
            32,
            strlen(SecretFactory::csrf($this->config(['waffle.secret' => $strong]), Constant::ENV_PROD)),
        );
    }

    /**
     * S-A04-07 : le cas du sceptique. Une clé base64 de 44 caractères passe la règle de
     * forme ({@see SecretFactory::isStrong()}), mais ses 32 octets décodés répètent une
     * séquence de 8 octets, décalée d'un nombre d'octets qui n'est pas un multiple de 3 :
     * le texte encodé n'en montre rien. StaticKeyResolver (auth) la refuse. En
     * production, le refus est le nôtre, en français, et nomme la variable sans la valeur.
     */
    #[Test]
    public function production_refuses_in_french_an_auth_secret_the_jwt_resolver_would_refuse(): void
    {
        $key = self::keyWithAHiddenRepeat();
        self::assertSame(44, strlen($key));
        self::assertTrue(SecretFactory::isStrong($key));
        $authRefusal = null;
        try {
            new StaticKeyResolver(['HS256' => $key]);
        } catch (MissingAuthSecretException $e) {
            $authRefusal = $e;
        }

        self::assertNotNull($authRefusal, 'StaticKeyResolver a accepté la clé : le cas du sceptique ne tient plus.');

        $refusal = null;
        try {
            SecretFactory::auth($this->config(['waffle.auth.secret' => $key]), Constant::ENV_PROD);
        } catch (UnusableAuthSecretException $e) {
            $refusal = $e;
        }

        self::assertNotNull($refusal, 'Secret du pont refusé par auth accepté en production.');
        self::assertInstanceOf(RuntimeException::class, $refusal);
        self::assertStringContainsString('WAFFLE_AUTH_SECRET', $refusal->getMessage());
        self::assertStringContainsString('refusé comme clé JWT HS256', $refusal->getMessage());
        self::assertStringNotContainsString($key, $refusal->getMessage());
    }

    /**
     * 32 octets déterministes dont les octets 1 à 8 reviennent aux positions 20 à 27 :
     * un écart de 19 octets, jamais aligné sur les groupes de 3 octets du base64.
     */
    public static function keyWithAHiddenRepeat(): string
    {
        $material = hash('sha256', 'le cas du sceptique', binary: true);
        $material = substr($material, 0, 20) . substr($material, 1, 8) . substr($material, 28);

        return base64_encode($material);
    }

    /** Un secret fort et déterministe : 64 caractères hexadécimaux, sans motif. */
    private static function strong(string $seed = 'secret'): string
    {
        return hash('sha256', $seed);
    }

    /** Le marqueur de .env.example est celui que SecretFactory refuse. */
    #[Test]
    public function the_env_template_carries_the_refused_placeholder(): void
    {
        $template = (string) file_get_contents(APP_ROOT . '/.env.example');

        self::assertStringContainsString('APP_SECRET=' . SecretFactory::PLACEHOLDER . "\n", $template);
        self::assertStringContainsString('WAFFLE_AUTH_SECRET=' . SecretFactory::PLACEHOLDER . "\n", $template);
    }
}
