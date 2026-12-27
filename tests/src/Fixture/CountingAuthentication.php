<?php

declare(strict_types=1);

namespace AppTests\Fixture;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Waffle\Commons\Auth\AuthenticationBridge;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Contracts\Auth\AuthenticatorInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;

/**
 * L'application derrière le limiteur pré-authentification : le pont réel, puis une réponse
 * 200. Compte les requêtes qui l'atteignent ; `$before` s'exécute avant l'évaluation, pour
 * placer un autre essai pendant celle-ci.
 */
final class CountingAuthentication implements RequestHandlerInterface
{
    public private(set) int $calls = 0;

    /** @param ?Closure(): void $before */
    public function __construct(
        private readonly SecurityContext $context,
        private readonly AuthenticatorInterface $scheme,
        private readonly ?Closure $before = null,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->calls++;
        if ($this->before !== null) {
            ($this->before)();
        }

        return new AuthenticationMiddleware(new AuthenticationBridge($this->context, [
            $this->scheme,
        ]), new NullLogger())->process($request, new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new ResponseFactory()->createResponse(200);
            }
        });
    }
}
