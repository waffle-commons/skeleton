<?php

declare(strict_types=1);

namespace AppTests\Setup;

use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * La pile de production (docker-compose.prod.yml) : l'image porte le code de l'application, elle prend donc
 * le nom du projet, comme le conteneur, et chaque port de l'hôte se règle.
 */
final class ProdComposeTest extends AbstractTestCase
{
    #[Test]
    public function two_projects_on_one_host_share_neither_a_name_nor_an_image(): void
    {
        $compose = yaml_parse_file(dirname(__DIR__, 3) . '/docker-compose.prod.yml');
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);
        $php = $compose['services']['php'] ?? null;
        self::assertIsArray($php);

        self::assertArrayNotHasKey('container_name', $php);
        self::assertArrayNotHasKey('image', $php);
        self::assertSame(
            ['${HTTP_PORT:-80}:80', '${HTTPS_PORT:-443}:443', '${HTTP3_PORT:-443}:443/udp'],
            $php['ports'] ?? null,
        );
    }

    /** L'image de Composer que cite le README est celle du Dockerfile, empreinte comprise. */
    #[Test]
    public function the_readme_names_the_composer_image_of_the_dockerfile(): void
    {
        $root = dirname(__DIR__, 3);

        self::assertSame(
            [],
            array_diff(self::composerImages($root . '/README.md'), self::composerImages($root . '/docker/Dockerfile')),
        );
    }

    /** @return list<string> */
    private static function composerImages(string $file): array
    {
        $matches = [];
        preg_match_all('/\bcomposer:\d[\w.@:]*/', (string) file_get_contents($file), $matches);

        return array_values(array_unique($matches[0] ?? []));
    }
}
