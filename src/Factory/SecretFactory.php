<?php

declare(strict_types=1);

namespace App\Factory;

use App\Exception\SharedAuthKeyException;
use App\Exception\WeakSecretException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Security\Csrf\Constant as CsrfConstant;
use Waffle\Commons\Utils\Security\KeyMaterial;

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
 * vaut absente. Une seule règle juge un secret, celle de la bibliothèque
 * ({@see self::isStrong()}, KeyMaterial d'utils, qu'auth et security appliquent
 * aussi). En production, un secret manquant ou qu'elle refuse arrête le démarrage
 * (fail-closed), en français, sans la valeur. Hors production, un secret qu'elle
 * refuse vaut absent : la dérivation, ou à défaut un secret aléatoire propre au
 * processus, le remplace, et le journal le signale. Seul APP_SECRET y garde une
 * règle plus souple (32 octets), car il n'est jamais une clé : la clé CSRF qui en
 * dérive passe toujours la règle. Est « production » tout environnement autre que
 * `dev` et `test` ({@see self::isProduction()}).
 *
 * Extraite d'AppKernelFactory, dont la complexité est au plafond CPLX-04.
 */
final class SecretFactory
{
    /**
     * Le marqueur public des secrets de `.env.example` (S-A04-07). Il atteint les 32
     * octets : un projet qui le garde démarre en développement avec une seule clé CSRF
     * pour tous ses workers, dérivée d'APP_SECRET. Comme secret explicite (CSRF, pont),
     * la règle le refuse : un secret aléatoire le remplace hors production, et la
     * production le refuse quelle que soit sa clé.
     */
    public const string PLACEHOLDER = 'ChangeMeInProduction-placeholder-32B';

    /** Variable d'environnement du secret racine. */
    public const string APP_SECRET_ENV_KEY = 'APP_SECRET';

    /**
     * Contexte HKDF de la clé CSRF : une clé dérivée par usage, jamais APP_SECRET
     * lui-même. Changer la version renouvelle la clé et invalide les jetons en cours.
     */
    public const string CSRF_KEY_INFO = 'waffle-commons/csrf/v1';

    /**
     * S-A04-03 : contextes HKDF des clés du pont, dérivées de WAFFLE_AUTH_SECRET. Un
     * contexte par usage : la clé d'un usage ne sert jamais à un autre. Ce sont les
     * contextes que publie le contrat d'authentification, ceux du pont : deux
     * applications qui reçoivent la même racine dérivent les mêmes clés.
     */
    public const string AUTH_ASSERTION_KEY_INFO = AuthConstant::ASSERTION_KEY_INFO;

    public const string AUTH_JWT_KEY_INFO = AuthConstant::JWT_KEY_INFO;

    public const string AUTH_OAUTH_TRANSACTION_KEY_INFO = AuthConstant::OAUTH_TRANSACTION_KEY_INFO;

    /**
     * S-A04-03 : les secrets explicites propres à un usage, qui l'emportent sur la
     * dérivation de cet usage seul : clé de configuration => variable d'environnement.
     */
    private const array AUTH_PURPOSE_OVERRIDES = [
        self::AUTH_ASSERTION_KEY_INFO => ['waffle.auth.assertion_secret', self::AUTH_ASSERTION_ENV_KEY],
        self::AUTH_JWT_KEY_INFO => ['waffle.auth.jwt.secret', self::AUTH_JWT_ENV_KEY],
        self::AUTH_OAUTH_TRANSACTION_KEY_INFO => ['waffle.auth.oauth.transaction_secret', self::AUTH_OAUTH_ENV_KEY],
    ];

    /** S-A04-03 : les variables d'environnement des secrets propres à un usage. */
    public const string AUTH_ASSERTION_ENV_KEY = 'WAFFLE_AUTH_ASSERTION_SECRET';

    public const string AUTH_JWT_ENV_KEY = 'WAFFLE_AUTH_JWT_SECRET';

    public const string AUTH_OAUTH_ENV_KEY = 'WAFFLE_AUTH_OAUTH_SECRET';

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
     * Clé de signature des jetons CSRF : WAFFLE_CSRF_SECRET quand il est renseigné et que
     * la règle l'accepte, sinon 32 octets dérivés d'APP_SECRET. Hors production, un
     * WAFFLE_CSRF_SECRET refusé cède la place à la dérivation, et `$logger` le signale :
     * il n'atteint jamais CsrfTokenManager, qui refuserait de démarrer.
     *
     * @throws WeakSecretException En production, un secret que la règle refuse.
     */
    public static function csrf(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): string
    {
        $isProd = self::isProduction($env);
        $explicit = self::read($config, self::CSRF_SECRET_CONFIG_KEY, CsrfConstant::SECRET_ENV_KEY);
        $accepted = self::accepted($explicit, CsrfConstant::SECRET_ENV_KEY, $isProd);
        if ($accepted !== null) {
            return $accepted;
        }

        if ($explicit !== null) {
            self::ignored(
                $logger,
                CsrfConstant::SECRET_ENV_KEY,
                'la clé CSRF dérive d\'APP_SECRET, ou à défaut est tirée au hasard',
            );
        }

        $root = self::read($config, self::APP_SECRET_CONFIG_KEY, self::APP_SECRET_ENV_KEY);
        $root = self::accepted($root, self::APP_SECRET_ENV_KEY, $isProd, lenient: true);
        if ($root !== null) {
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
     * Secret partagé du pont d'authentification (RFC-021 §4.2), toujours explicite : la
     * racine des clés du pont ({@see self::authKeys()}).
     *
     * Hors production, une valeur que la règle refuse (le marqueur de `.env.example`
     * compris) vaut absente : un secret aléatoire propre au processus la remplace, et
     * `$logger` le signale. En production, elle arrête le démarrage, en français et
     * sans la valeur (S-A04-07).
     *
     * @return non-empty-string
     *
     * @throws WeakSecretException En production, un secret que la règle refuse.
     */
    public static function auth(ConfigInterface $config, string $env, ?LoggerInterface $logger = null): string
    {
        $isProd = self::isProduction($env);
        $candidate = self::read($config, self::AUTH_SECRET_CONFIG_KEY, AuthConstant::SECRET_ENV_KEY);
        $accepted = self::accepted($candidate, AuthConstant::SECRET_ENV_KEY, $isProd);
        if ($accepted !== null) {
            return $accepted;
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
            self::ignored($logger, AuthConstant::SECRET_ENV_KEY, 'un secret aléatoire propre au processus le remplace');
        }

        // Hors production : les assertions émises ne sont vérifiables que par ce processus.
        return random_bytes(AuthConstant::MIN_SECRET_BYTES);
    }

    /**
     * S-A04-03 : les clés du pont, une par usage. Chacune vaut le secret explicite de son
     * usage quand il est renseigné et valable, sinon 32 octets de HKDF-SHA256 sur le
     * secret du pont ({@see self::auth()}, résolu une seule fois) sous le contexte de cet
     * usage. Un pair du pont ne vérifie ces clés que s'il les dérive de la même façon
     * (mêmes contextes, HKDF-SHA256, 32 octets) : un pair qui signe avec le secret brut
     * n'est pas compatible, sauf par le repli de {@see AuthKeySeparation}.
     *
     * Un secret explicite suit la règle du secret du pont : en production, refusé, il
     * arrête le démarrage ; hors production, il cède la place à la dérivation, et
     * `$logger` le signale.
     *
     * Deux clés égales, une clé égale à WAFFLE_AUTH_SECRET, ou une clé du pont (la racine
     * comprise) égale à APP_SECRET ou à WAFFLE_CSRF_SECRET, arrêtent le démarrage en
     * production et sont signalées ailleurs ({@see AuthKeySeparation}), hors le repli
     * d'interopérabilité de la clé d'assertion (racine et assertion seulement).
     *
     * @throws WeakSecretException En production, un secret que la règle refuse.
     * @throws SharedAuthKeyException En production, deux clés égales.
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
        $keys = new AuthKeys(
            assertion: $key(self::AUTH_ASSERTION_KEY_INFO),
            jwt: $key(self::AUTH_JWT_KEY_INFO),
            oauthTransaction: $key(self::AUTH_OAUTH_TRANSACTION_KEY_INFO),
        );

        // S-A04-03 : deux usages ne partagent jamais une clé, ni avec la racine ; aucune
        // clé du pont, la racine comprise, ne vaut un secret de l'application renseigné
        // (valeur brute, telle que lue).
        $applicationSecrets = [];
        foreach ([
            self::APP_SECRET_ENV_KEY => self::read($config, self::APP_SECRET_CONFIG_KEY, self::APP_SECRET_ENV_KEY),
            CsrfConstant::SECRET_ENV_KEY => self::read(
                $config,
                self::CSRF_SECRET_CONFIG_KEY,
                CsrfConstant::SECRET_ENV_KEY,
            ),
        ] as $envKey => $value) {
            if ($value === null) {
                continue;
            }

            $applicationSecrets[$envKey] = $value;
        }

        AuthKeySeparation::check(
            $config,
            [
                AuthConstant::SECRET_ENV_KEY => $root,
                self::AUTH_ASSERTION_ENV_KEY => $keys->assertion,
                self::AUTH_JWT_ENV_KEY => $keys->jwt,
                self::AUTH_OAUTH_ENV_KEY => $keys->oauthTransaction,
            ],
            $applicationSecrets,
            $isProd,
            $logger,
        );

        return $keys;
    }

    /**
     * S-A04-07 : la règle unique, celle de la bibliothèque (KeyMaterial d'utils, qu'auth
     * et security appliquent aussi). Vrai quand le secret porte au moins 32 octets de
     * matière de clé (l'hexadécimal et le base64 sont décodés d'abord), dont 10 octets
     * distincts, sans séquence de 8 octets répétée ni « changeme », dans le texte comme
     * dans les octets décodés. `openssl rand -hex 32` et `openssl rand -base64 32` y
     * satisfont ; 32 caractères hexadécimaux (16 octets) non. C'est une règle de forme,
     * pas une mesure d'entropie : une phrase de passe choisie assez longue peut passer,
     * c'est pourquoi Setup tire le secret au hasard.
     */
    public static function isStrong(#[\SensitiveParameter] string $secret): bool
    {
        return KeyMaterial::isStrong($secret);
    }

    /**
     * Le secret explicite de l'usage `$info`, ou null pour dériver.
     *
     * @throws WeakSecretException En production, un secret que la règle refuse.
     */
    private static function purposeSecret(
        ConfigInterface $config,
        string $info,
        bool $isProd,
        ?LoggerInterface $logger,
    ): ?string {
        [$configKey, $envKey] = self::AUTH_PURPOSE_OVERRIDES[$info] ?? ['', ''];
        $candidate = self::read($config, $configKey, $envKey);
        $accepted = self::accepted($candidate, $envKey, $isProd);
        if ($accepted !== null) {
            return $accepted;
        }

        if ($candidate !== null) {
            self::ignored($logger, $envKey, sprintf('la clé de cet usage dérive de %s', AuthConstant::SECRET_ENV_KEY));
        }

        return null;
    }

    /**
     * Le secret lu s'il est utilisable, sinon null. Il doit passer la règle ({@see self::isStrong()}) ;
     * en production, une valeur renseignée qu'elle refuse arrête le démarrage. Hors
     * production, `$lenient` (APP_SECRET seul, qui n'est jamais une clé) se contente de
     * 32 octets.
     *
     * @param non-empty-string|null $value
     *
     * @return non-empty-string|null
     *
     * @throws WeakSecretException En production, un secret que la règle refuse.
     */
    private static function accepted(
        #[\SensitiveParameter]
        ?string $value,
        string $envKey,
        bool $isProd,
        bool $lenient = false,
    ): ?string {
        if ($value === null) {
            return null;
        }

        if (!$isProd && $lenient) {
            return strlen($value) >= CsrfConstant::MIN_SECRET_BYTES ? $value : null;
        }

        if (self::isStrong($value)) {
            return $value;
        }

        if ($isProd) {
            throw WeakSecretException::forVariable($envKey);
        }

        return null;
    }

    /** Hors production : un secret refusé est ignoré, et le journal le dit sans la valeur. */
    private static function ignored(?LoggerInterface $logger, string $envKey, string $replacement): void
    {
        $logger?->warning(sprintf(
            '%s est ignoré hors production : la règle des secrets le refuse (moins de 32 octets de '
            . 'matière de clé une fois l\'hexadécimal ou le base64 décodé, moins de 10 octets distincts, '
            . 'séquence de 8 octets répétée ou « changeme ») ; %s. Générez-en un : openssl rand -hex 32.',
            $envKey,
            $replacement,
        ));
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
