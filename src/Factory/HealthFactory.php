<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Cache\Health\CacheHealthCheck;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant as CacheConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionPoolInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Data\Health\ConnectionPoolHealthCheck;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;

/**
 * Sondes de disponibilité (OPS-01, RFC-023 §3.3), hors de l'AppKernelFactory pour
 * tenir sa complexité sous le seuil de 50.
 */
final class HealthFactory
{
    /**
     * S-A10-07 : la sonde rend son verdict en 2,5 s au plus, sous le `timeoutSeconds: 3`
     * de la sonde Kubernetes documentée : une dépendance lente la fait échouer au lieu
     * de la laisser expirer côté kubelet.
     */
    public const float READINESS_DEADLINE_SECONDS = 2.5;

    /**
     * Le pool relationnel toujours ; le cache seulement s'il est adossé à Redis (un
     * cache mémoire répondrait toujours « up »). Le cache reçu est le cache brut, pas
     * le décorateur mesuré : une sonde toutes les quelques secondes fausserait le
     * ratio hits/misses. Aucune sonde n'est indispensable d'elle-même : seuls les noms
     * listés dans `waffle.health.required` le sont (RFC-023 §3.2), et la liste est vide
     * par défaut. Le hook preStop crée `waffle.health.drain_marker` ; tant qu'il existe,
     * /readyz répond 503 (OPS-02, RFC-023 §5.1).
     */
    public static function readiness(
        ConfigInterface $config,
        ConnectionPoolInterface $pool,
        CacheInterface $cache,
        MetricsRegistryInterface $metrics,
    ): ReadinessProbe {
        $checks = [new ConnectionPoolHealthCheck($pool, critical: false)];
        if ($config->getString('waffle.cache.adapter') === CacheConstant::BACKEND_REDIS) {
            $checks[] = new CacheHealthCheck($cache);
        }

        return new ReadinessProbe(
            $checks,
            ConfigList::strings($config, 'waffle.health.required'),
            $metrics,
            $config->getString(key: 'waffle.health.drain_marker'),
            self::READINESS_DEADLINE_SECONDS,
        );
    }
}
