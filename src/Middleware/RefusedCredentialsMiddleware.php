<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Contracts\Auth\AuthenticatorInterface;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationExceptionInterface;

/**
 * Le limiteur pré-authentification : seuls les identifiants refusés coûtent un jeton.
 *
 * Une requête sans identifiant passe sans lui, et un identifiant accepté ne coûte rien :
 * plusieurs personnes derrière une même IP ne se bloquent pas entre elles. Chaque refus
 * compte pour l'IP cliente ; une fois le seau vide, une requête qui porte un identifiant
 * reçoit 429 avant d'être évaluée. Celles que les workers évaluent déjà à cet instant vont
 * à leur terme. Sans état.
 */
final readonly class RefusedCredentialsMiddleware implements MiddlewareInterface
{
    /**
     * @param list<AuthenticatorInterface> $authenticators Ceux du pont : ils disent si la requête porte un identifiant.
     * @param MiddlewareInterface $gate Refuse une adresse arrêtée, sans rien compter.
     * @param MiddlewareInterface $charge Compte un refus.
     */
    public function __construct(
        private array $authenticators,
        private MiddlewareInterface $gate,
        private MiddlewareInterface $charge,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $presented = static fn(AuthenticatorInterface $scheme): bool => $scheme->supports($request);
        if (!array_any($this->authenticators, $presented)) {
            return $handler->handle($request);
        }

        try {
            return $this->gate->process($request, $handler);
        } catch (AuthenticationExceptionInterface $refusal) {
            // Compté, le refus repart tel quel ; sur un seau déjà vide, la réponse est 429.
            return $this->charge->process($request, new class($refusal) implements RequestHandlerInterface {
                public function __construct(
                    private readonly AuthenticationExceptionInterface $refusal,
                ) {}

                #[\Override]
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    throw $this->refusal;
                }
            });
        }
    }
}
