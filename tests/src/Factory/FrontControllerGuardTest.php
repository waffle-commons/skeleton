<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Exception\TestEnvironmentServedException;
use App\Factory\FrontControllerGuard;
use AppTests\AbstractTestCase;
use AppTests\Fixture\FrontController;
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
        $run = FrontController::run([Constant::APP_ENV => Constant::ENV_TEST]);

        static::assertSame(255, $run->exitCode, $run->stdout . $run->stderr);
        static::assertStringContainsString(TestEnvironmentServedException::class, $run->stderr);
        static::assertSame('', $run->stdout);
    }
}
