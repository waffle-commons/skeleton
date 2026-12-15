<?php

declare(strict_types=1);

namespace App\Factory;

use App\Exception\SharedAuthKeyException;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Security\Csrf\Constant as CsrfConstant;

/**
 * S-A04-03 : la séparation des clés du pont. Chaque secret propre à un usage passe la
 * règle de forme, mais rien ne l'empêchait d'égaler la racine (WAFFLE_AUTH_SECRET) ou
 * le secret d'un autre usage : une même clé signait alors deux usages, en silence.
 *
 * Aucune clé du pont, la racine comprise, ne vaut non plus un secret propre à
 * l'application, quand il est renseigné : APP_SECRET (dont la clé CSRF dérive) ou
 * WAFFLE_CSRF_SECRET. La racine est partagée avec les autres services du pont, qui
 * pourraient sinon signer les jetons CSRF de l'application. APP_SECRET et le secret
 * CSRF ne sont pas comparés entre eux : cette paire ne relève pas du pont.
 *
 * En production, deux clés égales, une clé égale à la racine, ou une clé du pont égale
 * à un secret de l'application, arrêtent le démarrage ({@see SharedAuthKeyException}) ;
 * hors production, le journal le signale.
 * Les messages nomment les variables, jamais la valeur. Les comparaisons se font en
 * temps constant.
 *
 * Seule exception, le repli d'interopérabilité : `waffle.auth.legacy_raw_assertion_key:
 * true` (faux par défaut) laisse la clé d'assertion valoir le secret brut, pour un pair
 * du pont qui signe encore ses assertions avec lui. Il ne couvre aucun autre usage, et
 * le journal le rappelle à chaque démarrage tant qu'il est posé. Il n'exempte jamais
 * APP_SECRET ni le secret CSRF.
 */
final class AuthKeySeparation
{
    public const string LEGACY_RAW_ASSERTION_KEY = 'waffle.auth.legacy_raw_assertion_key';

    /**
     * @param array<string, string> $keys Variable d'environnement => clé du pont résolue, la racine
     *                                    (WAFFLE_AUTH_SECRET) comprise.
     * @param array<string, string> $applicationSecrets Variable d'environnement => valeur brute,
     *                                                  pour chaque secret de l'application renseigné.
     *
     * @throws SharedAuthKeyException En production, deux clés égales.
     */
    public static function check(
        ConfigInterface $config,
        #[\SensitiveParameter]
        array $keys,
        #[\SensitiveParameter]
        array $applicationSecrets,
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

        $named = [];
        foreach ($keys as $envKey => $key) {
            $named[] = [$envKey, $key];
        }
        $bridgeCount = count($named);
        foreach ($applicationSecrets as $envKey => $secret) {
            $named[] = [$envKey, $secret];
        }

        $collisions = self::collisions($named, $bridgeCount, $legacy ? SecretFactory::AUTH_ASSERTION_ENV_KEY : null);
        if ($collisions === []) {
            return;
        }

        if ($isProd) {
            throw SharedAuthKeyException::forCollisions($collisions, self::LEGACY_RAW_ASSERTION_KEY);
        }

        $logger?->warning(sprintf(
            'Clés du pont d\'authentification partagées : %s. La production refusera de démarrer ; '
            . 'chaque usage veut sa propre clé (videz la surcharge pour qu\'elle dérive de %s), et aucune, '
            . '%s compris, ne vaut %s ni %s.',
            implode(' ; ', $collisions),
            AuthConstant::SECRET_ENV_KEY,
            AuthConstant::SECRET_ENV_KEY,
            SecretFactory::APP_SECRET_ENV_KEY,
            CsrfConstant::SECRET_ENV_KEY,
        ));
    }

    /**
     * Les paires de variables de même valeur, la racine comprise. Les `$bridgeCount`
     * premières entrées sont les clés du pont, les suivantes les secrets de
     * l'application : deux secrets de l'application ne sont pas comparés entre eux.
     * `$rawAllowed` nomme l'usage autorisé à valoir la racine (le repli
     * d'interopérabilité), sinon null.
     *
     * @param list<array{string, string}> $named Chaque entrée : la variable, puis sa clé.
     *
     * @return list<string>
     */
    private static function collisions(
        #[\SensitiveParameter]
        array $named,
        int $bridgeCount,
        ?string $rawAllowed,
    ): array {
        $collisions = [];
        foreach (array_slice($named, 0, $bridgeCount) as $i => [$first, $firstKey]) {
            foreach (array_slice($named, $i + 1) as [$second, $secondKey]) {
                $pair = [$first, $second];
                $exempt =
                    $rawAllowed !== null
                    && in_array(AuthConstant::SECRET_ENV_KEY, $pair, true)
                    && in_array($rawAllowed, $pair, true);
                if (!$exempt && hash_equals($firstKey, $secondKey)) {
                    $collisions[] = sprintf('%s et %s ont la même valeur', $second, $first);
                }
            }
        }

        return $collisions;
    }
}
