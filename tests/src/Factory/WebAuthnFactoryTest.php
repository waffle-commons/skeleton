<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Controller\HelloController;
use App\Controller\WebAuthnController;
use App\Controller\WebAuthnRegistrationController;
use App\Exception\NonAtomicWebAuthnStoreException;
use App\Factory\WebAuthnFactory;
use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\RedisSharedStore;
use App\Security\WebAuthn\RegistrationMode;
use App\Security\WebAuthn\SharedChallengeStore;
use App\Security\WebAuthn\SharedRegistrationStore;
use App\Security\WebAuthn\SignCountRegressionException;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use AppTests\Fixture\TestRedis;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Auth\WebAuthn\Exception\WebAuthnException;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\SignCountCompareAndSetInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Routing\MatchedRoute;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Routing\Router;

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

    /**
     * S-WA-03 : passkeys désactivées, rien n'est câblé (ni dépôt, ni magasins, ni
     * cérémonie, ni authenticator) et le garde-fou du stockage ne s'applique pas : la
     * production démarre sur un cache `file`.
     */
    #[Test]
    public function disabled_passkeys_wire_nothing_and_skip_the_store_guard(): void
    {
        $container = new Container();

        $authenticators = WebAuthnFactory::authenticators(
            $container,
            new ArrayConfig([WebAuthnFactory::ENABLED_KEY => false, 'waffle.cache.adapter' => 'file']),
            new ArrayCache(),
            new RecordingLogger(),
            Constant::ENV_PROD,
        );

        self::assertSame([], $authenticators);
        // Le conteneur résout un nom de classe concret à la demande : seul le contrat
        // du dépôt dit si register() a câblé quelque chose.
        self::assertFalse($container->has(CredentialRepositoryInterface::class));
    }

    /** Activées par défaut (la clé absente vaut true) : un seul authenticator, câblé par register(). */
    #[Test]
    public function passkeys_are_enabled_by_default(): void
    {
        $container = new Container();

        self::assertTrue(WebAuthnFactory::enabled(new ArrayConfig([])));
        self::assertCount(1, WebAuthnFactory::authenticators(
            $container,
            new ArrayConfig([]),
            new ArrayCache(),
            new RecordingLogger(),
            Constant::ENV_TEST,
        ));
        self::assertTrue($container->has(CredentialRepositoryInterface::class));
    }

    /** Activées sur un stockage non atomique, la production refuse toujours de démarrer. */
    #[Test]
    public function enabled_passkeys_keep_the_production_store_guard(): void
    {
        $this->expectException(NonAtomicWebAuthnStoreException::class);

        WebAuthnFactory::authenticators(
            new Container(),
            new ArrayConfig([WebAuthnFactory::ENABLED_KEY => true, 'waffle.cache.adapter' => 'file']),
            new ArrayCache(),
            new RecordingLogger(),
            Constant::ENV_PROD,
        );
    }

    /**
     * Un enrôlement ouvert à tous écrit des passkeys de démonstration, qui expirent ; une
     * passkey ajoutée à un compte reste.
     */
    #[Test]
    public function only_the_passkeys_of_an_open_registration_expire(): void
    {
        foreach (['open' => 0, 'authenticated' => 2] as $mode => $persistent) {
            $prefix = TestRedis::prefix();
            $container = new Container();
            WebAuthnFactory::register(
                $container,
                new ArrayConfig([
                    'waffle.cache.adapter' => 'redis',
                    'waffle.cache.redis_dsn' => TestRedis::dsn(),
                    self::KEY . 'redis_prefix' => $prefix,
                    RegistrationMode::KEY => $mode,
                ]),
                new ArrayCache(),
                new RecordingLogger(),
            );
            $repository = $container->get(CredentialRepositoryInterface::class);
            self::assertInstanceOf(CredentialRepositoryInterface::class, $repository);

            try {
                $repository->save(new RegisteredCredential('id-1', 'cle', 'user-a', 1));
                $repository->updateSignCount('id-1', 2);

                self::assertSame(2, TestRedis::count($prefix), $mode);
                self::assertSame($persistent, TestRedis::persistent($prefix), $mode);
            } finally {
                TestRedis::purge($prefix);
            }
        }
    }

    /**
     * Enrôlement fermé (le défaut de la production), le routeur ne perd que les deux routes
     * d'enrôlement : la connexion par passkey reste. Ouvert, il est rendu tel quel.
     */
    #[Test]
    public function a_disabled_registration_drops_only_its_routes(): void
    {
        $booted = new Router(APP_ROOT . '/src/Controller')->boot(new Container());
        $kept = array_values(array_filter(
            $booted->getRoutes(),
            static fn(MatchedRoute $route): bool => $route->className !== WebAuthnRegistrationController::class,
        ));
        self::assertCount(count($booted->getRoutes()) - 2, $kept);
        self::assertContains(WebAuthnController::class, array_map(
            static fn(MatchedRoute $route): string => $route->className,
            $kept,
        ));

        self::assertSame($kept, WebAuthnFactory::router(new ArrayConfig([]), $booted)->getRoutes());
        foreach (['open', 'authenticated'] as $mode) {
            self::assertSame($booted, WebAuthnFactory::router(new ArrayConfig([
                RegistrationMode::KEY => $mode,
            ]), $booted));
        }
    }

    /**
     * Passkeys désactivées, le routeur perd toutes les routes WebAuthn et garde les autres,
     * dans le même ordre : un chemin de cérémonie tombe sur l'attrape-tout.
     */
    #[Test]
    public function disabled_passkeys_drop_the_webauthn_routes(): void
    {
        $booted = new Router(APP_ROOT . '/src/Controller')->boot(new Container());
        $kept = array_values(array_filter(
            $booted->getRoutes(),
            static fn(MatchedRoute $route): bool => !in_array(
                $route->className,
                [WebAuthnController::class, WebAuthnRegistrationController::class],
                true,
            ),
        ));
        self::assertCount(count($booted->getRoutes()) - 3, $kept);

        $router = WebAuthnFactory::router(new ArrayConfig([WebAuthnFactory::ENABLED_KEY => false]), $booted);

        self::assertSame($kept, $router->getRoutes());
        $match = $router->matchRequest(new ServerRequestFactory()->createServerRequest(
            'GET',
            'https://localhost/webauthn/register-start',
        ));
        self::assertSame(HelloController::class, $match?->className);
        self::assertSame('catchAll', $match->method);
        $hello = $router->matchRequest(new ServerRequestFactory()->createServerRequest('GET', 'https://localhost/'));
        self::assertSame('index', $hello?->method);

        self::assertSame($booted, WebAuthnFactory::router(new ArrayConfig([]), $booted, Constant::ENV_DEV));
    }

    /**
     * Le routeur filtré est déjà démarré : `boot()` le rend tel quel.
     *
     * @deprecated depuis la 0.1.0-beta8 : teste RouterInterface::boot(), déprécié (B15) ;
     *             retiré avec lui en 1.0.0-RC1
     */
    #[Test]
    public function the_filtered_router_is_already_booted(): void
    {
        $booted = new Router(APP_ROOT . '/src/Controller')->boot(new Container());
        $router = WebAuthnFactory::router(new ArrayConfig([WebAuthnFactory::ENABLED_KEY => false]), $booted);

        self::assertSame($router, $router->boot(new Container()));
    }
}
