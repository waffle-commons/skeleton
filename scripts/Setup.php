<?php

declare(strict_types=1);

namespace Scripts;

/**
 * Script de mise en place du skeleton Waffle.
 *
 * Gère les tâches post-create-project et post-install. PHP pur, sans dépendance :
 * Composer passe son événement en argument, mais le script n'en lit rien et écrit
 * directement sur la sortie standard (les erreurs sur la sortie d'erreur). Typer
 * l'IO de Composer exigerait composer/composer dans chaque projet créé.
 */
final class Setup
{
    /**
     * Secrets remplacés à la création du `.env` : la valeur de `.env.example` est
     * publique. En production, APP_SECRET et WAFFLE_AUTH_SECRET doivent passer
     * App\Factory\SecretFactory::isStrong(), la règle unique de KeyMaterial (utils) : au
     * moins 32 octets de matière de clé (l'hexadécimal et le base64 sont décodés
     * d'abord), dont 10 octets distincts, sans séquence de 8 octets répétée ni
     * « changeme », sinon elle refuse de démarrer. Cette règle juge la forme, pas le
     * hasard : une phrase de passe choisie peut la passer. Le secret tiré ici
     * (32 octets aléatoires, 64 caractères hexadécimaux) y satisfait et porte, lui,
     * 256 bits aléatoires. En développement,
     * sous 32 octets, chaque worker tire un secret différent, si bien qu'un jeton émis
     * par l'un échoue sur l'autre. La
     * clé CSRF dérive d'APP_SECRET : WAFFLE_CSRF_SECRET reste vide. DB_PASSWORD et
     * REDIS_PASSWORD protègent les services de développement de docker-compose.yml :
     * même publiés sur la seule boucle locale, ils n'ont pas de mot de passe connu.
     */
    private const array SECRET_KEYS = ['APP_SECRET', 'WAFFLE_AUTH_SECRET', 'DB_PASSWORD', 'REDIS_PASSWORD'];

    /**
     * Lignes qui embarquent un secret généré : le marqueur public qu'elles portent
     * prend la valeur tirée pour la clé nommée (le DSN Redis porte son mot de passe).
     */
    private const array EMBEDDED_SECRETS = ['REDIS_DSN' => 'REDIS_PASSWORD'];

    /**
     * Droits des dossiers var/ : lecture et écriture pour leur propriétaire (vous,
     * ou root dans le conteneur de développement), lecture pour son groupe, rien
     * pour les autres. L'umask peut encore les restreindre.
     */
    private const int VAR_DIRECTORY_MODE = 0o750;

    /**
     * Le marqueur public des secrets de `.env.example`, de 32 octets ou plus
     * (App\Factory\SecretFactory::PLACEHOLDER, que la production refuse : il porte « ChangeMe »).
     */
    private const array SECRET_PLACEHOLDERS = ['ChangeMeInProduction-placeholder-32B'];

    /**
     * Bloc du .gitignore propre au dépôt du squelette (il ne versionne pas son
     * composer.lock) : un projet créé versionne le sien, le bloc est donc retiré.
     */
    private const string SKELETON_ONLY_BLOCK = '/^###> waffle-commons\/skeleton ###$.*?^###< waffle-commons\/skeleton ###$\R?/ms';

    /**
     * Déclenché après "composer create-project".
     */
    public static function postCreateProject(): void
    {
        self::createProject(dirname(__DIR__));
    }

    /**
     * Déclenché après "composer install" et "composer update".
     */
    public static function postInstall(): void
    {
        self::install(dirname(__DIR__));
    }

    /**
     * Prépare le projet de `$rootDir` après sa création : `.env` et ses secrets,
     * dossiers var/, composer.lock versionné.
     */
    public static function createProject(string $rootDir): void
    {
        self::info('🦁 Configuration du skeleton Waffle Commons...');

        self::createEnvFile($rootDir);
        self::generateSecrets($rootDir);
        self::createVarDirectories($rootDir);
        self::trackComposerLock($rootDir);

        self::info('✅ L\'écosystème Waffle est prêt !');
    }

    /**
     * Prépare le projet de `$rootDir` après une installation : dossiers var/, et
     * `.env` avec ses secrets s'il manque.
     */
    public static function install(string $rootDir): void
    {
        self::createVarDirectories($rootDir);

        // S'assurer que .env existe (sans écraser un fichier existant) : un clone neuf
        // reçoit ses propres secrets, comme un projet créé.
        if (!file_exists($rootDir . '/.env')) {
            self::createEnvFile($rootDir);
            self::generateSecrets($rootDir);
        }
    }

    private static function createEnvFile(string $rootDir): void
    {
        $envFile = $rootDir . '/.env';
        $envExample = $rootDir . '/.env.example';

        if (file_exists($envFile)) {
            return;
        }

        if (!file_exists($envExample)) {
            self::error('Fichier .env.example introuvable !');
            return;
        }

        if (!copy($envExample, $envFile)) {
            self::error('Impossible de créer .env depuis .env.example.');
            return;
        }

        self::info(' -> .env créé depuis le modèle.');
    }

    /**
     * Remplace chaque secret resté à sa valeur publique par 32 octets aléatoires
     * (64 caractères hexadécimaux, qui passent la règle unique des secrets). Seule la
     * ligne entière `CLÉ=<marqueur>` est visée : un secret déjà personnalisé est conservé.
     */
    private static function generateSecrets(string $rootDir): void
    {
        $envFile = $rootDir . '/.env';
        $content = is_file($envFile) ? file_get_contents($envFile) : false;

        if ($content === false) {
            return;
        }

        $generated = [];
        $values = [];
        foreach (self::SECRET_KEYS as $key) {
            $value = bin2hex(random_bytes(32));
            foreach (self::SECRET_PLACEHOLDERS as $placeholder) {
                $pattern = '/^' . preg_quote($key . '=' . $placeholder, '/') . '$/m';
                $updated = preg_replace($pattern, $key . '=' . $value, $content, 1);

                if ($updated !== null && $updated !== $content) {
                    $content = $updated;
                    $generated[] = $key;
                    $values[$key] = $value;
                    break;
                }
            }
        }

        foreach (self::EMBEDDED_SECRETS as $line => $key) {
            if (!array_key_exists($key, $values)) {
                continue;
            }

            // Le secret est hexadécimal : il entre tel quel dans l'URL du DSN.
            foreach (self::SECRET_PLACEHOLDERS as $placeholder) {
                $pattern = '/^(' . preg_quote($line . '=', '/') . '.*)' . preg_quote($placeholder, '/') . '/m';
                $updated = preg_replace($pattern, '${1}' . $values[$key], $content, 1);
                if ($updated !== null && $updated !== $content) {
                    $content = $updated;
                    break;
                }
            }
        }

        if ($generated === []) {
            return;
        }

        if (file_put_contents($envFile, $content) === false) {
            self::error('Impossible d\'écrire les secrets dans .env.');
            return;
        }

        self::info(' -> Secrets générés : ' . implode(', ', $generated) . '.');
    }

    private static function createVarDirectories(string $rootDir): void
    {
        $dirs = [
            'var/cache/prod',
            'var/log',
        ];

        foreach ($dirs as $dir) {
            $path = $rootDir . '/' . $dir;

            if (is_dir($path)) {
                continue;
            }

            if (!mkdir($path, self::VAR_DIRECTORY_MODE, true) && !is_dir($path)) {
                self::error('Impossible de créer ' . $dir . '.');
            }
        }

        self::info(' -> Dossiers var/ garantis présents.');
    }

    /**
     * Le dépôt du squelette ignore son composer.lock ; un projet créé doit versionner
     * le sien pour des installations reproductibles. Retire le bloc balisé du .gitignore.
     */
    private static function trackComposerLock(string $rootDir): void
    {
        $gitignore = $rootDir . '/.gitignore';
        $content = is_file($gitignore) ? file_get_contents($gitignore) : false;

        if ($content === false) {
            return;
        }

        $updated = preg_replace(self::SKELETON_ONLY_BLOCK, '', $content);

        if ($updated === null || $updated === $content) {
            return;
        }

        if (file_put_contents($gitignore, $updated) === false) {
            self::error('Impossible de mettre à jour .gitignore.');
            return;
        }

        self::info(' -> composer.lock versionné (retiré du .gitignore).');
    }

    private static function info(string $message): void
    {
        fwrite(STDOUT, $message . PHP_EOL);
    }

    private static function error(string $message): void
    {
        fwrite(STDERR, 'Erreur : ' . $message . PHP_EOL);
    }
}
