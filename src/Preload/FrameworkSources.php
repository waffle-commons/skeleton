<?php

declare(strict_types=1);

namespace App\Preload;

/**
 * Les fichiers du framework que config/preload.php précharge : ceux du dossier src/ de
 * chaque paquet installé sous vendor/waffle-commons/ (D10).
 *
 * La sélection compare des chemins réels, jamais une sous-chaîne : le chemin du projet
 * peut lui-même contenir « /waffle-commons/ » (le conteneur de développement monte le
 * monorepo sous /waffle-commons), « /tests/ » ou « /bin/ ». Les chemins de la carte de
 * classes de Composer passent par vendor/composer/.., et les paquets du workspace sont
 * des liens symboliques : realpath() ramène les deux côtés au même chemin. Les tests et
 * les scripts d'un paquet vivent hors de src/, donc hors du préchargement.
 */
final readonly class FrameworkSources
{
    /**
     * @param list<string> $roots les dossiers src/ en chemins réels, chacun terminé par un séparateur
     */
    private function __construct(
        private array $roots,
    ) {}

    /**
     * Les dossiers src/ des paquets installés sous `$vendorDir`/waffle-commons/ ; aucun si
     * le dossier n'existe pas.
     */
    public static function in(string $vendorDir): self
    {
        $packages = $vendorDir . '/waffle-commons';
        $entries = is_dir($packages) ? scandir($packages) : false;

        $roots = [];
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $source = realpath($packages . '/' . $entry . '/src');
            if ($source !== false && is_dir($source)) {
                $roots[] = $source . DIRECTORY_SEPARATOR;
            }
        }

        return new self($roots);
    }

    /**
     * Vrai quand `$file` existe et se trouve sous le dossier src/ d'un paquet du framework.
     */
    public function contains(string $file): bool
    {
        $real = realpath($file);

        return $real !== false && array_any($this->roots, static fn(string $root): bool => str_starts_with(
            $real,
            $root,
        ));
    }
}
