<?php

declare(strict_types=1);

namespace AppTests\Http;

use App\Factory\AppKernelFactory;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

use function count;
use function str_replace;

/**
 * `/waffle-metrics` servi par le kernel réel : sans accès accordé, la réponse est celle
 * de n'importe quel chemin inconnu, au chemin près. Ni le statut, ni le corps, ni un
 * en-tête ne révèlent que l'endpoint existe.
 */
final class MetricsEndpointTest extends AbstractTestCase
{
    /** @return iterable<string, array{array<string, string>, int}> */
    public static function callers(): iterable
    {
        // La route de repli du squelette (HelloController::catchAll) répond à tout chemin inconnu.
        yield 'sans identifiant' => [[], 200];
        yield 'un jeton refusé' => [['Authorization' => 'Bearer jeton-au-hasard'], 401];
    }

    /** @param array<string, string> $headers */
    #[Test]
    #[DataProvider('callers')]
    public function a_refused_scrape_looks_like_any_unknown_path(array $headers, int $status): void
    {
        $refused = self::get('waffle-metrics', $headers);
        $unknown = self::get('waffle-inconnu', $headers);

        self::assertSame($status, $unknown->getStatusCode());
        self::assertSame($status, $refused->getStatusCode());
        self::assertSame(self::headers($unknown), self::headers($refused));
        self::assertSame((string) $unknown->getBody(), str_replace(
            'waffle-metrics',
            'waffle-inconnu',
            (string) $refused->getBody(),
        ));
    }

    /**
     * Un kernel neuf par requête : la seconde ne trouve ni quota ni état laissés par la première.
     *
     * @param array<string, string> $headers
     */
    private static function get(string $path, array $headers): ResponseInterface
    {
        putenv(Constant::APP_ENV . '=' . Constant::ENV_DEV);
        $kernel = AppKernelFactory::create(env: Constant::ENV_DEV, debug: false);
        $kernel->boot()->configure();
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://localhost/' . $path, [
            'REMOTE_ADDR' => '203.0.113.9',
        ]);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $kernel->handle($request);
    }

    /**
     * Les en-têtes, les cookies comptés seulement : l'identifiant de session anonyme change à chaque requête.
     *
     * @return array<string, list<string>|int>
     */
    private static function headers(ResponseInterface $response): array
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[(string) $name] = $name === 'Set-Cookie' ? count($values) : array_values($values);
        }
        ksort($headers);

        return $headers;
    }
}
