<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\SharedAuthKeyException;
use App\Factory\SecretFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * S-A04-03 : les secrets propres à un usage passent la règle de forme, mais rien ne
 * les empêchait d'égaler la racine du pont ou l'un l'autre. En production, deux clés
 * égales, ou une clé égale à WAFFLE_AUTH_SECRET, arrêtent le démarrage ; hors
 * production, le journal le signale. Le message nomme les variables, jamais la valeur.
 *
 * Seule exception : `waffle.auth.legacy_raw_assertion_key`, qui laisse la clé
 * d'assertion valoir le secret brut pour un pair qui ne dérive pas encore, avec un
 * avertissement à chaque démarrage.
 */
final class AuthKeySeparationTest extends AbstractTestCase
{
    private const string LEGACY_KEY = 'waffle.auth.legacy_raw_assertion_key';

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
