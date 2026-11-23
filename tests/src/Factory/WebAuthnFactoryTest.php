<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\NonAtomicWebAuthnStoreException;
use App\Factory\WebAuthnFactory;
use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\RedisSharedStore;
use App\Security\WebAuthn\SharedChallengeStore;
use App\Security\WebAuthn\SharedRegistrationStore;
use App\Security\WebAuthn\SignCountRegressionException;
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
use Waffle\Commons\Contracts\Constant\Constant;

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
        WebAuthnFactory::register(
            $container,
            new ArrayConfig([]),
            new ArrayCache(),
            new RecordingLogger(),
            Constant::ENV_TEST,
        );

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
        WebAuthnFactory::register(
            $container,
            new ArrayConfig([]),
            new ArrayCache(),
            new RecordingLogger(),
            Constant::ENV_TEST,
        );
        $repository = $container->get(CredentialRepositoryInterface::class);
        self::assertInstanceOf(CredentialRepositoryInterface::class, $repository);

        $repository->save(new RegisteredCredential('id-1', 'cle', 'user-a', 0));
        $container->reset();

        $after = $container->get(CredentialRepositoryInterface::class);
        self::assertInstanceOf(CredentialRepositoryInterface::class, $after);
        self::assertNotNull($after->findByCredentialId('id-1'));
    }

    /**
     * S-WA-03 : sur Redis, le dépôt offre la comparaison atomique du compteur (script
     * Lua) : l'authenticator s'en sert et ne s'en plaint pas.
     */
    #[Test]
    public function the_redis_backed_repository_claims_compare_and_set(): void
    {
        $logger = new RecordingLogger();
        $container = new Container();

        // Aucune commande n'est envoyée : le pool ne se connecte qu'au premier emprunt.
        WebAuthnFactory::register(
            $container,
            new ArrayConfig(['waffle.cache.adapter' => 'redis']),
            new ArrayCache(),
            $logger,
            Constant::ENV_PROD,
        );

        self::assertInstanceOf(
            SignCountCompareAndSetInterface::class,
            $container->get(CredentialRepositoryInterface::class),
        );
        self::assertSame([], $logger->levels);
    }

    /**
     * S-WA-03 : le cache PSR-16 n'a pas de comparaison atomique (une lecture, puis une
     * écriture). Le dépôt branché dessus ne prétend donc pas en offrir une :
     * l'authenticator le sait, le dit dans le journal, et écrit le compteur par
     * `updateSignCount()`, qui refuse tout recul.
     */
    #[Test]
    public function a_cache_backed_repository_does_not_claim_compare_and_set(): void
    {
        $logger = new RecordingLogger();
        $container = new Container();

        WebAuthnFactory::register($container, new ArrayConfig([]), new ArrayCache(), $logger, Constant::ENV_TEST);

        $repository = $container->get(CredentialRepositoryInterface::class);
        self::assertInstanceOf(CredentialRepositoryInterface::class, $repository);
        self::assertNotInstanceOf(SignCountCompareAndSetInterface::class, $repository);
        self::assertSame(['warning'], $logger->levels);

        // Le dépôt reste complet : enregistrement, lecture et compteur monotone.
        $repository->save(new RegisteredCredential('id-1', 'cle', 'user-a', 4));
        $repository->updateSignCount('id-1', 5);
        self::assertSame(5, $repository->findByCredentialId('id-1')?->signCount());
        self::assertCount(1, $repository->findByUserHandle('user-a'));

        $this->expectException(SignCountRegressionException::class);
        $repository->updateSignCount('id-1', 5);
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

    /**
     * S-WA-03 : en production, un stockage sans comparaison atomique (cache `array` ou
     * `file`) refuse le démarrage : deux assertions concurrentes y feraient reculer le
     * compteur. Le message renvoie à l'adaptateur redis.
     */
    #[Test]
    public function in_production_a_non_atomic_store_refuses_the_boot(): void
    {
        $this->expectException(NonAtomicWebAuthnStoreException::class);
        $this->expectExceptionMessageMatches('/waffle\.cache\.adapter: redis/');

        WebAuthnFactory::register(
            new Container(),
            new ArrayConfig(['waffle.cache.adapter' => 'file']),
            new ArrayCache(),
            new RecordingLogger(),
            'staging',
        );
    }

    /** Sans environnement précisé, la fabrique applique les garde-fous de la production. */
    #[Test]
    public function without_an_environment_the_production_guard_applies(): void
    {
        $this->expectException(NonAtomicWebAuthnStoreException::class);

        WebAuthnFactory::register(new Container(), new ArrayConfig([]), new ArrayCache(), new RecordingLogger());
    }

    /**
     * La cérémonie et le contrôleur partagent la même instance : register-start écrit
     * dans le magasin d'enrôlement que la cérémonie relit, et la cérémonie écrit dans le
     * dépôt de passkeys que l'authenticator consulte.
     */
    #[Test]
    public function the_ceremony_shares_the_registered_stores(): void
    {
        $container = new Container();
        WebAuthnFactory::register(
            $container,
            new ArrayConfig([]),
            new ArrayCache(),
            new RecordingLogger(),
            Constant::ENV_TEST,
        );

        $ceremony = $container->get(WebAuthnCeremony::class);
        self::assertInstanceOf(WebAuthnCeremony::class, $ceremony);

        self::assertSame(
            $container->get(SharedRegistrationStore::class),
            new \ReflectionProperty(WebAuthnCeremony::class, 'registrations')->getValue($ceremony),
        );
        self::assertSame(
            $container->get(CredentialRepositoryInterface::class),
            new \ReflectionProperty(WebAuthnCeremony::class, 'credentials')->getValue($ceremony),
        );
    }
}
