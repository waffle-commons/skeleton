<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\LoggerFactory;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Log\Channel\LogChannel;

/**
 * Une seule destination pour tous les journaux de l'application : la sortie d'erreur par
 * défaut, WAFFLE_LOG_STREAM sinon (un flux, un chemin absolu, ou un chemin relatif résolu
 * sous la racine du projet). phpunit.xml la pose sur var/log/test.log : chaque test
 * rétablit la valeur qu'il a trouvée.
 */
final class LoggerFactoryTest extends AbstractTestCase
{
    private string|false $configured = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->configured = getenv(LoggerFactory::STREAM_ENV_KEY);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv(
            $this->configured === false
                ? LoggerFactory::STREAM_ENV_KEY
                : LoggerFactory::STREAM_ENV_KEY . '=' . $this->configured,
        );

        parent::tearDown();
    }

    #[Test]
    public function without_a_destination_the_logs_go_to_standard_error(): void
    {
        putenv(LoggerFactory::STREAM_ENV_KEY);
        self::assertSame('php://stderr', LoggerFactory::stream());

        putenv(LoggerFactory::STREAM_ENV_KEY . '=');
        self::assertSame(LoggerFactory::DEFAULT_STREAM, LoggerFactory::stream());
    }

    #[Test]
    public function a_stream_or_an_absolute_path_is_kept_as_is(): void
    {
        putenv(LoggerFactory::STREAM_ENV_KEY . '=php://stdout');
        self::assertSame('php://stdout', LoggerFactory::stream());

        putenv(LoggerFactory::STREAM_ENV_KEY . '=/srv/logs/waffle.log');
        self::assertSame('/srv/logs/waffle.log', LoggerFactory::stream());
    }

    #[Test]
    public function a_relative_path_starts_from_the_project_root_not_the_working_directory(): void
    {
        putenv(LoggerFactory::STREAM_ENV_KEY . '=var/log/app.log');

        self::assertSame(dirname(__DIR__, 3) . '/var/log/app.log', LoggerFactory::stream());
    }

    #[Test]
    public function the_logger_writes_its_channel_to_the_destination(): void
    {
        putenv(LoggerFactory::STREAM_ENV_KEY . '=var/log/logger-factory-test.log');
        $path = LoggerFactory::stream();
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }

        if (is_file($path)) {
            unlink($path);
        }

        $logger = LoggerFactory::create(LogChannel::SECURITY);
        self::assertSame($path, $logger->streamPath);
        self::assertSame(LogChannel::SECURITY, $logger->channel);

        $logger->warning('journal de test');
        unset($logger);

        $written = (string) file_get_contents($path);
        unlink($path);
        self::assertStringContainsString('journal de test', $written);
        self::assertStringContainsString('"channel":"' . LogChannel::SECURITY . '"', $written);
    }

    #[Test]
    public function the_default_channel_is_the_applications(): void
    {
        self::assertSame(LogChannel::APP, LoggerFactory::create()->channel);
    }
}
