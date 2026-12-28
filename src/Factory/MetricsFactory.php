<?php

declare(strict_types=1);

namespace App\Factory;

use App\Exception\WeakSecretException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;
use Waffle\Commons\Pipeline\Middleware\ProbeMiddleware;
use Waffle\Commons\Telemetry\Collector\GcCollector;
use Waffle\Commons\Telemetry\Collector\MemoryCollector;
use Waffle\Commons\Telemetry\Collector\PoolUtilizationCollector;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;
use Waffle\Commons\Telemetry\Middleware\MetricsMiddleware;
use Waffle\Commons\Utils\Security\KeyMaterial;

/**
 * Télémétrie de l'application (AXE 5 / OBS-02), hors de l'AppKernelFactory pour
 * tenir sa complexité sous le seuil de 50.
 *
 * Compteurs en mémoire partagée APCu (jamais sur le tas worker), repli no-op sans
 * APCu. L'accès à `/waffle-metrics` et au rapport détaillé de `/readyz` suit une
 * seule règle, lue dans `waffle.telemetry.metrics.*` (S-A01-08) : le jeton porteur
 * `token` (METRICS_TOKEN, sous la règle unique des secrets, {@see self::token()}) ou une adresse TCP de
 * `allowed_ips`. Rien par défaut : sans l'un ni l'autre, personne, boucle locale
 * comprise. Derrière un proxy qui n'ajoute aucun en-tête de transfert, chaque client
 * paraît venir du proxy : configurez alors le jeton et laissez la liste vide.
 */
final class MetricsFactory
{
    private const string KEY = 'waffle.telemetry.metrics.';

    /** La variable d'environnement que `token` interpole (config/app.yaml). */
    public const string TOKEN_ENV_KEY = 'METRICS_TOKEN';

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

    /**
     * Le jeton porteur de `token` ; vide vaut absent. S-A04-07 : l'application lui
     * applique la règle complète des secrets (KeyMaterial d'utils), celle que
     * ProbeMiddleware (pipeline) et MetricsMiddleware (telemetry) appliquent aussi.
     * Elle la tient avant eux : en production, un jeton qu'elle refuse arrête le
     * démarrage, en français, sans la valeur ; hors production, il est ignoré (aucun
     * accès par jeton) et `$logger` le signale, le journal de sécurité à défaut.
     *
     * `$env` vaut, à défaut, `waffle.env`, puis la production (fail-closed).
     *
     * @throws WeakSecretException En production, un jeton que la règle refuse.
     */
    public static function token(ConfigInterface $config, ?string $env = null, ?LoggerInterface $logger = null): ?string
    {
        $token = $config->getString(self::KEY . 'token') ?? '';
        if ($token === '') {
            return null;
        }

        if (KeyMaterial::isStrong($token)) {
            return $token;
        }

        if (SecretFactory::isProduction($env ?? $config->getString('waffle.env') ?? Constant::ENV_PROD)) {
            throw WeakSecretException::forVariable(self::TOKEN_ENV_KEY);
        }

        ($logger ?? LoggerFactory::create(LogChannel::SECURITY))->warning(sprintf(
            '%s est ignoré hors production : la règle des secrets le refuse (moins de %d octets de '
            . 'matière de clé une fois l\'hexadécimal ou le base64 décodé, moins de %d octets distincts, '
            . 'séquence de %d octets répétée ou « changeme ») ; aucun accès par jeton à /waffle-metrics '
            . 'ni au rapport de /readyz. Générez-en un : openssl rand -hex 32.',
            self::TOKEN_ENV_KEY,
            KeyMaterial::MIN_BYTES,
            KeyMaterial::MIN_DISTINCT_BYTES,
            KeyMaterial::REPEAT_WINDOW,
        ));

        return null;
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

    /** `/waffle-metrics`, fail-closed : hors de la règle d'accès, un chemin inconnu comme un autre. */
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
            LoggerFactory::create(LogChannel::SECURITY),
            RateLimitFactory::clientIp($config),
            $registry,
        );
    }

    /**
     * `/healthz` et `/readyz` ; le rapport détaillé suit la règle d'accès de `/waffle-metrics`.
     * Sur les deux, un jeton porteur refusé est journalisé et compté.
     */
    public static function probes(
        ConfigInterface $config,
        ReadinessProbe $readiness,
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
        MetricsRegistryInterface $registry,
    ): ProbeMiddleware {
        return new ProbeMiddleware(
            $readiness,
            $responseFactory,
            $streamFactory,
            self::token($config),
            self::allowedIps($config),
            LoggerFactory::create(LogChannel::SECURITY),
            RateLimitFactory::clientIp($config),
            $registry,
        );
    }
}
