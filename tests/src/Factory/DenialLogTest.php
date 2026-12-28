<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\RateLimitFactory;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Auth\AuthenticationBridge;
use Waffle\Commons\Auth\Authenticator\ApiKeyAuthenticator;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Auth\Constant;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationExceptionInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

/**
 * Le journal d'un refus nomme le client et l'adresse qui a ouvert la connexion, avec le
 * résolveur de l'application et ses `trusted_proxies`.
 */
final class DenialLogTest extends AbstractTestCase
{
    /** @return iterable<string, array{string, string}> L'adresse de la connexion, puis le client attendu. */
    public static function peers(): iterable
    {
        yield 'derrière un proxy de confiance, le client de la chaîne' => ['10.1.2.3', '198.51.100.7'];
        yield 'hors de la liste, un en-tête forgé est ignoré' => ['203.0.113.9', '203.0.113.9'];
    }

    #[Test]
    #[DataProvider('peers')]
    public function a_refusal_names_the_client_and_the_peer(string $peer, string $client): void
    {
        $logger = new RecordingLogger();
        $middleware = new AuthenticationMiddleware(
            new AuthenticationBridge(new SecurityContext(), [new ApiKeyAuthenticator([])]),
            $logger,
            RateLimitFactory::clientIp(new ArrayConfig([
                'waffle.security.rate_limit.trusted_proxies' => ['10.0.0.0/8'],
            ])),
        );
        $request = new ServerRequestFactory()
            ->createServerRequest('GET', 'https://localhost/', ['REMOTE_ADDR' => $peer])
            ->withHeader('X-Forwarded-For', '192.0.2.66, 198.51.100.7, 10.0.0.9')
            ->withHeader(Constant::API_KEY_HEADER, 'inconnue');

        try {
            $middleware->process($request, new class implements RequestHandlerInterface {
                #[\Override]
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new ResponseFactory()->createResponse(200);
                }
            });
            self::fail('Une clé inconnue doit être refusée.');
        } catch (AuthenticationExceptionInterface) {
            $context = $logger->contexts[0] ?? [];
            self::assertSame([$client, $peer], [$context['ip'] ?? null, $context['peer'] ?? null]);
        }
    }
}
