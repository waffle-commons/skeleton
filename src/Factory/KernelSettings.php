<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Config\Config;

/**
 * Ce que l'AppKernelFactory lit avant d'assembler quoi que ce soit : l'environnement,
 * le mode debug, la racine de l'application, sa configuration et ses hôtes de confiance.
 */
final readonly class KernelSettings
{
    /** @param list<string> $trustedHosts */
    public function __construct(
        public string $env,
        public bool $debug,
        public string $root,
        public Config $config,
        public array $trustedHosts,
    ) {}
}
