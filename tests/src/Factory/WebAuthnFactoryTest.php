<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\WebAuthnFactory;
use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\RedisSharedStore;
use App\Security\WebAuthn\SharedChallengeStore;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\Exception\WebAuthnException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;

/**
 * Câblage WebAuthn du squelette (AXE6 / AUTH-01) : la vérification de l'utilisateur
 * se règle par `waffle.auth.webauthn.user_verification` et vaut `required` par
 * défaut (un gabarit sans mot de passe) ; les défis et les passkeys vivent dans le
 * stockage partagé et survivent au reset du conteneur de fin de requête.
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
        WebAuthnFactory::register($container, new ArrayConfig([]), new ArrayCache(), new RecordingLogger());

        $store = $container->get(SharedChallengeStore::class);
        self::assertInstanceOf(SharedChallengeStore::class, $store);
        $ceremony = $container->get(WebAuthnCeremony::class);
        self::assertInstanceOf(WebAuthnCeremony::class, $ceremony);

        $ceremonyId = str_repeat('ab', 16);
        $store->remember($ceremonyId, $ceremony->startAuthentication(userHandle: ''));
        $container->reset();

        $after = $container->get(SharedChallengeStore::class);
        self::assertInstanceOf(SharedChallengeStore::class, $after);
        self::assertNotNull($after->take($ceremonyId));
    }

    /** S-W1-03 : une passkey enregistrée à une requête sert à la suivante, après le reset. */
    #[Test]
    public function a_registered_passkey_survives_the_end_of_request_reset(): void
    {
        $container = new Container();
        WebAuthnFactory::register($container, new ArrayConfig([]), new ArrayCache(), new RecordingLogger());
        $repository = $container->get(CredentialRepositoryInterface::class);
        self::assertInstanceOf(CredentialRepositoryInterface::class, $repository);

        $repository->save(new RegisteredCredential('id-1', 'cle', 'user-a', 0));
        $container->reset();

        $after = $container->get(CredentialRepositoryInterface::class);
        self::assertInstanceOf(CredentialRepositoryInterface::class, $after);
        self::assertNotNull($after->findByCredentialId('id-1'));
    }

    /** Le dépôt offre la comparaison atomique du compteur : l'authenticator ne s'en plaint pas. */
    #[Test]
    public function the_reference_repository_raises_no_clone_detection_warning(): void
    {
        $logger = new RecordingLogger();
        $container = new Container();

        WebAuthnFactory::register($container, new ArrayConfig([]), new ArrayCache(), $logger);

        self::assertInstanceOf(
            SignCountCompareAndSetInterface::class,
            $container->get(CredentialRepositoryInterface::class),
        );
        self::assertSame([], $logger->levels);
    }

    #[Test]
    public function the_shared_store_is_redis_when_the_cache_is(): void
    {
        self::assertInstanceOf(RedisSharedStore::class, WebAuthnFactory::store(new ArrayConfig([
            'waffle.cache.adapter' => 'redis',
        ]), new ArrayCache()));
        self::assertInstanceOf(RedisSharedStore::class, WebAuthnFactory::store(new ArrayConfig([
            'waffle.cache.adapter' => 'redis',
            self::KEY . 'redis_prefix' => 'app:webauthn:',
        ]), new ArrayCache()));
        self::assertInstanceOf(CacheSharedStore::class, WebAuthnFactory::store(new ArrayConfig([
            'waffle.cache.adapter' => 'file',
        ]), new ArrayCache()));
    }
}
