<?php

declare(strict_types=1);

namespace App\Factory;

use Waffle\Commons\Contracts\Config\ConfigInterface;

/**
 * Listes de chaînes lues dans la configuration : hôtes de confiance, origines
 * CORS et WebAuthn, hôtes SSRF autorisés, hôtes d'assertion. `getArray()` ne
 * vérifie que le tableau ; ses éléments sont vérifiés ici, un à un. Une entrée qui
 * n'est pas une chaîne est écartée : elle ne pourrait jamais correspondre et ferait
 * échouer les primitives de sécurité qui comparent des chaînes.
 */
final class ConfigList
{
    /**
     * @param list<string> $default La liste rendue quand la clé est absente.
     *
     * @return list<string>
     */
    public static function strings(ConfigInterface $config, string $key, array $default = []): array
    {
        $values = $config->getArray(key: $key);
        if ($values === null) {
            return $default;
        }

        $strings = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                continue;
            }

            $strings[] = $value;
        }

        return $strings;
    }
}
