<?php

declare(strict_types=1);

namespace AppTests\Setup;

use App\Factory\SecretFactory;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Scripts\Setup;
use Waffle\Commons\Utils\Security\KeyMaterial;

/**
 * Le script de mise en place, joué sur un projet jetable sous var/cache/phpunit :
 * le `.env` créé ne garde aucun secret public, et les dossiers var/ ne sont pas
 * inscriptibles par tous.
 */
final class SetupTest extends AbstractTestCase
{
    private const string PLACEHOLDER = 'ChangeMeInProduction';

    private string $project = '';

    #[\Override]
    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->project = $root . '/var/cache/phpunit/setup-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->project, 0o700, true));
        self::assertTrue(copy($root . '/.env.example', $this->project . '/.env.example'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::removeTree($this->project);
    }

    #[Test]
    public function every_public_secret_of_the_template_is_replaced_in_the_created_env(): void
    {
        Setup::createProject($this->project);

        $env = self::envValues($this->project . '/.env');
        self::assertStringNotContainsString(self::PLACEHOLDER, (string) file_get_contents($this->project . '/.env'));
        foreach (['APP_SECRET', 'WAFFLE_AUTH_SECRET', 'DB_PASSWORD', 'REDIS_PASSWORD'] as $key) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $env[$key] ?? '', $key);
        }

        // S-A04-07 : les secrets tirés passent la règle unique (KeyMaterial), celle de la
        // production comme celle d'auth et de security.
        foreach (['APP_SECRET', 'WAFFLE_AUTH_SECRET'] as $key) {
            self::assertTrue(SecretFactory::isStrong($env[$key] ?? ''), $key);
            self::assertTrue(KeyMaterial::isStrong($env[$key] ?? ''), $key);
        }

        // Le DSN Redis porte le mot de passe tiré pour REDIS_PASSWORD, pas un autre.
        self::assertSame('redis://:' . ($env['REDIS_PASSWORD'] ?? '') . '@waffle-redis:6379', $env['REDIS_DSN'] ?? '');
    }

    #[Test]
    public function the_template_placeholder_clears_the_32_byte_floor(): void
    {
        $env = self::envValues($this->project . '/.env.example');

        foreach (['APP_SECRET', 'WAFFLE_AUTH_SECRET', 'DB_PASSWORD', 'REDIS_PASSWORD'] as $key) {
            self::assertGreaterThanOrEqual(32, strlen($env[$key] ?? ''), $key);
        }
    }

    #[Test]
    public function the_var_directories_are_not_world_writable(): void
    {
        Setup::install($this->project);

        foreach (['var/cache/prod', 'var/log'] as $directory) {
            $path = $this->project . '/' . $directory;
            self::assertDirectoryExists($path);
            self::assertSame(0, fileperms($path) & 0o007, $directory . ' ne doit rien accorder aux autres.');
        }

        // Le .env manquant est créé avec ses secrets, comme à la création du projet.
        self::assertStringNotContainsString(self::PLACEHOLDER, (string) file_get_contents($this->project . '/.env'));
    }

    /**
     * @return array<string, string>
     */
    private static function envValues(string $path): array
    {
        $values = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        foreach ($lines === false ? [] : $lines as $line) {
            $separator = strpos($line, '=');
            if ($separator === false || str_starts_with($line, '#')) {
                continue;
            }

            $values[substr($line, 0, $separator)] = substr($line, $separator + 1);
        }

        return $values;
    }

    private static function removeTree(string $path): void
    {
        if ($path === '' || !file_exists($path)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }

            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($path);
    }
}
