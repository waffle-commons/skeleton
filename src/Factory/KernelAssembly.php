<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;

/**
 * L'objet-paramètre de l'AppKernelFactory (M-app-04) : ce que chacune de ses étapes
 * de montage lit, construit une fois au démarrage du worker et jamais modifié.
 */
final readonly class KernelAssembly
{
    public function __construct(
        public KernelSettings $settings,
        public Container $container,
        public HttpKit $http,
        public SecurityContextInterface $securityContext,
        public MetricsRegistryInterface $metrics,
    ) {}
}
