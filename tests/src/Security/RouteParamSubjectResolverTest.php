<?php

declare(strict_types=1);

namespace AppTests\Security;

use App\Security\RouteParamSubjectResolver;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

/**
 * Verrouille le contrat du résolveur de sujet minimal du template (SEC-05) :
 * les paramètres de la route appariée (attribut PSR-7 `_params`, posé par la
 * CoreRoutingMiddleware) deviennent le sujet transmis aux voters ; sans
 * paramètres exploitables, null — les voters votent alors sur la requête.
 */
final class RouteParamSubjectResolverTest extends AbstractTestCase
{
    private function request(string $path): ServerRequestInterface
    {
        $factory = new ServerRequestFactory();

        return $factory->createServerRequest('GET', $path);
    }

    #[Test]
    public function route_params_become_the_subject(): void
    {
        $request = $this->request('/hello/Ada')->withAttribute(Constant::ATTR_PARAMS, ['name' => 'Ada']);

        $resolver = new RouteParamSubjectResolver();

        self::assertSame(['name' => 'Ada'], $resolver->resolve($request));
    }

    #[Test]
    public function request_without_the_attribute_resolves_to_null(): void
    {
        $resolver = new RouteParamSubjectResolver();

        self::assertNull($resolver->resolve($this->request('/')));
    }

    #[Test]
    public function empty_params_resolve_to_null(): void
    {
        // Route appariée sans placeholder : `_params` vaut [] — le résolveur
        // retourne null (aucune ressource portée) ; comportement verrouillé.
        $request = $this->request('/')->withAttribute(Constant::ATTR_PARAMS, []);

        $resolver = new RouteParamSubjectResolver();

        self::assertNull($resolver->resolve($request));
    }

    #[Test]
    public function non_array_attribute_resolves_to_null(): void
    {
        // Attribut corrompu (non-tableau) : même repli fail-safe vers null.
        $request = $this->request('/')->withAttribute(Constant::ATTR_PARAMS, 'pas-un-tableau');

        $resolver = new RouteParamSubjectResolver();

        self::assertNull($resolver->resolve($request));
    }

    /** Le gabarit que l'on copie ne déclare pas `mixed` : son retour est exactement `?array`. */
    #[Test]
    public function the_template_declares_its_exact_return_type(): void
    {
        $type = new \ReflectionMethod(RouteParamSubjectResolver::class, 'resolve')->getReturnType();

        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('array', $type->getName());
        self::assertTrue($type->allowsNull());
    }

    #[Test]
    public function only_named_string_parameters_make_the_subject(): void
    {
        $request = $this->request('/')->withAttribute(Constant::ATTR_PARAMS, ['name' => 'Ada', 0 => 'x', 'n' => 3]);

        self::assertSame(['name' => 'Ada'], new RouteParamSubjectResolver()->resolve($request));
        self::assertNull(new RouteParamSubjectResolver()->resolve($this->request(
            '/',
        )->withAttribute(Constant::ATTR_PARAMS, [0 => 'x'])));
    }
}
