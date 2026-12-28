<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\AppKernelFactory;
use App\Factory\ConfigList;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use PHPUnit\Framework\Attributes\Test;

/**
 * Les listes d'hôtes et d'origines de la configuration (hôtes de confiance, CORS,
 * SSRF, WebAuthn, assertions) sont vérifiées élément par élément, jamais
 * affirmées par une annotation : une entrée qui n'est pas une chaîne est écartée.
 */
final class ConfigListTest extends AbstractTestCase
{
    #[Test]
    public function only_string_entries_are_kept(): void
    {
        $config = new ArrayConfig(['hosts' => ['a.example', 42, 'b.example', 7]]);

        self::assertSame(['a.example', 'b.example'], ConfigList::strings($config, 'hosts'));
    }

    #[Test]
    public function an_absent_key_gives_the_default(): void
    {
        self::assertSame([], ConfigList::strings(new ArrayConfig([]), 'hosts'));
        self::assertSame(['x'], ConfigList::strings(new ArrayConfig([]), 'hosts', ['x']));
        // Une liste vide configurée reste vide : le défaut ne s'applique qu'à l'absence.
        self::assertSame([], ConfigList::strings(new ArrayConfig(['hosts' => []]), 'hosts', ['x']));
    }

    #[Test]
    public function the_kernel_factory_narrows_no_allow_list_by_annotation(): void
    {
        $file = new \ReflectionClass(AppKernelFactory::class)->getFileName();
        self::assertIsString($file);
        $source = file_get_contents($file);
        self::assertIsString($source);
        self::assertStringNotContainsString('@var list<string>', $source);
    }
}
