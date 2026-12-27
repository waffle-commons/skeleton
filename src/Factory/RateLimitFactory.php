<?php

declare(strict_types=1);

namespace App\Factory;

use App\Middleware\OnlyOnPathsMiddleware;
use App\Middleware\RefusedCredentialsMiddleware;
use App\Security\RefusalBucket;
use App\Security\RefusalMarks;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Auth\AuthenticatorInterface;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\RateLimit\LimiterStateStorageInterface;
use Waffle\Commons\Contracts\RateLimit\TokenBucket;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Data\Connection\RedisConnectionPool;
use Waffle\Commons\Data\RateLimit\RedisLimiterStateStorage;
use Waffle\Commons\Http\ClientIp\TrustedProxyClientIpResolver;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Security\RateLimit\RateLimiter;
use Waffle\Commons\Security\RateLimit\StorageFailureMode;

/**
 * Limitation de débit de l'application (NET-01, RFC-017 §3.1), hors de
 * l'AppKernelFactory pour tenir sa complexité sous le seuil de 50.
 *
 * Trois seaux à jetons partagés dans Redis (jamais en mémoire du worker) :
 * - sonde de disponibilité ({@see self::probes()}), monté devant ProbeMiddleware et
 *   compté par instance et par IP sur `/readyz` seul : chaque sonde interroge la base, et
 *   RFC-023 interdit d'en cacher le résultat (S-A02-09) ;
 * - pré-authentification ({@see self::preAuthentication()}), monté devant le pont
 *   d'authentification : il compte les identifiants refusés, par IP cliente, et arrête
 *   l'adresse qui en a trop présenté avant que le suivant soit évalué ;
 * - post-authentification ({@see self::middleware()}), compté par sujet authentifié,
 *   sinon par IP cliente.
 *
 * L'IP est résolue derrière les proxys de confiance. Pas de middleware (null) quand
 * `waffle.security.rate_limit.enabled` n'est pas vrai. Une panne de Redis applique
 * `on_storage_failure` avec un avertissement et la métrique `waffle_ratelimit_storage_errors_total`.
 * Chaque refus est journalisé et compté (`waffle_ratelimit_denials_total`). Une IPv6
 * compte par son préfixe de `ipv6_prefix_length` bits (64 par défaut).
 */
final class RateLimitFactory
{
    /** Préfixe Redis des seaux pré-authentification, distinct des seaux post-authentification. */
    public const string PRE_AUTH_PREFIX = RedisLimiterStateStorage::DEFAULT_PREFIX . self::PRE_AUTH_SUFFIX;

    /** Ce qui sépare les seaux pré-authentification des autres, sous le même préfixe. */
    private const string PRE_AUTH_SUFFIX = 'preauth:';

    /** Ce qui sépare les seaux de la sonde de disponibilité, sous le même préfixe. */
    private const string PROBE_SUFFIX = 'probe:';

    private const string PROBE_KEY = self::KEY . 'probes.';

    /** Une sonde par seconde pour chaque source ; un kubelet en envoie une toutes les 5 à 10 s. */
    private const int DEFAULT_PROBE_CAPACITY = 60;

    private const string KEY = 'waffle.security.rate_limit.';

    private const string PRE_AUTH_KEY = self::KEY . 'pre_auth.';

    private const int DEFAULT_CAPACITY = 120;

    /** Dix identifiants refusés par minute et par adresse, succès non comptés. */
    private const int DEFAULT_PRE_AUTH_CAPACITY = 10;

    private const int DEFAULT_PERIOD_SECONDS = 60;

    /**
     * Le limiteur post-authentification : par sujet quand il est connu, par IP sinon.
     */
    public static function middleware(
        ConfigInterface $config,
        SecurityContextInterface $securityContext,
        ResponseFactoryInterface $responseFactory,
        LoggerInterface $logger,
        ?MetricsRegistryInterface $metrics = null,
    ): ?RateLimitMiddleware {
        if ($config->getBool(self::KEY . 'enabled') !== true) {
            return null;
        }

        $bucket = new TokenBucket(
            $config->getInt(self::KEY . 'capacity') ?? self::DEFAULT_CAPACITY,
            $config->getInt(self::KEY . 'period_seconds') ?? self::DEFAULT_PERIOD_SECONDS,
        );

        $observers = new RateLimitObservers($logger, $metrics);
        $storage = new RedisLimiterStateStorage(self::redis($config), self::prefix($config));

        return self::enforce(
            $config,
            self::limiter($config, $storage, $bucket, $observers),
            $securityContext,
            $responseFactory,
            $observers,
        );
    }

    /**
     * Le limiteur pré-authentification, à monter juste avant AuthenticationMiddleware : il
     * compte les identifiants refusés, par IP cliente. Une requête sans identifiant, ou dont
     * l'identifiant est accepté, ne coûte rien ; après `pre_auth.capacity` refus (10 par
     * défaut) en `pre_auth.period_seconds` secondes (60), l'adresse reçoit 429 pendant une
     * période dès qu'elle présente un identifiant. `pre_auth.enabled: false` le retire seul.
     *
     * @param list<AuthenticatorInterface> $authenticators Les schémas du pont.
     */
    public static function preAuthentication(
        ConfigInterface $config,
        SecurityContextInterface $securityContext,
        ResponseFactoryInterface $responseFactory,
        RateLimitObservers $observers,
        array $authenticators,
    ): ?RefusedCredentialsMiddleware {
        if (
            $config->getBool(self::KEY . 'enabled') !== true
            || $config->getBool(self::PRE_AUTH_KEY . 'enabled') === false
        ) {
            return null;
        }

        $bucket = new TokenBucket(
            $config->getInt(self::PRE_AUTH_KEY . 'capacity') ?? self::DEFAULT_PRE_AUTH_CAPACITY,
            $config->getInt(self::PRE_AUTH_KEY . 'period_seconds') ?? self::DEFAULT_PERIOD_SECONDS,
        );
        $redis = self::redis($config);
        $prefix = self::prefix($config) . self::PRE_AUTH_SUFFIX;
        $marks = new RefusalMarks($redis, $prefix . 'stop:');
        $limit = static fn(LimiterStateStorageInterface $storage): RateLimitMiddleware => self::enforce(
            $config,
            self::limiter($config, $storage, $bucket, $observers),
            $securityContext,
            $responseFactory,
            $observers,
        );

        return new RefusedCredentialsMiddleware(
            $authenticators,
            gate: $limit($marks),
            charge: $limit(new RefusalBucket(new RedisLimiterStateStorage($redis, $prefix), $marks)),
        );
    }

    /**
     * Le seau de la sonde de disponibilité, à monter juste avant ProbeMiddleware :
     * `/readyz` seul (la vivacité ne touche aucune dépendance), compté par instance et par
     * IP : le kubelet et le répartiteur sondent toutes les instances depuis une même
     * adresse, et un seau commun les déclarerait indisponibles toutes à la fois.
     * `probes.capacity` (60 par défaut) et `probes.period_seconds` (60) ;
     * `probes.enabled: false` le retire seul. Une panne de Redis laisse toujours
     * passer : la disponibilité ne doit pas dépendre du limiteur.
     */
    public static function probes(
        ConfigInterface $config,
        SecurityContextInterface $securityContext,
        ResponseFactoryInterface $responseFactory,
        LoggerInterface $logger,
        ?MetricsRegistryInterface $metrics = null,
    ): ?OnlyOnPathsMiddleware {
        if (
            $config->getBool(self::KEY . 'enabled') !== true
            || $config->getBool(self::PROBE_KEY . 'enabled') === false
        ) {
            return null;
        }

        $bucket = new TokenBucket(
            $config->getInt(self::PROBE_KEY . 'capacity') ?? self::DEFAULT_PROBE_CAPACITY,
            $config->getInt(self::PROBE_KEY . 'period_seconds') ?? self::DEFAULT_PERIOD_SECONDS,
        );
        $limiter = new RateLimiter(
            new RedisLimiterStateStorage(
                self::redis($config),
                self::prefix($config) . self::PROBE_SUFFIX . self::instance($config) . ':',
            ),
            $bucket,
            StorageFailureMode::Open,
            $logger,
            $metrics,
        );

        return new OnlyOnPathsMiddleware(
            [ProbeMiddleware::READINESS_PATH],
            self::enforce(
                $config,
                $limiter,
                $securityContext,
                $responseFactory,
                new RateLimitObservers($logger, $metrics),
            ),
        );
    }

    /** Le middleware d'un limiteur : IP résolue derrière les proxys, préfixe IPv6 configuré. */
    private static function enforce(
        ConfigInterface $config,
        RateLimiter $limiter,
        SecurityContextInterface $securityContext,
        ResponseFactoryInterface $responseFactory,
        RateLimitObservers $observers,
    ): RateLimitMiddleware {
        return new RateLimitMiddleware(
            $limiter,
            self::clientIp($config),
            $securityContext,
            $responseFactory,
            $config->getInt(self::KEY . 'ipv6_prefix_length') ?? RateLimitMiddleware::DEFAULT_IPV6_PREFIX_LENGTH,
            $observers->logger,
            $observers->metrics,
        );
    }

    /** Le limiteur d'un seau, avec le mode de panne de `on_storage_failure`. */
    private static function limiter(
        ConfigInterface $config,
        LimiterStateStorageInterface $storage,
        TokenBucket $bucket,
        RateLimitObservers $observers,
    ): RateLimiter {
        return new RateLimiter(
            $storage,
            $bucket,
            StorageFailureMode::tryFrom($config->getString(self::KEY . 'on_storage_failure') ?? '')
            ?? StorageFailureMode::Open,
            $observers->logger,
            $observers->metrics,
        );
    }

    /** Le Redis de `redis_dsn`, où vivent les seaux. */
    private static function redis(ConfigInterface $config): RedisConnectionPool
    {
        return RedisPoolFactory::create($config->getString(key: self::KEY . 'redis_dsn') ?? 'redis://127.0.0.1:6379');
    }

    /**
     * Le nom de cette instance : `probes.instance`, sinon son nom d'hôte (celui du pod sous
     * Kubernetes, l'identifiant du conteneur sous Docker).
     */
    private static function instance(ConfigInterface $config): string
    {
        $name = $config->getString(self::PROBE_KEY . 'instance') ?? '';

        return $name !== '' ? $name : (string) gethostname();
    }

    /**
     * Le préfixe Redis des seaux : `redis_prefix`, sinon `waffle:ratelimit:`. Deux
     * applications sur un même Redis, ou une suite de tests, y prennent chacune le leur.
     */
    private static function prefix(ConfigInterface $config): string
    {
        $prefix = $config->getString(self::KEY . 'redis_prefix') ?? '';

        return $prefix !== '' ? $prefix : RedisLimiterStateStorage::DEFAULT_PREFIX;
    }

    /**
     * L'IP cliente, résolue derrière `trusted_proxies` (une entrée qui n'est pas une chaîne
     * est ignorée) : la clé des seaux, et le client que nomme le journal de chaque refus.
     */
    public static function clientIp(ConfigInterface $config): TrustedProxyClientIpResolver
    {
        return new TrustedProxyClientIpResolver(ConfigList::strings($config, self::KEY . 'trusted_proxies'));
    }
}
