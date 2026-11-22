<?php

declare(strict_types=1);

namespace App\Factory;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Telemetry\Collector\GcCollector;
use Waffle\Commons\Telemetry\Collector\MemoryCollector;
use Waffle\Commons\Telemetry\Collector\PoolUtilizationCollector;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use Waffle\Commons\Telemetry\Middleware\MetricsMiddleware;

/**
 * Télémétrie de l'application (AXE 5 / OBS-02), hors de l'AppKernelFactory pour
 * tenir sa complexité sous le seuil de 50.
 *
 * Compteurs en mémoire partagée APCu (jamais sur le tas worker), repli no-op sans
 * APCu. L'accès à `/waffle-metrics` et au rapport détaillé de `/readyz` suit une
 * seule règle, lue dans `waffle.telemetry.metrics.*` (S-A01-08) : le jeton porteur
 * `token` (32 octets ou plus, sinon le démarrage est refusé) ou une adresse TCP de
 * `allowed_ips`. Rien par défaut : sans l'un ni l'autre, personne, boucle locale
 * comprise. Derrière un proxy qui n'ajoute aucun en-tête de transfert, chaque client
 * paraît venir du proxy : configurez alors le jeton et laissez la liste vide.
 */
final class MetricsFactory
{
    private const string KEY = 'waffle.telemetry.metrics.';

    /** Le magasin APCu, ou null sans APCu. */
    public static function store(): ?ApcuMetricStore
    {
        return ApcuMetricStore::isAvailable() ? new ApcuMetricStore() : null;
    }

    /** Le registre des métriques : sur le magasin APCu, ou no-op sans lui. */
    public static function registry(?ApcuMetricStore $store): MetricsRegistryInterface
    {
        return $store !== null ? new MetricsRegistry($store) : new NullMetricsRegistry();
    }

    /**
     * Les collecteurs exportés : mémoire, GC, pools, le registre, et le magasin APCu
     * lui-même, qui exporte `waffle_metrics_series_dropped_total`.
     *
     * @return list<MetricsCollectorInterface>
     */
    public static function collectors(MetricsRegistryInterface $registry, ?ApcuMetricStore $store): array
    {
        $collectors = [new MemoryCollector(), new GcCollector(), new PoolUtilizationCollector()];
        if ($registry instanceof MetricsCollectorInterface) {
            $collectors[] = $registry;
        }

        if ($store !== null) {
            $collectors[] = $store;
        }

        return $collectors;
    }

    /** Le jeton porteur de `token` ; vide vaut absent. */
    public static function token(ConfigInterface $config): ?string
    {
        $token = $config->getString(self::KEY . 'token') ?? '';

        return $token !== '' ? $token : null;
    }

    /**
     * Les adresses `REMOTE_ADDR` exactes de `allowed_ips` (une entrée qui n'est pas
     * une chaîne est ignorée) ; vide par défaut.
     *
     * @return list<string>
     */
    public static function allowedIps(ConfigInterface $config): array
    {
        return ConfigList::strings($config, self::KEY . 'allowed_ips');
    }

    /** `/waffle-metrics`, fail-closed (404 hors de la règle d'accès). */
    public static function middleware(
        ConfigInterface $config,
        MetricsRegistryInterface $registry,
        ?ApcuMetricStore $store,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): MetricsMiddleware {
        return new MetricsMiddleware(
            new PrometheusExporter(self::collectors($registry, $store)),
            $responseFactory,
            $streamFactory,
            self::token($config),
            self::allowedIps($config),
        );
    }

    /** `/healthz` et `/readyz` ; le rapport détaillé suit la règle d'accès de `/waffle-metrics`. */
    public static function probes(
        ConfigInterface $config,
        ReadinessProbe $readiness,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
    ): ProbeMiddleware {
        return new ProbeMiddleware(
            $readiness,
            $responseFactory,
            $streamFactory,
            self::token($config),
            self::allowedIps($config),
        );
    }
}
