<?php

declare(strict_types=1);

namespace App\Factory;

use App\Exception\SharedAuthKeyException;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;

/**
 * S-A04-03 : la séparation des clés du pont. Chaque secret propre à un usage passe la
 * règle de forme, mais rien ne l'empêchait d'égaler la racine (WAFFLE_AUTH_SECRET) ou
 * le secret d'un autre usage : une même clé signait alors deux usages, en silence.
 *
 * En production, deux clés égales, ou une clé égale à la racine, arrêtent le
 * démarrage ({@see SharedAuthKeyException}) ; hors production, le journal le signale.
 * Les messages nomment les variables, jamais la valeur. Les comparaisons se font en
 * temps constant.
 *
 * Seule exception, le repli d'interopérabilité : `waffle.auth.legacy_raw_assertion_key:
 * true` (faux par défaut) laisse la clé d'assertion valoir le secret brut, pour un pair
 * du pont qui signe encore ses assertions avec lui. Il ne couvre aucun autre usage, et
 * le journal le rappelle à chaque démarrage tant qu'il est posé.
 */
final class AuthKeySeparation
{
    public const string LEGACY_RAW_ASSERTION_KEY = 'waffle.auth.legacy_raw_assertion_key';

    /**
     * @param non-empty-string $root
     * @param array<string, string> $keys Variable d'environnement de l'usage => sa clé résolue.
     *
     * @throws SharedAuthKeyException En production, deux clés égales.
     */
    public static function check(
        ConfigInterface $config,
        #[\SensitiveParameter]
        string $root,
        #[\SensitiveParameter]
        array $keys,
        bool $isProd,
        ?LoggerInterface $logger,
    ): void {
        $legacy = $config->getBool(self::LEGACY_RAW_ASSERTION_KEY) ?? false;
        if ($legacy) {
            $logger?->warning(sprintf(
                '%s est posé : la clé d\'assertion peut valoir le secret brut %s, pour un pair du pont qui '
                . 'ne dérive pas encore ses clés. Retirez-le dès que ce pair dérive la clé d\'assertion '
                . '(HKDF-SHA256, contexte %s).',
                self::LEGACY_RAW_ASSERTION_KEY,
                AuthConstant::SECRET_ENV_KEY,
                SecretFactory::AUTH_ASSERTION_KEY_INFO,
            ));
        }

        $named = [[AuthConstant::SECRET_ENV_KEY, $root]];
        foreach ($keys as $envKey => $key) {
            $named[] = [$envKey, $key];
        }

        $collisions = self::collisions($named, $legacy ? SecretFactory::AUTH_ASSERTION_ENV_KEY : null);
        if ($collisions === []) {
            return;
        }

        if ($isProd) {
            throw SharedAuthKeyException::forCollisions($collisions, self::LEGACY_RAW_ASSERTION_KEY);
        }

        $logger?->warning(sprintf(
            'Clés du pont d\'authentification partagées : %s. La production refusera de démarrer ; '
            . 'chaque usage veut sa propre clé (videz la surcharge pour qu\'elle dérive de %s).',
            implode(' ; ', $collisions),
            AuthConstant::SECRET_ENV_KEY,
        ));
    }

    /**
     * Les paires de variables de même valeur, la racine comprise. `$rawAllowed` nomme
     * l'usage autorisé à valoir la racine (le repli d'interopérabilité), sinon null.
     *
     * @param list<array{string, string}> $named Chaque entrée : la variable, puis sa clé.
     *
     * @return list<string>
     */
    private static function collisions(#[\SensitiveParameter] array $named, ?string $rawAllowed): array
    {
        $collisions = [];
        foreach ($named as $i => [$first, $firstKey]) {
            foreach (array_slice($named, $i + 1) as [$second, $secondKey]) {
                $exempt = $first === AuthConstant::SECRET_ENV_KEY && $second === $rawAllowed;
                if (!$exempt && hash_equals($firstKey, $secondKey)) {
                    $collisions[] = sprintf('%s et %s ont la même valeur', $second, $first);
                }
            }
        }

        return $collisions;
    }
}
