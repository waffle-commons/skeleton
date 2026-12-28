<?php

declare(strict_types=1);

namespace App\Factory;

use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;

/**
 * Ce qui garde la trace d'un limiteur : le journal de ses refus et pannes, et le
 * registre de leurs métriques (absent ⇒ rien n'est compté).
 */
final readonly class RateLimitObservers
{
    public function __construct(
        public LoggerInterface $logger,
        public ?MetricsRegistryInterface $metrics = null,
    ) {}
}
