<?php

declare(strict_types=1);

namespace AppTests\Setup;

use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * La pile de développement (docker-compose.yml) : aucun service n'est publié
 * ailleurs que sur la boucle locale de l'hôte, sauf choix écrit dans .env ; Redis et
 * PostgreSQL exigent chacun le mot de passe généré dans .env, sans valeur de repli
 * connue. Une deuxième pile tourne à côté
 * (un autre projet, la pile de développement du framework) : aucun nom de conteneur
 * fixe, et chaque port de l'hôte se règle dans .env, avec le même défaut que
 * .env.example. Le code modifié est rechargé : les workers surveillent les dossiers
 * que l'on édite, jamais ceux où l'application écrit.
 */
final class DevComposeTest extends AbstractTestCase
{
    #[Test]
    public function every_port_is_published_on_loopback_only(): void
    {
        $published = [];
        foreach (self::services() as $service) {
            array_push($published, ...array_values((array) ($service['ports'] ?? [])));
        }

        self::assertSame(
            [
                '${HTTP_BIND_ADDRESS:-127.0.0.1}:${HTTP_PORT:-80}:80',
                '${HTTP_BIND_ADDRESS:-127.0.0.1}:${HTTPS_PORT:-443}:443',
                '${HTTP_BIND_ADDRESS:-127.0.0.1}:${HTTP3_PORT:-443}:443/udp',
                '127.0.0.1:${REDIS_PUBLISHED_PORT:-6379}:6379',
                '127.0.0.1:${DB_PUBLISHED_PORT:-5432}:5432',
            ],
            $published,
        );
    }

    #[Test]
    public function a_second_stack_runs_beside_this_one(): void
    {
        foreach (self::services() as $name => $service) {
            self::assertArrayNotHasKey('container_name', $service, $name);
        }

        $example = (string) file_get_contents(dirname(__DIR__, 3) . '/.env.example');
        foreach ([
            'HTTP_BIND_ADDRESS=127.0.0.1',
            'HTTP_PORT=80',
            'HTTPS_PORT=443',
            'HTTP3_PORT=443',
            'REDIS_PUBLISHED_PORT=6379',
            'DB_PUBLISHED_PORT=5432',
        ] as $line) {
            self::assertStringContainsString("\n" . $line . "\n", $example);
        }
    }

    #[Test]
    public function redis_requires_the_generated_password(): void
    {
        $redis = self::services()['waffle-redis'] ?? [];

        self::assertSame(
            ['redis-server', '--requirepass', '${REDIS_PASSWORD:?' . self::MISSING . '}'],
            $redis['command'] ?? null,
        );
    }

    #[Test]
    public function postgres_has_no_default_password(): void
    {
        $postgres = self::services()['waffle-postgres'] ?? [];
        $environment = $postgres['environment'] ?? [];

        self::assertIsArray($environment);
        self::assertSame('${DB_PASSWORD:?' . self::MISSING . '}', $environment['POSTGRES_PASSWORD'] ?? null);
    }

    /**
     * Sans surveillance, un contrôleur ajouté ou modifié ne répond qu'après un redémarrage
     * du service : les workers gardent l'application en mémoire. Un motif qui couvrirait
     * var/ relancerait les workers à chaque écriture de l'application, sans fin.
     */
    #[Test]
    public function the_workers_watch_what_a_developer_edits(): void
    {
        $environment = self::services()['php']['environment'] ?? [];
        self::assertIsArray($environment);

        $directives = array_map(mb_trim(...), explode("\n", mb_trim($environment['FRANKENPHP_CONFIG'] ?? '')));

        self::assertSame(
            [
                'worker {',
                'file ./public/index.php',
                'num 4',
                'watch ./src/**/*.php',
                'watch ./config/**/*.{php,yaml}',
                'watch ./public/**/*.php',
                'watch ./.env',
                '}',
            ],
            $directives,
        );
    }

    private const string MISSING = 'absent de .env, lancez composer install';

    /**
     * @return array<string, array<string, array<array-key, string>|string>>
     */
    private static function services(): array
    {
        $compose = yaml_parse_file(dirname(__DIR__, 3) . '/docker-compose.yml');
        self::assertIsArray($compose);
        $services = $compose['services'] ?? null;
        self::assertIsArray($services);

        /** @var array<string, array<string, array<array-key, string>|string>> $services */
        return $services;
    }
}
