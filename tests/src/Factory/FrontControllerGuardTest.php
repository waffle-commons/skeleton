<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\TestEnvironmentServedException;
use App\Factory\FrontControllerGuard;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * GW-06 : le contrôleur frontal refuse APP_ENV=test. Cet environnement est réservé à
 * la suite PHPUnit, qui démarre le kernel en mémoire sans passer par public/index.php ;
 * servi, il compterait comme du développement (debug accepté, liste d'hôtes de
 * confiance vide acceptée).
 */
final class FrontControllerGuardTest extends AbstractTestCase
{
    #[Test]
    public function itRefusesToServeTheTestEnvironment(): void
    {
        $this->expectException(TestEnvironmentServedException::class);
        $this->expectExceptionMessage('APP_ENV=test');

        FrontControllerGuard::assertServable(Constant::ENV_TEST);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function servableEnvironments(): iterable
    {
        yield 'développement' => [Constant::ENV_DEV];
        yield 'production' => [Constant::ENV_PROD];
        yield 'un autre nom, traité comme la production' => ['staging'];
        yield 'une autre casse, traitée comme la production' => ['Test'];
    }

    #[Test]
    #[DataProvider('servableEnvironments')]
    public function itServesEveryOtherEnvironment(string $env): void
    {
        FrontControllerGuard::assertServable($env);

        $this->addToAssertionCount(1);
    }

    /**
     * Le vrai contrôleur frontal, lancé dans un processus à part avec APP_ENV=test :
     * il s'arrête sur la garde, avant de construire le kernel.
     */
    #[Test]
    public function theFrontControllerStopsOnTheTestEnvironment(): void
    {
        $index = dirname(__DIR__, 3) . '/public/index.php';
        $environment = getenv();
        $environment[Constant::APP_ENV] = Constant::ENV_TEST;

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', $index],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        static::assertIsResource($process);
        $out = $pipes[1] ?? null;
        $err = $pipes[2] ?? null;
        static::assertIsResource($out);
        static::assertIsResource($err);
        $stdout = (string) stream_get_contents($out);
        $stderr = (string) stream_get_contents($err);
        fclose($out);
        fclose($err);
        $exitCode = proc_close($process);

        static::assertSame(255, $exitCode, $stdout . $stderr);
        static::assertStringContainsString(TestEnvironmentServedException::class, $stderr);
        static::assertSame('', $stdout);
    }
}
