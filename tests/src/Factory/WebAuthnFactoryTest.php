<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\WebAuthnFactory;
use App\Security\WebAuthn\CacheChallengeStore;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\Exception\WebAuthnException;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;

/**
 * Câblage WebAuthn du squelette (AXE6 / AUTH-01) : la vérification de l'utilisateur
 * se règle par `waffle.auth.webauthn.user_verification` et vaut `required` par
 * défaut (un gabarit sans mot de passe), et le magasin de défis survit au reset
 * du conteneur de fin de requête.
 */
final class WebAuthnFactoryTest extends AbstractTestCase
{
    private const string KEY = 'waffle.auth.webauthn.';

    #[Test]
    public function user_verification_is_required_by_default(): void
    {
        $options = WebAuthnFactory::verifier(new ArrayConfig([]))->createAssertionOptions()->toJson();

        self::assertStringContainsString('"userVerification":"required"', $options);
    }

    #[Test]
    public function user_verification_follows_the_configuration(): void
    {
        $options = WebAuthnFactory::verifier(new ArrayConfig([self::KEY . 'user_verification' => 'preferred']))
            ->createAssertionOptions()
            ->toJson();

        self::assertStringContainsString('"userVerification":"preferred"', $options);
    }

    #[Test]
    public function an_unsupported_user_verification_refuses_to_boot(): void
    {
        $this->expectException(WebAuthnException::class);

        WebAuthnFactory::verifier(new ArrayConfig([self::KEY . 'user_verification' => 'discouraged']));
    }

    #[Test]
    public function the_challenge_store_survives_the_end_of_request_reset(): void
    {
        $container = new Container();
        $verifier = WebAuthnFactory::verifier(new ArrayConfig([]));
        WebAuthnFactory::register($container, $verifier, new ArrayCache());

        $store = $container->get(CacheChallengeStore::class);
        self::assertInstanceOf(CacheChallengeStore::class, $store);
        $ceremony = $container->get(WebAuthnCeremony::class);
        self::assertInstanceOf(WebAuthnCeremony::class, $ceremony);
        self::assertInstanceOf(
            CredentialRepositoryInterface::class,
            $container->get(CredentialRepositoryInterface::class),
        );

        $ceremonyId = str_repeat('ab', 16);
        $store->remember($ceremonyId, $ceremony->startAuthentication(userHandle: ''));
        $container->reset();

        $after = $container->get(CacheChallengeStore::class);
        self::assertInstanceOf(CacheChallengeStore::class, $after);
        self::assertNotNull($after->take($ceremonyId));
    }
}
