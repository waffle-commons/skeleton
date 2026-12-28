<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Le sujet que rend {@see RouteParamSubjectResolver} : les paramètres nommés de la
 * route appariée, en chaînes, tels que les segments d'URL les donnent. Un voter le
 * reçoit comme cible de décision et lit un paramètre par son nom ; ces valeurs
 * viennent du client, jamais d'une entité chargée.
 *
 * Valeur immuable (`final readonly`) : rien ne la modifie après sa construction,
 * et elle ne survit pas à la requête.
 */
final readonly class RouteParams
{
    /**
     * @param non-empty-array<string, string> $values Les paramètres nommés, par nom.
     */
    public function __construct(
        public array $values,
    ) {}

    /** La valeur du paramètre `$name`, ou null quand la route ne le porte pas. */
    public function get(string $name): ?string
    {
        return $this->values[$name] ?? null;
    }
}
