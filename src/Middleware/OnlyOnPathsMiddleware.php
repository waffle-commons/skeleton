<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * N'applique le middleware enveloppé qu'aux chemins listés (comparés exactement) ;
 * toute autre requête passe sans lui. Sans état.
 */
final readonly class OnlyOnPathsMiddleware implements MiddlewareInterface
{
    /** @param list<string> $paths */
    public function __construct(
        private array $paths,
        private MiddlewareInterface $inner,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!in_array($request->getUri()->getPath(), $this->paths, true)) {
            return $handler->handle($request);
        }

        return $this->inner->process($request, $handler);
    }
}
