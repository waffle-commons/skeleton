<?php

declare(strict_types=1);

namespace AppTests\Http;

use App\Controller\WebAuthnController;
use App\Factory\AppKernelFactory;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnAuthenticator;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;

/**
 * Les cérémonies WebAuthn servies par le kernel réel, pile de middlewares comprise
 * (S-WA-02) : le pont d'authentification passe avant le routage, il ne doit donc
 * jamais prendre la fin d'enrôlement pour une connexion. Environnement `webauthn`
 * (tests/config/app_webauthn.yaml), sous les garde-fous de la production : les
 * secrets sont tirés pour le test et effacés ensuite.
 */
final class WebAuthnRoutesTest extends AbstractTestCase
{
    private const string ENV = 'webauthn';

    #[\Override]
    protected function setUp(): void
    {
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_AUTH_SECRET');
    }

    #[Test]
    public function register_finish_reaches_the_controller_after_register_start(): void
    {
        $kernel = AppKernelFactory::create(env: self::ENV);
        $kernel->boot()->configure();

        $started = self::post($kernel, '/webauthn/register-start', [], '');
        self::assertSame(200, $started->getStatusCode());
        $ceremonyId = self::ceremonyId($started);

        // Une attestation fabriquée : la cérémonie d'enrôlement la refuse (400), ce
        // qui prouve que la requête a atteint le contrôleur au lieu d'être prise par
        // le pont d'authentification pour une connexion (401).
        $finished = self::post(
            $kernel,
            '/webauthn/register-finish',
            [WebAuthnController::REGISTRATION_HEADER => $ceremonyId],
            '{"id":"inconnu","type":"public-key"}',
        );

        self::assertNotSame(401, $finished->getStatusCode());
        self::assertSame(400, $finished->getStatusCode());

        $kernel->reset();
    }

    #[Test]
    public function the_login_header_still_selects_the_webauthn_authenticator(): void
    {
        $kernel = AppKernelFactory::create(env: self::ENV);
        $kernel->boot()->configure();

        $response = self::post(
            $kernel,
            '/webauthn/register-finish',
            [WebAuthnAuthenticator::CEREMONY_HEADER => '0123456789abcdef0123456789abcdef'],
            '{"id":"inconnu"}',
        );

        // Une cérémonie de connexion inconnue reste refusée par le pont, avant le routage.
        self::assertSame(401, $response->getStatusCode());

        $kernel->reset();
    }

    /**
     * @param array<string, string> $headers
     */
    private static function post(KernelInterface $kernel, string $path, array $headers, string $body): ResponseInterface
    {
        $request = new ServerRequestFactory()
            ->createServerRequest('POST', 'https://localhost' . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream($body));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $kernel->handle($request);
    }

    private static function ceremonyId(ResponseInterface $response): string
    {
        $payload = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $ceremonyId = $payload['ceremony_id'] ?? null;
        self::assertIsString($ceremonyId);

        return $ceremonyId;
    }
}
