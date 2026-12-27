<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\RegistrationMode;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Config\Exception\InvalidConfigurationException;

/**
 * `waffle.auth.webauthn.registration` : ouvert en dev et en test, fermé partout ailleurs
 * tant que l'application ne choisit pas.
 */
final class RegistrationModeTest extends AbstractTestCase
{
    /** @return iterable<string, array{array<string, string>, string, RegistrationMode}> */
    public static function modes(): iterable
    {
        yield 'dev, sans réglage' => [[], 'dev', RegistrationMode::Open];
        yield 'test, sans réglage' => [[], 'test', RegistrationMode::Open];
        yield 'prod, sans réglage' => [[], 'prod', RegistrationMode::Disabled];
        yield 'environnement inconnu, sans réglage' => [[], 'staging', RegistrationMode::Disabled];
        yield 'variable vide' => [[RegistrationMode::KEY => ''], 'prod', RegistrationMode::Disabled];
        yield 'ouvert en prod, par choix' => [[RegistrationMode::KEY => 'open'], 'prod', RegistrationMode::Open];
        yield 'comptes existants' => [
            [RegistrationMode::KEY => 'authenticated'],
            'prod',
            RegistrationMode::Authenticated,
        ];
        yield 'fermé en dev' => [[RegistrationMode::KEY => 'disabled'], 'dev', RegistrationMode::Disabled];
    }

    /** @param array<string, string> $configured */
    #[Test]
    #[DataProvider('modes')]
    public function the_mode_is_the_configured_one_or_the_environments_default(
        array $configured,
        string $env,
        RegistrationMode $expected,
    ): void {
        self::assertSame($expected, RegistrationMode::of(new ArrayConfig($configured), $env));
    }

    /** Une faute de frappe ne doit ni ouvrir l'enrôlement, ni le fermer en silence. */
    #[Test]
    public function an_unknown_mode_refuses_the_boot(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(
            'waffle.auth.webauthn.registration vaut « Open » : choisissez open, authenticated ou disabled.',
        );

        RegistrationMode::of(new ArrayConfig([RegistrationMode::KEY => 'Open']), 'prod');
    }
}
