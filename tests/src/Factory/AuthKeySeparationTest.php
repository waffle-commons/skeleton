<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\SharedAuthKeyException;
use App\Factory\SecretFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * S-A04-03 : les secrets propres à un usage passent la règle de forme, mais rien ne
 * les empêchait d'égaler la racine du pont ou l'un l'autre. En production, deux clés
 * égales, ou une clé égale à WAFFLE_AUTH_SECRET, arrêtent le démarrage ; hors
 * production, le journal le signale. Aucune clé du pont, la racine comprise, ne vaut
 * non plus APP_SECRET ni le secret CSRF explicite. Le message nomme les variables,
 * jamais la valeur.
 *
 * Seule exception : `waffle.auth.legacy_raw_assertion_key`, qui laisse la clé
 * d'assertion valoir le secret brut pour un pair qui ne dérive pas encore, avec un
 * avertissement à chaque démarrage.
 */
final class AuthKeySeparationTest extends AbstractTestCase
{
    private const string LEGACY_KEY = 'waffle.auth.legacy_raw_assertion_key';

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_CSRF_SECRET');

        parent::tearDown();
    }

    /** La reproduction : assertion et JWT valent la racine, en production. */
    #[Test]
    public function production_refuses_overrides_equal_to_the_root(): void
    {
        $root = self::strong('racine');
        $config = new ArrayConfig([
            'waffle.auth.secret' => $root,
            'waffle.auth.assertion_secret' => $root,
            'waffle.auth.jwt.secret' => $root,
        ]);

        $message = self::refusal($config);

        self::assertStringContainsString('WAFFLE_AUTH_ASSERTION_SECRET', $message);
        self::assertStringContainsString('WAFFLE_AUTH_JWT_SECRET', $message);
        self::assertStringContainsString('WAFFLE_AUTH_SECRET', $message);
        self::assertStringNotContainsString($root, $message);
    }

    #[Test]
    public function production_refuses_two_equal_purpose_overrides(): void
    {
        $shared = self::strong('partagé');
        $config = new ArrayConfig([
            'waffle.auth.secret' => self::strong('racine'),
            'waffle.auth.jwt.secret' => $shared,
            'waffle.auth.oauth.transaction_secret' => $shared,
        ]);

        $message = self::refusal($config);

        self::assertStringContainsString('WAFFLE_AUTH_JWT_SECRET', $message);
        self::assertStringContainsString('WAFFLE_AUTH_OAUTH_SECRET', $message);
        self::assertStringNotContainsString('WAFFLE_AUTH_ASSERTION_SECRET', $message);
        self::assertStringNotContainsString($shared, $message);
    }

    /** Un seul secret par environnement suffit : une surcharge égale à la racine aussi. */
    #[Test]
    public function production_refuses_one_override_equal_to_the_root(): void
    {
        $root = self::strong('racine');

        $message = self::refusal(new ArrayConfig([
            'waffle.auth.secret' => $root,
            'waffle.auth.oauth.transaction_secret' => $root,
        ]));

        self::assertStringContainsString('WAFFLE_AUTH_OAUTH_SECRET', $message);
        self::assertStringContainsString('WAFFLE_AUTH_SECRET', $message);
    }

    #[Test]
    public function outside_production_equal_keys_are_logged_and_kept(): void
    {
        $root = self::strong('racine');
        $logger = new RecordingLogger();

        $keys = SecretFactory::authKeys(
            new ArrayConfig([
                'waffle.auth.secret' => $root,
                'waffle.auth.assertion_secret' => $root,
                'waffle.auth.jwt.secret' => $root,
            ]),
            Constant::ENV_DEV,
            $logger,
        );

        self::assertSame($root, $keys->assertion);
        self::assertSame(['warning'], $logger->levels);
        $message = implode("\n", $logger->messages);
        self::assertStringContainsString('WAFFLE_AUTH_ASSERTION_SECRET', $message);
        self::assertStringContainsString('WAFFLE_AUTH_JWT_SECRET', $message);
        self::assertStringNotContainsString($root, $message);
    }

    /** Le repli d'interopérabilité : la clé d'assertion vaut le secret brut, sur demande explicite. */
    #[Test]
    public function the_legacy_flag_lets_the_assertion_key_be_the_raw_root(): void
    {
        $root = self::strong('racine');
        $logger = new RecordingLogger();

        $keys = SecretFactory::authKeys(
            new ArrayConfig([
                'waffle.auth.secret' => $root,
                'waffle.auth.assertion_secret' => $root,
                self::LEGACY_KEY => true,
            ]),
            Constant::ENV_PROD,
            $logger,
        );

        self::assertSame($root, $keys->assertion);
        self::assertNotSame($root, $keys->jwt);
        self::assertSame(['warning'], $logger->levels);
        self::assertStringContainsString(self::LEGACY_KEY, implode("\n", $logger->messages));
        self::assertStringNotContainsString($root, implode("\n", $logger->messages));
    }

    /** Le drapeau couvre la clé d'assertion seule : un JWT signé avec la racine reste refusé. */
    #[Test]
    public function the_legacy_flag_never_covers_another_purpose(): void
    {
        $root = self::strong('racine');

        $message = self::refusal(new ArrayConfig([
            'waffle.auth.secret' => $root,
            'waffle.auth.assertion_secret' => $root,
            'waffle.auth.jwt.secret' => $root,
            self::LEGACY_KEY => true,
        ]));

        self::assertStringContainsString('WAFFLE_AUTH_JWT_SECRET', $message);
    }

    /** Le drapeau posé sans effet reste signalé à chaque démarrage. */
    #[Test]
    public function the_legacy_flag_warns_even_when_it_is_unused(): void
    {
        $logger = new RecordingLogger();

        SecretFactory::authKeys(
            new ArrayConfig([
                'waffle.auth.secret' => self::strong('racine'),
                self::LEGACY_KEY => true,
            ]),
            Constant::ENV_PROD,
            $logger,
        );

        self::assertSame(['warning'], $logger->levels);
        self::assertStringContainsString(self::LEGACY_KEY, implode("\n", $logger->messages));
    }

    #[Test]
    public function distinct_overrides_boot_in_production(): void
    {
        $logger = new RecordingLogger();

        $keys = SecretFactory::authKeys(
            new ArrayConfig([
                'waffle.auth.secret' => self::strong('racine'),
                'waffle.auth.assertion_secret' => self::strong('assertion'),
                'waffle.auth.jwt.secret' => self::strong('jwt'),
                'waffle.auth.oauth.transaction_secret' => self::strong('oauth'),
            ]),
            Constant::ENV_PROD,
            $logger,
        );

        self::assertSame(self::strong('jwt'), $keys->jwt);
        self::assertSame([], $logger->levels);
    }

    /**
     * Une clé du pont égale à un secret propre à l'application : APP_SECRET (dont la clé
     * CSRF dérive) ou le secret CSRF explicite.
     *
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function keysSharedWithTheApplication(): iterable
    {
        $root = self::strong('racine');
        $shared = self::strong('partagé');

        yield 'JWT égal à APP_SECRET' => [
            ['waffle.auth.secret' => $root, 'waffle.secret' => $shared, 'waffle.auth.jwt.secret' => $shared],
            'WAFFLE_AUTH_JWT_SECRET',
            'APP_SECRET',
        ];
        yield 'assertion égale au secret CSRF' => [
            [
                'waffle.auth.secret' => $root,
                'waffle.security.csrf.secret' => $shared,
                'waffle.auth.assertion_secret' => $shared,
            ],
            'WAFFLE_AUTH_ASSERTION_SECRET',
            'WAFFLE_CSRF_SECRET',
        ];
        yield 'OAuth égal au secret CSRF' => [
            [
                'waffle.auth.secret' => $root,
                'waffle.security.csrf.secret' => $shared,
                'waffle.auth.oauth.transaction_secret' => $shared,
            ],
            'WAFFLE_AUTH_OAUTH_SECRET',
            'WAFFLE_CSRF_SECRET',
        ];
        yield 'racine égale à APP_SECRET' => [
            ['waffle.auth.secret' => $root, 'waffle.secret' => $root],
            'WAFFLE_AUTH_SECRET',
            'APP_SECRET',
        ];
        yield 'racine égale au secret CSRF' => [
            ['waffle.auth.secret' => $root, 'waffle.security.csrf.secret' => $root],
            'WAFFLE_AUTH_SECRET',
            'WAFFLE_CSRF_SECRET',
        ];
    }

    /**
     * En production, le démarrage est refusé ; le message nomme les deux variables,
     * jamais la valeur.
     *
     * @param array<string, string> $values
     */
    #[Test]
    #[DataProvider('keysSharedWithTheApplication')]
    public function production_refuses_a_key_equal_to_an_application_secret(
        array $values,
        string $bridgeVariable,
        string $applicationVariable,
    ): void {
        $message = self::refusal(new ArrayConfig($values));

        self::assertStringContainsString($bridgeVariable, $message);
        self::assertStringContainsString($applicationVariable, $message);
        foreach ($values as $value) {
            self::assertStringNotContainsString($value, $message);
        }
    }

    /**
     * Hors production (dev et test), le journal le signale, sans la valeur.
     *
     * @param array<string, string> $values
     */
    #[Test]
    #[DataProvider('keysSharedWithTheApplication')]
    public function outside_production_a_key_equal_to_an_application_secret_is_logged(
        array $values,
        string $bridgeVariable,
        string $applicationVariable,
    ): void {
        foreach ([Constant::ENV_DEV, Constant::ENV_TEST] as $env) {
            $logger = new RecordingLogger();

            SecretFactory::authKeys(new ArrayConfig($values), $env, $logger);

            self::assertSame(['warning'], $logger->levels, $env);
            $message = implode("\n", $logger->messages);
            self::assertStringContainsString($bridgeVariable, $message, $env);
            self::assertStringContainsString($applicationVariable, $message, $env);
            foreach ($values as $value) {
                self::assertStringNotContainsString($value, $message, $env);
            }
        }
    }

    /** APP_SECRET compte aussi quand il vient de l'environnement du processus. */
    #[Test]
    public function an_application_secret_from_the_environment_is_compared_too(): void
    {
        $shared = self::strong('partagé');
        putenv('APP_SECRET=' . $shared);

        $message = self::refusal(new ArrayConfig([
            'waffle.auth.secret' => self::strong('racine'),
            'waffle.auth.jwt.secret' => $shared,
        ]));

        self::assertStringContainsString('APP_SECRET et WAFFLE_AUTH_JWT_SECRET', $message);
    }

    /** Le repli d'interopérabilité ne couvre jamais APP_SECRET ni le secret CSRF. */
    #[Test]
    public function the_legacy_flag_never_covers_an_application_secret(): void
    {
        $root = self::strong('racine');

        $message = self::refusal(new ArrayConfig([
            'waffle.auth.secret' => $root,
            'waffle.auth.assertion_secret' => $root,
            'waffle.secret' => $root,
            self::LEGACY_KEY => true,
        ]));

        self::assertStringContainsString('APP_SECRET', $message);
        self::assertStringNotContainsString('WAFFLE_AUTH_ASSERTION_SECRET et WAFFLE_AUTH_SECRET', $message);

        $message = self::refusal(new ArrayConfig([
            'waffle.auth.secret' => $root,
            'waffle.security.csrf.secret' => self::strong('csrf'),
            'waffle.auth.assertion_secret' => self::strong('csrf'),
            self::LEGACY_KEY => true,
        ]));

        self::assertStringContainsString('WAFFLE_CSRF_SECRET et WAFFLE_AUTH_ASSERTION_SECRET', $message);
    }

    /** APP_SECRET et le secret CSRF ne sont pas comparés entre eux : la paire ne relève pas du pont. */
    #[Test]
    public function app_secret_and_the_csrf_secret_are_not_compared(): void
    {
        $logger = new RecordingLogger();
        $application = self::strong('application');

        SecretFactory::authKeys(
            new ArrayConfig([
                'waffle.auth.secret' => self::strong('racine'),
                'waffle.secret' => $application,
                'waffle.security.csrf.secret' => $application,
            ]),
            Constant::ENV_PROD,
            $logger,
        );

        self::assertSame([], $logger->levels);
    }

    private static function refusal(ArrayConfig $config): string
    {
        try {
            SecretFactory::authKeys($config, Constant::ENV_PROD);
        } catch (SharedAuthKeyException $exception) {
            self::assertStringContainsString('production', $exception->getMessage());

            return $exception->getMessage();
        }

        self::fail('Des clés du pont égales ont démarré en production.');
    }

    /** @return non-empty-string */
    private static function strong(string $seed): string
    {
        return 'k' . hash('sha256', $seed);
    }
}
