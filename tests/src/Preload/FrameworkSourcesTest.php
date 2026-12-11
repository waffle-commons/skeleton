<?php

declare(strict_types=1);

namespace AppTests\Preload;

use App\Preload\FrameworkSources;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * D10 : le préchargement reconnaît le framework au dossier src/ de chacun de ses paquets
 * installés sous vendor/waffle-commons/, jamais à une sous-chaîne du chemin. Le chemin du
 * projet lui-même peut contenir « /waffle-commons/ », « /tests/ » ou « /bin/ » : le
 * conteneur de développement monte le monorepo sous /waffle-commons. Chaque test joue sur
 * un projet jetable sous var/cache/phpunit.
 */
final class FrameworkSourcesTest extends AbstractTestCase
{
    private string $base = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->base = dirname(__DIR__, 3) . '/var/cache/phpunit/preload-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->base, 0o700, true));
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::removeTree($this->base);
    }

    #[Test]
    public function itLeavesOutTheProjectsOwnClassesWhenItsPathNamesWaffleCommons(): void
    {
        $project = $this->base . '/waffle-commons/app';
        $framework = self::file($project . '/vendor/waffle-commons/cache/src/Pool.php');
        $own = self::file($project . '/src/Controller/HomeController.php');

        $sources = FrameworkSources::in($project . '/vendor');

        self::assertTrue($sources->contains($framework));
        self::assertFalse($sources->contains($own));
    }

    #[Test]
    public function itKeepsTheFrameworkWhenTheProjectPathNamesTestsOrBin(): void
    {
        $project = $this->base . '/tests/bin/app';
        $framework = self::file($project . '/vendor/waffle-commons/cache/src/Pool.php');
        $packageTest = self::file($project . '/vendor/waffle-commons/cache/tests/PoolTest.php');
        $packageScript = self::file($project . '/vendor/waffle-commons/console/bin/console.php');

        $sources = FrameworkSources::in($project . '/vendor');

        self::assertTrue($sources->contains($framework));
        self::assertFalse($sources->contains($packageTest));
        self::assertFalse($sources->contains($packageScript));
    }

    #[Test]
    public function itLeavesOutOtherPackagesAndMissingFiles(): void
    {
        $project = $this->base . '/app';
        self::file($project . '/vendor/waffle-commons/cache/src/Pool.php');
        $thirdParty = self::file($project . '/vendor/acme/widgets/src/Widget.php');

        $sources = FrameworkSources::in($project . '/vendor');

        self::assertFalse($sources->contains($thirdParty));
        self::assertFalse($sources->contains($project . '/vendor/waffle-commons/cache/src/Missing.php'));
    }

    #[Test]
    public function itFollowsComposerRelativePathsAndSymlinkedPackages(): void
    {
        // La carte de classes de Composer passe par vendor/composer/.. ; le workspace lie
        // ses paquets au monorepo par des liens symboliques.
        $project = $this->base . '/app';
        self::file($project . '/vendor/waffle-commons/cache/src/Pool.php');
        self::assertTrue(mkdir($project . '/vendor/composer', 0o700, true));
        $linked = self::file($this->base . '/monorepo/http/src/Message.php');
        self::assertTrue(symlink($this->base . '/monorepo/http', $project . '/vendor/waffle-commons/http'));

        $sources = FrameworkSources::in($project . '/vendor');

        self::assertTrue($sources->contains($project . '/vendor/composer/../waffle-commons/cache/src/Pool.php'));
        self::assertTrue($sources->contains($project . '/vendor/waffle-commons/http/src/Message.php'));
        self::assertTrue($sources->contains($linked));
    }

    #[Test]
    public function aVendorWithoutTheFrameworkContainsNothing(): void
    {
        $file = self::file($this->base . '/app/vendor/acme/widgets/src/Widget.php');

        self::assertFalse(FrameworkSources::in($this->base . '/app/vendor')->contains($file));
        self::assertFalse(FrameworkSources::in($this->base . '/absent')->contains($file));
    }

    private static function file(string $path): string
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0o700, true));
        }
        self::assertNotFalse(file_put_contents($path, "<?php\n"));

        return $path;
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

            // Un lien vers un dossier se supprime comme un fichier, sans toucher à sa cible.
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($path);
    }
}
