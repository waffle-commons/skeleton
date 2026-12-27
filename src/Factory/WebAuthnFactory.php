<?php

declare(strict_types=1);

namespace App\Factory;

use App\Controller\WebAuthnController;
use App\Controller\WebAuthnRegistrationController;
use App\Exception\NonAtomicWebAuthnStoreException;
use App\Routing\ExcludingRouter;
use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\PlainWriteCredentialRepository;
use App\Security\WebAuthn\RedisSharedStore;
use App\Security\WebAuthn\RegistrationMode;
use App\Security\WebAuthn\RegistrationPolicy;
use App\Security\WebAuthn\SharedChallengeStore;
use App\Security\WebAuthn\SharedCredentialRepository;
use App\Security\WebAuthn\SharedRegistrationStore;
use App\Security\WebAuthn\SharedStoreInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Auth\WebAuthn\WebAuthnLibAdapter;
use Waffle\Commons\Config\Exception\InvalidConfigurationException;
use Waffle\Commons\Contracts\Auth\AuthenticatorInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant as CacheConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Routing\RouterInterface;

/**
 * WebAuthn / passkeys du squelette (AXE6 / AUTH-01), hors de l'AppKernelFactory.
 *
 * Le cœur cryptographique (WebAuthnLibAdapter, sans état) enveloppe
 * `web-auth/webauthn-lib`. Les parties avec état sont fournies par l'application et
 * vivent dans un stockage partagé par tous les workers, jamais en mémoire : les
 * défis d'enrôlement et de connexion (usage unique) et le dépôt de passkeys de
 * référence. Avec `waffle.cache.adapter: redis`, ce stockage est Redis (commandes
 * atomiques, sous `waffle.auth.webauthn.redis_prefix`) ; sinon le cache PSR-16, que
 * seuls les environnements `dev` et `test` acceptent (S-WA-03).
 *
 * `waffle.auth.webauthn.enabled: false` coupe le tout : ni routes de cérémonie, ni
 * magasins, ni authenticator, et donc aucun garde-fou du stockage. Une application de
 * production sans passkeys démarre alors sur un cache `file` ou `array`.
 *
 * `waffle.auth.webauthn.registration` dit qui peut enregistrer une passkey
 * ({@see RegistrationMode}) : tout client en `dev` et en `test`, personne ailleurs tant
 * que l'application ne choisit pas. La connexion n'en dépend pas.
 */
final class WebAuthnFactory
{
    /**
     * Vérification de l'utilisateur exigée par défaut : un gabarit de connexion sans
     * mot de passe refuse une assertion sans le drapeau UV (code PIN, biométrie).
     */
    public const string DEFAULT_USER_VERIFICATION = 'required';

    /** La clé qui active les passkeys ; absente, elle vaut true (la démo les livre). */
    public const string ENABLED_KEY = 'waffle.auth.webauthn.enabled';

    private const string KEY = 'waffle.auth.webauthn.';

    /** Vrai sauf quand `waffle.auth.webauthn.enabled` vaut false. */
    public static function enabled(ConfigInterface $config): bool
    {
        return $config->getBool(self::ENABLED_KEY) ?? true;
    }

    /**
     * L'authenticator WebAuthn à placer dans le pont, câblé par {@see self::register()},
     * ou aucun quand les passkeys sont désactivées : rien n'est alors enregistré.
     *
     * @return list<AuthenticatorInterface>
     *
     * @throws NonAtomicWebAuthnStoreException Passkeys activées sur un stockage non atomique hors développement.
     */
    public static function authenticators(
        ContainerInterface $container,
        ConfigInterface $config,
        CacheInterface $cache,
        LoggerInterface $logger,
        string $env = Constant::ENV_PROD,
    ): array {
        if (!self::enabled($config)) {
            return [];
        }

        return [self::register($container, $config, $cache, $logger, $env)];
    }

    /**
     * Le routeur démarré tel quel, ou sans les routes que la configuration ferme : toutes
     * les cérémonies quand les passkeys sont désactivées, l'enrôlement seul en mode
     * {@see RegistrationMode::Disabled}. Leurs chemins répondent alors comme un chemin
     * inconnu.
     *
     * @throws InvalidConfigurationException Un mode d'enrôlement inconnu.
     */
    public static function router(
        ConfigInterface $config,
        RouterInterface $booted,
        string $env = Constant::ENV_PROD,
    ): RouterInterface {
        if (!self::enabled($config)) {
            return ExcludingRouter::of($booted, [WebAuthnController::class, WebAuthnRegistrationController::class]);
        }

        if (RegistrationMode::of($config, $env) === RegistrationMode::Disabled) {
            return ExcludingRouter::of($booted, [WebAuthnRegistrationController::class]);
        }

        return $booted;
    }

    /**
     * Le vérificateur, réglé par `waffle.auth.webauthn.*` : `rp_id`, `rp_name`,
     * `allowed_origins` et `user_verification` (`required` ou `preferred`).
     *
     * @throws \Waffle\Commons\Auth\WebAuthn\Exception\WebAuthnException Sur une
     *         valeur de `user_verification` inconnue : le démarrage est refusé.
     */
    public static function verifier(ConfigInterface $config): WebAuthnLibAdapter
    {
        return new WebAuthnLibAdapter(
            relyingPartyId: $config->getString(self::KEY . 'rp_id') ?? 'localhost',
            relyingPartyName: $config->getString(self::KEY . 'rp_name') ?? 'Waffle Skeleton',
            allowedOrigins: ConfigList::strings($config, self::KEY . 'allowed_origins', ['https://localhost']),
            userVerification: $config->getString(self::KEY . 'user_verification') ?? self::DEFAULT_USER_VERIFICATION,
        );
    }

    /** Le stockage partagé : Redis quand le cache l'est, le cache PSR-16 sinon. */
    public static function store(ConfigInterface $config, CacheInterface $cache): SharedStoreInterface
    {
        if ($config->getString('waffle.cache.adapter') !== CacheConstant::BACKEND_REDIS) {
            return new CacheSharedStore($cache);
        }

        $prefix = $config->getString(self::KEY . 'redis_prefix') ?? '';

        return new RedisSharedStore(
            RedisPoolFactory::create($config->getString('waffle.cache.redis_dsn') ?? 'redis://127.0.0.1:6379'),
            $prefix !== '' ? $prefix : RedisSharedStore::DEFAULT_PREFIX,
        );
    }

    /**
     * Enregistre le dépôt de passkeys, les deux magasins de cérémonie et la cérémonie
     * (qui rejoue les options d'enrôlement côté serveur), puis rend l'authenticator
     * qui vérifie l'assertion entrante. `$logger` reçoit l'avertissement de
     * l'authenticator quand un dépôt n'offre pas la comparaison atomique du compteur.
     *
     * S-WA-03 : hors développement (`$env` autre que `dev` et `test`, la production par
     * défaut), un stockage sans comparaison atomique refuse le démarrage ; en `dev` et
     * `test`, le cache PSR-16 sert, avec l'avertissement de l'authenticator.
     *
     * En mode {@see RegistrationMode::Open}, les passkeys du dépôt de référence expirent
     * ({@see SharedCredentialRepository::DEMO_TTL}) : n'importe qui en crée.
     *
     * @throws NonAtomicWebAuthnStoreException Un stockage non atomique hors développement.
     * @throws InvalidConfigurationException Un mode d'enrôlement inconnu.
     */
    public static function register(
        ContainerInterface $container,
        ConfigInterface $config,
        CacheInterface $cache,
        LoggerInterface $logger,
        string $env = Constant::ENV_PROD,
    ): WebAuthnAuthenticator {
        $verifier = self::verifier($config);
        $store = self::store($config, $cache);
        if (!$store instanceof RedisSharedStore && SecretFactory::isProduction($env)) {
            throw NonAtomicWebAuthnStoreException::forAdapter(
                $config->getString('waffle.cache.adapter') ?? CacheConstant::BACKEND_ARRAY,
            );
        }

        $mode = RegistrationMode::of($config, $env);
        $shared = new SharedCredentialRepository(
            $store,
            $mode === RegistrationMode::Open ? SharedCredentialRepository::DEMO_TTL : null,
        );
        $credentials = self::credentials($store, $shared);
        $challenges = new SharedChallengeStore($store);
        $registrations = new SharedRegistrationStore($store);
        $container->set(CredentialRepositoryInterface::class, $credentials);
        $container->set(SharedCredentialRepository::class, $shared);
        $container->set(SharedChallengeStore::class, $challenges);
        $container->set(SharedRegistrationStore::class, $registrations);
        $container->set(RegistrationPolicy::class, new RegistrationPolicy($mode));
        $container->set(WebAuthnCeremony::class, new WebAuthnCeremony($verifier, $credentials, $registrations));

        return new WebAuthnAuthenticator($verifier, $challenges, $credentials, $logger);
    }

    /**
     * S-WA-03 : le dépôt ne promet la comparaison atomique du compteur que sur Redis
     * (script Lua). Sur le cache PSR-16 (dev et test seulement), qui lit puis écrit, il
     * ne la promet pas : l'authenticator le signale dans le journal et écrit le compteur
     * par `updateSignCount()`, qui refuse un compteur qui n'avance pas sur la valeur lue,
     * sans empêcher une écriture concurrente de le faire reculer.
     */
    private static function credentials(
        SharedStoreInterface $store,
        SharedCredentialRepository $shared,
    ): CredentialRepositoryInterface {
        return $store instanceof RedisSharedStore ? $shared : new PlainWriteCredentialRepository($shared);
    }
}
