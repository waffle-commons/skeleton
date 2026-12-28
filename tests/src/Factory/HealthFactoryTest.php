<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\HealthFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use PHPUnit\Framework\Attributes\Test;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Pipeline\Health\ReadinessProbe;

/**
 * La sonde de disponibilité (OPS-01, RFC-023) : bornée dans le temps (S-A10-07),
 * plus court que le `timeoutSeconds: 3` de la sonde Kubernetes documentée.
 */
final class HealthFactoryTest extends AbstractTestCase
{
    #[Test]
    public function the_readiness_probe_answers_within_its_deadline(): void
    {
        $probe = HealthFactory::readiness(
            new ArrayConfig([]),
            new PDOConnectionPool(factory: static fn(): \PDO => new \PDO('sqlite::memory:')),
            new ArrayCache(),
            new NullMetricsRegistry(),
        );

        self::assertSame(
            HealthFactory::READINESS_DEADLINE_SECONDS,
            new \ReflectionProperty(ReadinessProbe::class, 'deadlineSeconds')->getValue($probe),
        );
        self::assertLessThan(3.0, HealthFactory::READINESS_DEADLINE_SECONDS);
    }

    /** Une base commune à toutes les instances les retirerait toutes à la fois : la liste décide seule. */
    #[Test]
    public function a_database_that_is_down_counts_only_when_it_is_required(): void
    {
        self::assertTrue(self::isReadyWithoutDatabase(new ArrayConfig([])));
        self::assertTrue(self::isReadyWithoutDatabase(new ArrayConfig(['waffle.health.required' => []])));
        self::assertFalse(self::isReadyWithoutDatabase(new ArrayConfig(['waffle.health.required' => ['db.pool']])));
    }

    private static function isReadyWithoutDatabase(ArrayConfig $config): bool
    {
        $down = new PDOConnectionPool(factory: static fn(): \PDO => throw new \PDOException('refused'));

        return HealthFactory::readiness($config, $down, new ArrayCache(), new NullMetricsRegistry())->run()->isReady();
    }

    #[Test]
    public function a_redis_cache_is_probed_and_another_is_not(): void
    {
        $pool = new PDOConnectionPool(factory: static fn(): \PDO => new \PDO('sqlite::memory:'));
        $checks = new \ReflectionProperty(ReadinessProbe::class, 'checks');

        $withRedis = HealthFactory::readiness(
            new ArrayConfig(['waffle.cache.adapter' => 'redis']),
            $pool,
            new ArrayCache(),
            new NullMetricsRegistry(),
        );
        $withArray = HealthFactory::readiness(new ArrayConfig([]), $pool, new ArrayCache(), new NullMetricsRegistry());

        $redisChecks = $checks->getValue($withRedis);
        $arrayChecks = $checks->getValue($withArray);
        self::assertIsArray($redisChecks);
        self::assertIsArray($arrayChecks);
        self::assertCount(2, $redisChecks);
        self::assertCount(1, $arrayChecks);
    }
}
