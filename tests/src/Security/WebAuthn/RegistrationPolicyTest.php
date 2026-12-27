<?php

declare(strict_types=1);

namespace AppTests\Security\WebAuthn;

use App\Security\WebAuthn\PendingOptions;
use App\Security\WebAuthn\RegistrationMode;
use App\Security\WebAuthn\RegistrationPolicy;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\Exception\AuthenticationException;
use Waffle\Commons\Auth\Identity\UserIdentity;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Http\Factory\ServerRequestFactory;

/**
 * Pour qui une passkey est enregistrée : un utilisateur neuf quand l'enrôlement est
 * ouvert, l'utilisateur authentifié sinon, et la cérémonie appartient à celui-ci.
 */
final class RegistrationPolicyTest extends AbstractTestCase
{
    private const string CEREMONY = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function an_open_registration_creates_a_new_user_each_time(): void
    {
        $policy = new RegistrationPolicy(RegistrationMode::Open);

        $first = $policy->user(self::anonymous());
        $second = $policy->user(self::anonymous());

        // Handle opaque : 16 octets aléatoires en hexadécimal, jamais une donnée personnelle.
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first->id());
        self::assertNotSame($first->id(), $second->id());
        self::assertSame(self::CEREMONY, $policy->storedCeremony(self::anonymous(), self::CEREMONY));
    }

    /** Même authentifié, un client d'un enrôlement ouvert n'attache jamais la passkey à un compte. */
    #[Test]
    public function an_open_registration_ignores_the_identity(): void
    {
        $policy = new RegistrationPolicy(RegistrationMode::Open);

        self::assertNotSame('alice', $policy->user(self::authenticated('alice'))->id());
    }

    #[Test]
    public function an_authenticated_registration_enrols_the_verified_user(): void
    {
        $policy = new RegistrationPolicy(RegistrationMode::Authenticated);

        $user = $policy->user(self::authenticated('alice', 'alice@example.org'));
        self::assertSame('alice', $user->id());
        self::assertSame('alice@example.org', $user->name());
        self::assertSame('alice@example.org', $user->displayName());

        // Sans e-mail vérifié, le sujet nomme le compte dans l'authentificateur.
        self::assertSame('bob', $policy->user(self::authenticated('bob'))->name());
    }

    #[Test]
    public function an_authenticated_ceremony_belongs_to_its_user(): void
    {
        $policy = new RegistrationPolicy(RegistrationMode::Authenticated);

        $alice = $policy->storedCeremony(self::authenticated('alice'), self::CEREMONY);

        self::assertTrue(PendingOptions::isCeremonyId($alice));
        self::assertNotSame(self::CEREMONY, $alice);
        self::assertSame($alice, $policy->storedCeremony(self::authenticated('alice'), self::CEREMONY));
        self::assertNotSame($alice, $policy->storedCeremony(self::authenticated('bob'), self::CEREMONY));
        self::assertNotSame($alice, $policy->storedCeremony(self::authenticated('alice'), 'autre'));
    }

    #[Test]
    public function an_anonymous_client_cannot_start_an_authenticated_registration(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionCode(401);

        new RegistrationPolicy(RegistrationMode::Authenticated)->user(self::anonymous());
    }

    #[Test]
    public function an_anonymous_client_cannot_finish_an_authenticated_registration(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionCode(401);

        new RegistrationPolicy(RegistrationMode::Authenticated)->storedCeremony(self::anonymous(), self::CEREMONY);
    }

    private static function anonymous(): ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('POST', 'https://localhost/webauthn/register-start');
    }

    private static function authenticated(string $subject, ?string $email = null): ServerRequestInterface
    {
        return self::anonymous()
            ->withAttribute(AuthConstant::REQUEST_ATTRIBUTE, new UserIdentity(subject: $subject, email: $email));
    }
}
