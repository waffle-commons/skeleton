<?php

declare(strict_types=1);

namespace AppTests\Controller;

use App\Controller\WebAuthnController;
use App\Controller\WebAuthnRegistrationController;
use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\RegistrationMode;
use App\Security\WebAuthn\RegistrationPolicy;
use App\Security\WebAuthn\SharedChallengeStore;
use App\Security\WebAuthn\SharedCredentialRepository;
use App\Security\WebAuthn\SharedRegistrationStore;
use App\Security\WebAuthn\SharedStoreInterface;
use AppTests\AbstractTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Auth\WebAuthn\AssertionOptions;
use Waffle\Commons\Auth\WebAuthn\RegisteredCredential;
use Waffle\Commons\Auth\WebAuthn\RegistrationOptions;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Auth\WebAuthn\AssertionOptionsInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\Exception\InvalidWebAuthnRegistrationExceptionInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\RegisteredCredentialInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\RegistrationOptionsInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\WebAuthnUserInterface;
use Waffle\Commons\Contracts\Auth\WebAuthn\WebAuthnVerifierInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;

/**
 * Vitrine WebAuthn / passkeys (AXE6 / AUTH-01).
 *
 * L'invariant à protéger : chaque cérémonie garde ses options côté serveur contre un
 * identifiant opaque à USAGE UNIQUE (S-WA-02), sans quoi le client choisirait les
 * options vérifiées, ou rejouerait un défi.
 */
final class WebAuthnControllerTest extends AbstractTestCase
{
    private SharedStoreInterface $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new CacheSharedStore(new ArrayCache());
    }

    private function controller(): WebAuthnController
    {
        $controller = new WebAuthnController();
        $controller->setResponseFactory(new ResponseFactory());

        return $controller;
    }

    private function registration(): WebAuthnRegistrationController
    {
        $controller = new WebAuthnRegistrationController();
        $controller->setResponseFactory(new ResponseFactory());

        return $controller;
    }

    /** L'enrôlement ouvert à tous de la démonstration. */
    private static function policy(): RegistrationPolicy
    {
        return new RegistrationPolicy(RegistrationMode::Open);
    }

    private static function request(string $path): ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('POST', 'https://localhost/webauthn/' . $path);
    }

    /**
     * Vérificateur concret : rend des options déterministes, la vérification
     * réelle exigeant une réponse d'authentificateur (hors périmètre de la démo).
     */
    private function ceremony(): WebAuthnCeremony
    {
        $verifier = new class implements WebAuthnVerifierInterface {
            /**
             * @param list<RegisteredCredentialInterface> $existing
             */
            #[\Override]
            public function createRegistrationOptions(
                WebAuthnUserInterface $user,
                array $existing = [],
            ): RegistrationOptionsInterface {
                return new RegistrationOptions('chal-register', '{"challenge":"chal-register"}');
            }

            /** Accepte la réponse « valide » contre les options émises, et rien d'autre. */
            #[\Override]
            public function verifyRegistration(
                RegistrationOptionsInterface $options,
                string $clientResponseJson,
            ): RegisteredCredentialInterface {
                if ($options->challenge() !== 'chal-register' || $clientResponseJson !== '{"valide":true}') {
                    throw new LogicException('Attestation refusée.');
                }

                return new RegisteredCredential('cred-1', 'cle', 'user-1', 0);
            }

            /**
             * @param list<RegisteredCredentialInterface> $allowed
             */
            #[\Override]
            public function createAssertionOptions(array $allowed = []): AssertionOptionsInterface
            {
                return new AssertionOptions('chal-assert', '{"challenge":"chal-assert"}');
            }

            #[\Override]
            public function verifyAssertion(
                AssertionOptionsInterface $options,
                string $clientResponseJson,
                RegisteredCredentialInterface $credential,
            ): int {
                throw new LogicException('La démo n\'émet que des options.');
            }
        };

        return new WebAuthnCeremony($verifier, new SharedCredentialRepository($this->store), $this->registrations());
    }

    private function registrations(): SharedRegistrationStore
    {
        return new SharedRegistrationStore($this->store);
    }

    #[Test]
    public function register_start_issues_attestation_options_with_an_opaque_handle(): void
    {
        $response = $this->registration()->start(
            self::request('register-start'),
            $this->ceremony(),
            $this->registrations(),
            self::policy(),
        );

        self::assertSame(200, $response->getStatusCode());

        /** @var array{ceremony_id: string, user_handle: string, challenge: string, note: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('chal-register', $payload['challenge']);
        // Handle opaque : 16 octets aléatoires en hexadécimal, jamais une PII.
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $payload['user_handle']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $payload['ceremony_id']);
        self::assertStringNotContainsString('persistez', $payload['note']);
    }

    /** S-WA-02 : la fin d'enrôlement vérifie contre les options gardées, une seule fois. */
    #[Test]
    public function register_finish_completes_the_ceremony_once_from_the_server_held_options(): void
    {
        $ceremony = $this->ceremony();
        /** @var array{ceremony_id: string} $started */
        $started = json_decode(
            (string) $this
                ->registration()
                ->start(self::request('register-start'), $ceremony, $this->registrations(), self::policy())
                ->getBody(),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        $finish = static fn(): ServerRequestInterface => self::request('register-finish')
            ->withHeader(WebAuthnRegistrationController::HEADER, $started['ceremony_id'])
            ->withBody(new StreamFactory()->createStream('{"valide":true}'));

        $response = $this->registration()->finish($finish(), $ceremony, self::policy());

        self::assertSame(201, $response->getStatusCode());
        self::assertNotNull(new SharedCredentialRepository($this->store)->findByCredentialId('cred-1'));

        // Rejouée, la cérémonie est inconnue : ses options ont été consommées.
        $this->expectException(InvalidWebAuthnRegistrationExceptionInterface::class);
        $this->registration()->finish($finish(), $ceremony, self::policy());
    }

    #[Test]
    public function assert_start_remembers_the_challenge_for_a_single_replay(): void
    {
        $challenges = new SharedChallengeStore($this->store);

        $response = $this->controller()->assertStart($this->ceremony(), $challenges);

        self::assertSame(200, $response->getStatusCode());

        /** @var array{ceremony_id: string, challenge: string, publicKey: array<string, mixed>, note: string} $payload */
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('chal-assert', $payload['challenge']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $payload['ceremony_id']);

        $remembered = $challenges->take($payload['ceremony_id']);
        self::assertNotNull($remembered);
        self::assertSame('chal-assert', $remembered->challenge());
        // Usage unique : le second retrait ne rejoue rien.
        self::assertNull($challenges->take($payload['ceremony_id']));
    }

    #[Test]
    public function two_assertion_ceremonies_never_share_an_identifier(): void
    {
        $challenges = new SharedChallengeStore($this->store);
        $ceremony = $this->ceremony();

        /** @var array{ceremony_id: string} $first */
        $first = json_decode(
            (string) $this->controller()->assertStart($ceremony, $challenges)->getBody(),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        /** @var array{ceremony_id: string} $second */
        $second = json_decode(
            (string) $this->controller()->assertStart($ceremony, $challenges)->getBody(),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertNotSame($first['ceremony_id'], $second['ceremony_id']);
    }
}
