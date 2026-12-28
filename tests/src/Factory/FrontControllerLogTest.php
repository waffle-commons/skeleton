<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\LoggerFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\FrontController;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Contracts\Constant\Constant;

/**
 * Le contrôleur frontal donne au runtime le journal de l'application : une panne que le
 * gestionnaire d'erreurs ne voit pas y laisse sa seule trace.
 */
final class FrontControllerLogTest extends AbstractTestCase
{
    /** Une méthode qui n'est pas un jeton HTTP est refusée avant le kernel : ni Redis ni base ne sont joints. */
    #[Test]
    public function a_malformed_request_is_refused_and_leaves_a_notice(): void
    {
        $run = FrontController::run([
            Constant::APP_ENV => Constant::ENV_DEV,
            Constant::APP_DEBUG => 'false',
            LoggerFactory::STREAM_ENV_KEY => 'php://stderr',
            'REDIS_DSN' => 'redis://127.0.0.1:1',
            'REQUEST_METHOD' => 'BREW IT',
        ]);

        self::assertSame('Bad Request', $run->stdout, $run->stderr);
        self::assertStringContainsString('The request is malformed (400).', $run->stderr);
        self::assertStringNotContainsString('BREW IT', $run->stderr);
        self::assertSame(0, $run->exitCode);
    }
}
