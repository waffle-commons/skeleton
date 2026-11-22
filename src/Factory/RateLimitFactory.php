<?php

declare(strict_types=1);

namespace App\Factory;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\RateLimit\TokenBucket;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Data\RateLimit\RedisLimiterStateStorage;
use Waffle\Commons\Http\ClientIp\TrustedProxyClientIpResolver;
use Waffle\Commons\Security\Middleware\RateLimitMiddleware;
use Waffle\Commons\Security\RateLimit\RateLimiter;
use Waffle\Commons\Security\RateLimit\StorageFailureMode;

/**
 * Limitation de débit de l'application (NET-01, RFC-017 §3.1), hors de
 * l'AppKernelFactory pour tenir sa complexité sous le seuil de 50.
 *
 * Deux seaux à jetons partagés dans Redis (jamais en mémoire du worker) :
 * - pré-authentification ({@see self::preAuthentication()}), monté devant le pont
 *   d'authentification et compté par IP cliente : un identifiant refusé lève avant
 *   le second limiteur, ce premier seau compte donc chaque tentative (S-A06-01) ;
 * - post-authentification ({@see self::middleware()}), compté par sujet authentifié,
 *   sinon par IP cliente.
 *
 * L'IP est résolue derrière les proxys de confiance. Pas de middleware (null) quand
 * `waffle.security.rate_limit.enabled` n'est pas vrai. Une panne de Redis applique
 * `on_storage_failure` avec un avertissement et la métrique `waffle_ratelimit_storage_errors_total`.
 */
final class RateLimitFactory
{
    /** Préfixe Redis des seaux pré-authentification, distinct des seaux post-authentification. */
    public const string PRE_AUTH_PREFIX = RedisLimiterStateStorage::DEFAULT_PREFIX . self::PRE_AUTH_SUFFIX;

    /** Ce qui sépare les seaux pré-authentification des autres, sous le même préfixe. */
    private const string PRE_AUTH_SUFFIX = 'preauth:';

    private const string KEY = 'waffle.security.rate_limit.';

    private const string PRE_AUTH_KEY = self::KEY . 'pre_auth.';

    private const int DEFAULT_CAPACITY = 120;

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

        return new RateLimitMiddleware(
            self::limiter($config, self::prefix($config), $bucket, $logger, $metrics),
            self::clientIp($config),
            $securityContext,
            $responseFactory,
        );
    }

    /**
     * Le limiteur pré-authentification, à monter juste avant AuthenticationMiddleware :
     * aucune identité n'est encore connue, chaque requête compte donc pour son IP
     * cliente. `pre_auth.capacity` et `pre_auth.period_seconds` reprennent par défaut
     * ceux du seau principal ; `pre_auth.enabled: false` le retire seul.
     */
    public static function preAuthentication(
        ConfigInterface $config,
        SecurityContextInterface $securityContext,
        ResponseFactoryInterface $responseFactory,
        LoggerInterface $logger,
        ?MetricsRegistryInterface $metrics = null,
    ): ?RateLimitMiddleware {
        if (
            $config->getBool(self::KEY . 'enabled') !== true
            || $config->getBool(self::PRE_AUTH_KEY . 'enabled') === false
        ) {
            return null;
        }

        $bucket = new TokenBucket(
            $config->getInt(self::PRE_AUTH_KEY . 'capacity')
            ?? $config->getInt(self::KEY . 'capacity')
            ?? self::DEFAULT_CAPACITY,
            $config->getInt(self::PRE_AUTH_KEY . 'period_seconds')
            ?? $config->getInt(self::KEY . 'period_seconds')
            ?? self::DEFAULT_PERIOD_SECONDS,
        );

        return new RateLimitMiddleware(
            self::limiter($config, self::prefix($config) . self::PRE_AUTH_SUFFIX, $bucket, $logger, $metrics),
            self::clientIp($config),
            $securityContext,
            $responseFactory,
        );
    }

    /** Le limiteur d'un seau : son état dans Redis, sous `$prefix`. */
    private static function limiter(
        ConfigInterface $config,
        string $prefix,
        TokenBucket $bucket,
        LoggerInterface $logger,
        ?MetricsRegistryInterface $metrics,
    ): RateLimiter {
        return new RateLimiter(
            new RedisLimiterStateStorage(
                RedisPoolFactory::create($config->getString(key: self::KEY . 'redis_dsn') ?? 'redis://127.0.0.1:6379'),
                $prefix,
            ),
            $bucket,
            StorageFailureMode::tryFrom($config->getString(self::KEY . 'on_storage_failure') ?? '')
            ?? StorageFailureMode::Open,
            $logger,
            $metrics,
        );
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

    /** L'IP cliente, résolue derrière `trusted_proxies` (une entrée qui n'est pas une chaîne est ignorée). */
    private static function clientIp(ConfigInterface $config): TrustedProxyClientIpResolver
    {
        return new TrustedProxyClientIpResolver(ConfigList::strings($config, self::KEY . 'trusted_proxies'));
    }
}
