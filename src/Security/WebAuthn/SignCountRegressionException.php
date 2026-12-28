<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use Throwable;
use Waffle\Commons\Auth\WebAuthn\Exception\WebAuthnException;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnAssertionExceptionInterface;

/**
 * S-WA-03 : le compteur de signatures d'une passkey n'avance pas.
 *
 * Le contrat {@see \Waffle\Commons\Contracts\Auth\WebAuthn\CredentialRepositoryInterface::updateSignCount()}
 * interdit d'écrire une valeur inférieure ou égale à celle stockée, sauf 0 sur un 0
 * stocké (authentificateur sans compteur). Un échec d'assertion comme un autre : le
 * pont d'authentification le rend en 401, sans jamais toucher au compteur stocké.
 */
final class SignCountRegressionException extends WebAuthnException implements InvalidWebAuthnAssertionExceptionInterface
{
    public function __construct(string $message, int $code = 401, ?Throwable $previous = null)
    {
        parent::__construct(message: $message, code: $code, previous: $previous);
    }
}
