<?php

declare(strict_types=1);

namespace App\Factory;

use App\Exception\UnusableAuthSecretException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Auth\Exception\MissingAuthSecretException;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Security\Csrf\Constant as CsrfConstant;

/**
 * Secrets de l'application, résolus une fois au démarrage du worker.
 *
 * APP_SECRET est le secret racine de l'application : la clé CSRF en dérive
 * (HKDF-SHA256) quand WAFFLE_CSRF_SECRET n'est pas renseigné. Chaque worker, et
 * chaque réplique qui reçoit le même APP_SECRET, signe donc avec la même clé. Le
 * secret du pont d'authentification reste explicite : il est partagé avec d'autres
 * services (la passerelle signe, les backends vérifient), il ne peut donc pas
 * dériver d'un secret propre à cette application. Il est en revanche la racine des
 * clés du pont, une par usage ({@see self::authKeys()}, S-A04-03) : jamais il ne
 * signe lui-même une assertion ou un JWT.
 *
 * Chaque valeur vient de sa clé de configuration (interpolée depuis
 * l'environnement) ou, à défaut, de l'environnement du processus ; une valeur vide
 * vaut absente. En production, un secret manquant ou faible refuse le démarrage
 * (fail-closed) : la règle est celle de {@see self::isStrong()}. Hors production,
 * un secret de 32 octets ou plus est accepté tel quel, et à défaut un secret
 * aléatoire propre au processus permet de démarrer. Est « production » tout
 * environnement autre que `dev` et `test` ({@see self::isProduction()}).
 *
 * Extraite d'AppKernelFactory, dont la complexité est au plafond CPLX-04.
 */
final class SecretFactory
{
    /**
     * Le marqueur public des secrets de `.env.example` (S-A04-07). Il atteint les 32
     * octets : un projet qui le garde démarre en développement avec une seule clé CSRF
     * pour tous ses workers. Le secret du pont, lui, le voit remplacé par un secret
     * aléatoire ({@see self::auth()}). La production le refuse par sa valeur, quelle
     * que soit sa clé.
     */
    public const string PLACEHOLDER = 'ChangeMeInProduction-placeholder-32B';

    /**
     * S-A04-07 : le seuil de longueur d'un secret de production, exprimé en bits
     * nominaux (HS256 et HMAC-SHA256 attendent une clé de 256 bits) : un caractère
     * hexadécimal compte pour 4, tout autre caractère (base64, base64url) pour 6, soit
     * au moins 64 caractères hexadécimaux ou 43 caractères base64. Ce n'est pas une
     * mesure d'entropie : la longueur est jugée par l'alphabet, jamais le hasard.
     */
    public const int MIN_SECRET_BITS = 256;

    /** S-A04-07 : nombre minimal de caractères distincts d'un secret de production. */
    public const int MIN_DISTINCT_CHARACTERS = 10;

    /**
     * S-A04-07 : longueur des séquences qu'un secret de production ne répète jamais.
     * Dans un secret tiré au hasard, une répétition de 8 caractères n'arrive pas.
     */
    private const int REPEAT_WINDOW = 8;

    /** Le marqueur des valeurs d'exemple, refusé où qu'il apparaisse, quelle que soit la casse. */
    private const string EXAMPLE_MARKER = 'changeme';

    /** Variable d'environnement du secret racine. */
    public const string APP_SECRET_ENV_KEY = 'APP_SECRET';

    /**
     * Contexte HKDF de la clé CSRF : une clé dérivée par usage, jamais APP_SECRET
     * lui-même. Changer la version renouvelle la clé et invalide les jetons en cours.
     */
    public const string CSRF_KEY_INFO = 'waffle-commons/csrf/v1';

    /**
     * S-A04-03 : contextes HKDF des clés du pont, dérivées de WAFFLE_AUTH_SECRET. Un
     * contexte par usage : changer une version renouvelle la clé de cet usage seul.
     */
    public const string AUTH_ASSERTION_KEY_INFO = 'waffle-commons/auth/assertion/v1';

    public const string AUTH_JWT_KEY_INFO = 'waffle-commons/auth/jwt-hs256/v1';

    public const string AUTH_OAUTH_TRANSACTION_KEY_INFO = 'waffle-commons/auth/oauth-transaction/v1';

    /**
     * S-A04-03 : les secrets explicites propres à un usage, qui l'emportent sur la
     * dérivation de cet usage seul : clé de configuration => variable d'environnement.
     */
    private const array AUTH_PURPOSE_OVERRIDES = [
        self::AUTH_ASSERTION_KEY_INFO => ['waffle.auth.assertion_secret', 'WAFFLE_AUTH_ASSERTION_SECRET'],
        self::AUTH_JWT_KEY_INFO => ['waffle.auth.jwt.secret', 'WAFFLE_AUTH_JWT_SECRET'],
        self::AUTH_OAUTH_TRANSACTION_KEY_INFO => ['waffle.auth.oauth.transaction_secret', 'WAFFLE_AUTH_OAUTH_SECRET'],
    ];

    /**
     * Les seuls environnements de développement : tout autre nom (`prod`, `staging`,
     * une faute de frappe, une autre casse) reçoit les garde-fous de la production.
     */
    private const array DEVELOPMENT_ENVIRONMENTS = [Constant::ENV_DEV, Constant::ENV_TEST];

    private const string APP_SECRET_CONFIG_KEY = 'waffle.secret';

    private const string CSRF_SECRET_CONFIG_KEY = 'waffle.security.csrf.secret';

    private const string AUTH_SECRET_CONFIG_KEY = 'waffle.auth.secret';

    /**
     * Vrai pour tout environnement autre que `dev` et `test`, comparés tels quels :
     * un nom inconnu échoue du côté sûr (fail-closed).
     */
    public static function isProduction(string $env): bool
    {
        return !in_array($env, self::DEVELOPMENT_ENVIRONMENTS, true);
    }

    /**
     * Clé de signature des jetons CSRF : WAFFLE_CSRF_SECRET quand il est renseigné,
     * sinon 32 octets dérivés d'APP_SECRET.
     */
    public static function csrf(ConfigInterface $config, string $env): string
    {
        $isProd = self::isProduction($env);
        $explicit = self::read($config, self::CSRF_SECRET_CONFIG_KEY, CsrfConstant::SECRET_ENV_KEY);
        if (self::accepts($explicit, CsrfConstant::SECRET_ENV_KEY, $isProd)) {
            return $explicit;
        }

        // Hors production, un secret explicite trop court cède la place à la dérivation.
        $root = self::read($config, self::APP_SECRET_CONFIG_KEY, self::APP_SECRET_ENV_KEY);
        if (self::accepts($root, self::APP_SECRET_ENV_KEY, $isProd)) {
            return hash_hkdf('sha256', $root, CsrfConstant::MIN_SECRET_BYTES, self::CSRF_KEY_INFO);
        }

        if ($isProd) {
            throw new RuntimeException(sprintf(
                'Secret CSRF manquant en production : renseignez %s (openssl rand -hex 32), dont la clé '
                . 'CSRF dérive, ou %s.',
                self::APP_SECRET_ENV_KEY,
                CsrfConstant::SECRET_ENV_KEY,
            ));
        }

        // Hors production : une clé éphémère, propre au processus. Un jeton émis par
        // un worker échoue alors sur un autre ; renseigner APP_SECRET l'évite.
        return random_bytes(CsrfConstant::MIN_SECRET_BYTES);
    }

    /**
     * Secret partagé du pont d'authentification (RFC-021 §4.2), toujours explicite.
     *
     * Il signe aussi les JWT HS256, dont StaticKeyResolver (auth) refuse une clé trop
     * pauvre ou le marqueur d'exemple. Hors production, une valeur trop courte ou que ce
     * résolveur refuserait (le marqueur de `.env.example` compris) vaut absente : un
     * secret aléatoire propre au processus la remplace, et `$logger` le signale. En
     * production, une valeur de bonne forme ({@see self::isStrong()}) que ce résolveur
     * refuserait arrête le démarrage, en français et sans la valeur (S-A04-07).
     *
     * @return non-empty-string
     *
     * @throws UnusableAuthSecretException En production, un secret que StaticKeyResolver refuserait.
     */
    public static function auth(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): string
    {
        $isProd = self::isProduction($env);
        $candidate = self::read($config, self::AUTH_SECRET_CONFIG_KEY, AuthConstant::SECRET_ENV_KEY);
        $accepted = self::accepts($candidate, AuthConstant::SECRET_ENV_KEY, $isProd);
        if ($accepted && self::signsJwt($candidate)) {
            return $candidate;
        }

        // En production, un secret de bonne forme que StaticKeyResolver refuserait arrête
        // le démarrage ici, sur un message français qui nomme la variable (S-A04-07).
        if ($accepted && $isProd) {
            throw UnusableAuthSecretException::forVariable(AuthConstant::SECRET_ENV_KEY, self::AUTH_SECRET_CONFIG_KEY);
        }

        if ($isProd) {
            throw new RuntimeException(sprintf(
                'Secret du pont d\'authentification manquant en production. Renseignez "%s" ou la '
                . 'variable d\'environnement %s (openssl rand -hex 32).',
                self::AUTH_SECRET_CONFIG_KEY,
                AuthConstant::SECRET_ENV_KEY,
            ));
        }

        if ($candidate !== null) {
            $logger?->warning(sprintf(
                '%s est ignoré hors production : trop court, ou refusé comme clé JWT HS256 (valeur '
                . 'd\'exemple, trop peu d\'octets distincts, séquence répétée). Un secret aléatoire '
                . 'propre au processus le remplace ; générez-en un : openssl rand -hex 32.',
                AuthConstant::SECRET_ENV_KEY,
            ));
        }

        // Hors production : les assertions émises ne sont vérifiables que par ce processus.
        return random_bytes(AuthConstant::MIN_SECRET_BYTES);
    }

    /**
     * S-A04-03 : les clés du pont, une par usage. Chacune vaut le secret explicite de son
     * usage quand il est renseigné et valable, sinon 32 octets de HKDF-SHA256 sur le
     * secret du pont ({@see self::auth()}, résolu une seule fois) sous le contexte de cet
     * usage. Chaque service du pont qui reçoit le même WAFFLE_AUTH_SECRET dérive donc les
     * mêmes clés.
     *
     * Un secret explicite suit la règle du secret du pont : en production, faible ou
     * refusé par StaticKeyResolver, il arrête le démarrage ; hors production, il cède
     * la place à la dérivation, et `$logger` le signale.
     *
     * @throws UnusableAuthSecretException En production, un secret que StaticKeyResolver refuserait.
     */
    public static function authKeys(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): AuthKeys
    {
        $root = self::auth($config, $env, $logger);
        $isProd = self::isProduction($env);
        $key = static fn(string $info): string => (
            self::purposeSecret($config, $info, $isProd, $logger) ?? hash_hkdf(
                'sha256',
                $root,
                AuthConstant::MIN_SECRET_BYTES,
                $info,
            )
        );

        return new AuthKeys(
            assertion: $key(self::AUTH_ASSERTION_KEY_INFO),
            jwt: $key(self::AUTH_JWT_KEY_INFO),
            oauthTransaction: $key(self::AUTH_OAUTH_TRANSACTION_KEY_INFO),
        );
    }

    /**
     * Le secret explicite de l'usage `$info`, ou null pour dériver.
     *
     * @throws UnusableAuthSecretException En production, un secret que StaticKeyResolver refuserait.
     */
    private static function purposeSecret(
        ConfigInterface $config,
        string $info,
        bool $isProd,
        ?LoggerInterface $logger,
    ): ?string {
        [$configKey, $envKey] = self::AUTH_PURPOSE_OVERRIDES[$info] ?? ['', ''];
        $candidate = self::read($config, $configKey, $envKey);
        $accepted = self::accepts($candidate, $envKey, $isProd);
        if ($accepted && self::signsJwt($candidate)) {
            return $candidate;
        }

        if ($accepted && $isProd) {
            throw UnusableAuthSecretException::forVariable($envKey, $configKey);
        }

        if ($candidate !== null) {
            $logger?->warning(sprintf(
                '%s est ignoré hors production : trop court, ou refusé comme clé (valeur d\'exemple, '
                . 'trop peu d\'octets distincts, séquence répétée). La clé de cet usage dérive de %s.',
                $envKey,
                AuthConstant::SECRET_ENV_KEY,
            ));
        }

        return null;
    }

    /**
     * Vrai quand StaticKeyResolver (auth) accepte le secret comme clé HS256 : c'est sa
     * règle qui juge, jamais une copie qui pourrait diverger.
     */
    private static function signsJwt(#[\SensitiveParameter] string $secret): bool
    {
        try {
            new StaticKeyResolver(['HS256' => $secret]);
        } catch (MissingAuthSecretException) {
            return false;
        }

        return true;
    }

    /**
     * S-A04-07 : une heuristique de forme, pas une mesure d'entropie. Vrai quand le
     * secret compte au moins 64 caractères hexadécimaux ou 43 caractères base64
     * ({@see self::MIN_SECRET_BITS} bits nominaux selon l'alphabet), au moins
     * {@see self::MIN_DISTINCT_CHARACTERS} caractères distincts, ne répète aucune
     * séquence de 8 caractères et ne contient pas « ChangeMe ». `openssl rand -hex 32`
     * et `openssl rand -base64 32` y satisfont ; 32 fois le même caractère, une valeur
     * d'exemple répétée ou 32 caractères hexadécimaux non. Une phrase de passe choisie
     * assez longue peut aussi passer : c'est pourquoi Setup tire le secret au hasard.
     */
    public static function isStrong(#[\SensitiveParameter] string $secret): bool
    {
        $bitsPerCharacter = preg_match('/^[0-9a-fA-F]+$/', $secret) === 1 ? 4 : 6;

        return (
            (strlen($secret) * $bitsPerCharacter) >= self::MIN_SECRET_BITS
            && count(array_unique(str_split($secret))) >= self::MIN_DISTINCT_CHARACTERS
            && !str_contains(strtolower($secret), self::EXAMPLE_MARKER)
            && !self::repeatsASequence($secret)
        );
    }

    /**
     * Le secret lu est-il utilisable ? En production, une valeur renseignée doit être
     * forte, sinon le démarrage est refusé ; hors production, 32 octets suffisent.
     *
     * @param non-empty-string|null $value
     *
     * @phpstan-assert-if-true non-empty-string $value
     *
     * @throws RuntimeException Un secret faible en production.
     */
    private static function accepts(#[\SensitiveParameter] ?string $value, string $envKey, bool $isProd): bool
    {
        if ($value === null) {
            return false;
        }

        if (!$isProd) {
            return strlen($value) >= CsrfConstant::MIN_SECRET_BYTES;
        }

        if (!self::isStrong($value)) {
            throw new RuntimeException(sprintf(
                '%s est trop faible pour la production : il faut au moins 64 caractères hexadécimaux '
                . 'ou 43 caractères base64, dont %d distincts, sans séquence répétée ni valeur '
                . 'd\'exemple (« ChangeMe »). Générez-le au hasard : openssl rand -hex 32.',
                $envKey,
                self::MIN_DISTINCT_CHARACTERS,
            ));
        }

        return true;
    }

    /** Vrai quand une séquence de {@see self::REPEAT_WINDOW} caractères revient plus loin. */
    private static function repeatsASequence(#[\SensitiveParameter] string $secret): bool
    {
        $last = strlen($secret) - self::REPEAT_WINDOW;
        for ($offset = 0; $offset < $last; $offset++) {
            if (strpos($secret, substr($secret, $offset, self::REPEAT_WINDOW), $offset + 1) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * La clé de configuration l'emporte, sinon l'environnement du processus ; vide vaut absent.
     *
     * @return non-empty-string|null
     */
    private static function read(ConfigInterface $config, string $key, string $envKey): ?string
    {
        $fromConfig = $config->getString($key);

        if ($fromConfig !== null && $fromConfig !== '') {
            return $fromConfig;
        }

        $fromEnv = getenv($envKey);

        return $fromEnv !== false && $fromEnv !== '' ? $fromEnv : null;
    }
}
