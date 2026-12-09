<?php

declare(strict_types=1);

namespace App\Routing;

use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Routing\MatchedRoute;
use Waffle\Commons\Contracts\Routing\RouterInterface;
use Waffle\Commons\Routing\Trie\RouteTrie;

/**
 * La table de routes d'un routeur démarré, sans les routes de certains contrôleurs :
 * une fonctionnalité désactivée (les passkeys, S-WA-03) n'expose aucune route, et une
 * requête vers l'une d'elles finit en 404 comme vers un chemin inconnu.
 *
 * Construite une fois au démarrage du worker, puis figée : l'arbre de recherche
 * (AOT-02) est rebâti sur la liste filtrée, dans l'ordre de priorité du routeur.
 */
final readonly class ExcludingRouter implements RouterInterface
{
    /**
     * @param list<MatchedRoute> $routes
     */
    private function __construct(
        private array $routes,
        private RouteTrie $trie,
    ) {}

    /**
     * @param RouterInterface $booted Un routeur déjà démarré : sa liste est triée par priorité.
     * @param list<class-string> $excludedControllers
     */
    public static function of(RouterInterface $booted, array $excludedControllers): self
    {
        $routes = array_values(array_filter(
            $booted->getRoutes(),
            static fn(MatchedRoute $route): bool => !in_array($route->className, $excludedControllers, true),
        ));

        return new self($routes, RouteTrie::build($routes));
    }

    /**
     * Déjà démarré par {@see self::of()} : rien à refaire. La méthode du contrat est
     * dépréciée depuis la 0.1.0-beta8 et disparaît en 1.0.0-RC1, avec celle-ci.
     */
    #[\Override]
    public function boot(ContainerInterface $container): static
    {
        return $this;
    }

    #[\Override]
    public function matchRequest(ServerRequestInterface $request): ?MatchedRoute
    {
        return $this->trie->match($request->getMethod(), $request->getUri()->getPath());
    }

    #[\Override]
    public function getRoutes(): array
    {
        return $this->routes;
    }
}
