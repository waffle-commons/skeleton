<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\MetricsFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\NullMetricsRegistry;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Telemetry\Exception\InvalidMetricsTokenException;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Metric\MetricsRegistry;

/**
 * L'accès à /waffle-metrics et au rapport de /readyz (S-A01-08) : piloté par la
 * configuration, sans liste d'adresses par défaut. Sans jeton ni adresse
 * configurés, l'endpoint répond 404 à tous, boucle locale comprise.
 */
final class MetricsFactoryTest extends AbstractTestCase
{
    private const string KEY = 'waffle.telemetry.metrics.';

    #[Test]
    public function without_configuration_nobody_may_scrape_not_even_loopback(): void
    {
        $config = new ArrayConfig([]);

        self::assertNull(MetricsFactory::token($config));
        self::assertSame([], MetricsFactory::allowedIps($config));
        self::assertSame(404, $this->scrape(new ArrayConfig([]), '127.0.0.1')->getStatusCode());
    }

    #[Test]
    public function an_empty_token_counts_as_none(): void
    {
        self::assertNull(MetricsFactory::token(new ArrayConfig([self::KEY . 'token' => ''])));
    }

    #[Test]
    public function the_configured_token_and_addresses_open_the_endpoint(): void
    {
        $token = bin2hex(random_bytes(16));
        $config = new ArrayConfig([self::KEY . 'token' => $token, self::KEY . 'allowed_ips' => ['10.0.0.5', 42]]);

        self::assertSame(['10.0.0.5'], MetricsFactory::allowedIps($config));
        self::assertSame(200, $this->scrape($config, '10.0.0.5')->getStatusCode());
        self::assertSame(200, $this->scrape($config, '203.0.113.9', 'Bearer ' . $token)->getStatusCode());
        self::assertSame(404, $this->scrape($config, '203.0.113.9')->getStatusCode());
    }

    #[Test]
    public function a_token_under_32_bytes_refuses_the_boot(): void
    {
        $this->expectException(InvalidMetricsTokenException::class);

        $this->scrape(new ArrayConfig([self::KEY . 'token' => 'trop-court']), '127.0.0.1');
    }

    /** Le magasin APCu est lui-même un collecteur : son compteur de séries perdues est exporté. */
    #[Test]
    public function the_apcu_store_is_exported_as_a_collector(): void
    {
        $store = new ApcuMetricStore();
        $registry = new MetricsRegistry($store);

        $collectors = MetricsFactory::collectors($registry, $store);

        self::assertContains($store, $collectors);
        self::assertContains($registry, $collectors);
        foreach (MetricsFactory::collectors(new NullMetricsRegistry(), null) as $collector) {
            self::assertNotInstanceOf(ApcuMetricStore::class, $collector);
        }
    }

    private function scrape(
        ArrayConfig $config,
        string $remoteAddress,
        ?string $authorization = null,
    ): ResponseInterface {
        $middleware = MetricsFactory::middleware(
            $config,
            new NullMetricsRegistry(),
            null,
            new ResponseFactory(),
            new StreamFactory(),
        );
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/waffle-metrics', [
            'REMOTE_ADDR' => $remoteAddress,
        ]);
        if ($authorization !== null) {
            $request = $request->withHeader('Authorization', $authorization);
        }

        return $middleware->process($request, new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(418);
            }
        });
    }
}
