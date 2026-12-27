<?php

declare(strict_types=1);

namespace AppTests\Http;

use App\Controller\WebAuthnRegistrationController;
use App\Factory\AppKernelFactory;
use App\Factory\AuthKeys;
use App\Factory\WebAuthnFactory;
use App\Security\WebAuthn\CacheSharedStore;
use App\Security\WebAuthn\SharedCredentialRepository;
use App\Security\WebAuthn\SharedRegistrationStore;
use AppTests\AbstractTestCase;
use AppTests\Fixture\ArrayConfig;
use AppTests\Fixture\RecordingRegistrationStore;
use AppTests\Fixture\TestRedis;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Auth\WebAuthn\WebAuthnCeremony;
use Waffle\Commons\Cache\Adapter\ArrayCache;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Utils\Codec\Base64Url;

/**
 * Les cérémonies WebAuthn servies par le kernel réel, pile de middlewares comprise
 * (S-WA-02) : le pont d'authentification passe avant le routage, il ne doit donc
 * jamais prendre la fin d'enrôlement pour une connexion. Environnement `webauthn`
 * (tests/config/app_webauthn.yaml), sous les garde-fous de la production : les
 * secrets sont tirés pour le test et effacés ensuite. La production exige le magasin
 * Redis (S-WA-03) : le cache et le magasin WebAuthn écrivent sous des préfixes
 * `waffle:test:<hasard>:` propres au test, effacés ensuite ({@see TestRedis}). L'enrôlement
 * y est ouvert par choix (`registration: open`), sauf dans les tests qui le règlent.
 */
final class WebAuthnRoutesTest extends AbstractTestCase
{
    private const string ENV = 'webauthn';

    private const string CACHE_PREFIX_ENV = 'WAFFLE_TEST_CACHE_PREFIX';

    private const string WEBAUTHN_PREFIX_ENV = 'WAFFLE_TEST_WEBAUTHN_PREFIX';

    private const string REGISTRATION_ENV = 'WAFFLE_TEST_REGISTRATION';

    private const string FORGED = '{"id":"inconnu","type":"public-key"}';

    private string $cachePrefix = '';

    private string $webAuthnPrefix = '';

    #[\Override]
    protected function setUp(): void
    {
        TestRedis::dsn();
        $this->cachePrefix = TestRedis::prefix();
        $this->webAuthnPrefix = TestRedis::prefix();
        putenv(self::CACHE_PREFIX_ENV . '=' . $this->cachePrefix);
        putenv(self::WEBAUTHN_PREFIX_ENV . '=' . $this->webAuthnPrefix);
        putenv(self::REGISTRATION_ENV . '=open');
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('APP_SECRET');
        putenv('WAFFLE_AUTH_SECRET');
        putenv(self::CACHE_PREFIX_ENV);
        putenv(self::WEBAUTHN_PREFIX_ENV);
        putenv(self::REGISTRATION_ENV);
        if ($this->cachePrefix !== '') {
            TestRedis::purge($this->cachePrefix);
            TestRedis::purge($this->webAuthnPrefix);
        }
    }

    /**
     * Sans réglage, la production n'enregistre aucune passkey : les deux routes d'enrôlement
     * répondent comme un chemin inconnu (dans ce squelette, un POST inconnu rencontre la
     * route GET attrape-tout de HelloController : 405). La connexion par passkey reste.
     */
    #[Test]
    public function by_default_a_production_kernel_registers_no_passkey(): void
    {
        putenv(self::REGISTRATION_ENV);
        $kernel = AppKernelFactory::create(env: self::ENV);
        $kernel->boot()->configure();

        $unknown = self::post($kernel, '/route/inconnue', [], '');
        self::assertSame(405, $unknown->getStatusCode());
        foreach (['/webauthn/register-start', '/webauthn/register-finish'] as $path) {
            $response = self::post($kernel, $path, [], '');
            self::assertSame($unknown->getStatusCode(), $response->getStatusCode(), $path);
            self::assertSame($unknown->getHeaderLine('Allow'), $response->getHeaderLine('Allow'), $path);
        }

        self::assertSame(0, TestRedis::count($this->webAuthnPrefix));
        self::assertSame(200, self::post($kernel, '/webauthn/assert-start', [], '')->getStatusCode());

        $kernel->reset();
    }

    /**
     * Réservé aux comptes existants : un client anonyme reçoit 401 aux deux étapes, la passkey
     * porte le sujet authentifié, et seul celui qui a commencé l'enrôlement peut le finir.
     */
    #[Test]
    public function an_authenticated_registration_belongs_to_the_user_who_started_it(): void
    {
        putenv(self::REGISTRATION_ENV . '=authenticated');
        $kernel = AppKernelFactory::create(env: self::ENV);
        $kernel->boot()->configure();
        $alice = self::bearer($kernel, 'alice');
        $bob = self::bearer($kernel, 'bob');
        $pending = $this->webAuthnPrefix . 'registration_';

        self::assertSame(401, self::post($kernel, '/webauthn/register-start', [], '')->getStatusCode());
        self::assertSame(0, TestRedis::count($pending));
        $kernel->reset();

        $started = self::post($kernel, '/webauthn/register-start', $alice, '');
        self::assertSame(200, $started->getStatusCode());
        self::assertStringContainsString('"user_handle":"alice"', (string) $started->getBody());
        $ceremony = [WebAuthnRegistrationController::HEADER => self::ceremonyId($started)];
        $kernel->reset();

        // Bob et un client anonyme, même avec l'identifiant d'Alice, ne consomment rien.
        $path = '/webauthn/register-finish';
        self::assertSame(400, self::post($kernel, $path, $bob + $ceremony, self::FORGED)->getStatusCode());
        $kernel->reset();
        self::assertSame(401, self::post($kernel, $path, $ceremony, self::FORGED)->getStatusCode());
        $kernel->reset();
        self::assertSame(1, TestRedis::count($pending));

        // Alice retrouve ses options : l'attestation fabriquée est refusée, les options consommées.
        self::assertSame(400, self::post($kernel, $path, $alice + $ceremony, self::FORGED)->getStatusCode());
        self::assertSame(0, TestRedis::count($pending));

        $kernel->reset();
    }

    /**
     * Le câblage de WebAuthnFactory lui-même, sans magasin remplacé : register-start
     * garde ses options dans le magasin Redis partagé, la cérémonie les y relit et les
     * consomme ; le rejeu ne les retrouve plus.
     */
    #[Test]
    public function the_factory_wiring_shares_the_registration_store_with_the_ceremony(): void
    {
        $kernel = AppKernelFactory::create(env: self::ENV);
        $kernel->boot()->configure();
        $pending = $this->webAuthnPrefix . 'registration_';

        $started = self::post($kernel, '/webauthn/register-start', [], '');
        self::assertSame(200, $started->getStatusCode());
        $ceremonyId = self::ceremonyId($started);
        self::assertSame(1, TestRedis::count($pending . $ceremonyId));

        $headers = [WebAuthnRegistrationController::HEADER => $ceremonyId];
        $finished = self::post($kernel, '/webauthn/register-finish', $headers, self::FORGED);
        self::assertSame(400, $finished->getStatusCode());
        // La cérémonie a lu et consommé les options gardées par register-start.
        self::assertSame(0, TestRedis::count($pending . $ceremonyId));

        $replayed = self::post($kernel, '/webauthn/register-finish', $headers, self::FORGED);
        self::assertSame(400, $replayed->getStatusCode());
        self::assertSame(0, TestRedis::count($this->webAuthnPrefix . 'cred_'));

        $kernel->reset();
    }

    #[Test]
    public function register_finish_reaches_the_controller_after_register_start(): void
    {
        [$kernel, $spy] = self::kernelWithRecordedRegistrations();

        $started = self::post($kernel, '/webauthn/register-start', [], '');
        self::assertSame(200, $started->getStatusCode());
        $ceremonyId = self::ceremonyId($started);

        // Une attestation fabriquée : la cérémonie d'enrôlement la refuse (400), ce
        // qui prouve que la requête a atteint le contrôleur au lieu d'être prise par
        // le pont d'authentification pour une connexion (401). Le relevé prouve que
        // le refus vient de l'attestation : les options gardées par register-start
        // ont été retrouvées, donc consommées.
        $finished = self::post(
            $kernel,
            '/webauthn/register-finish',
            [WebAuthnRegistrationController::HEADER => $ceremonyId],
            self::FORGED,
        );

        self::assertSame(400, $finished->getStatusCode());
        self::assertSame([true], $spy->found);

        // Rejeu : la même cérémonie est désormais inconnue, les options ne reviennent pas.
        $replayed = self::post(
            $kernel,
            '/webauthn/register-finish',
            [WebAuthnRegistrationController::HEADER => $ceremonyId],
            self::FORGED,
        );

        self::assertSame(400, $replayed->getStatusCode());
        self::assertSame([true, false], $spy->found);

        $kernel->reset();
    }

    #[Test]
    public function register_finish_without_register_start_is_an_unknown_ceremony(): void
    {
        [$kernel, $spy] = self::kernelWithRecordedRegistrations();

        $finished = self::post(
            $kernel,
            '/webauthn/register-finish',
            [WebAuthnRegistrationController::HEADER => '0123456789abcdef0123456789abcdef'],
            self::FORGED,
        );

        self::assertSame(400, $finished->getStatusCode());
        self::assertSame([false], $spy->found);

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
            [AuthConstant::WEBAUTHN_CEREMONY_HEADER => '0123456789abcdef0123456789abcdef'],
            '{"id":"inconnu"}',
        );

        // Une cérémonie de connexion inconnue reste refusée par le pont, avant le routage.
        self::assertSame(401, $response->getStatusCode());

        $kernel->reset();
    }

    /**
     * Le kernel réel dont l'enrôlement garde ses options dans un magasin en mémoire,
     * propre au test (jamais le Redis partagé), et dont la cérémonie les relit à
     * travers un magasin espion. Les deux sont posés entre boot() et configure()
     * ([CARRY-04]) : register-start écrit dans le magasin que register-finish lit.
     *
     * @return array{KernelInterface, RecordingRegistrationStore}
     */
    private static function kernelWithRecordedRegistrations(): array
    {
        $kernel = AppKernelFactory::create(env: self::ENV);
        $kernel->boot();

        $store = new CacheSharedStore(new ArrayCache());
        $registrations = new SharedRegistrationStore($store);
        $spy = new RecordingRegistrationStore($registrations);
        $kernel->container->set(SharedRegistrationStore::class, $registrations);
        $kernel->container->set(
            WebAuthnCeremony::class,
            new WebAuthnCeremony(
                WebAuthnFactory::verifier(new ArrayConfig([])),
                new SharedCredentialRepository($store),
                $spy,
            ),
        );
        $kernel->configure();

        return [$kernel, $spy];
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

    /**
     * L'en-tête d'un utilisateur connecté : un JWT signé avec la clé que vérifie le kernel.
     *
     * @return array<string, string>
     */
    private static function bearer(KernelInterface $kernel, string $subject): array
    {
        $keys = $kernel->container->get(AuthKeys::class);
        self::assertInstanceOf(AuthKeys::class, $keys);
        $now = time();
        $signingInput =
            Base64Url::encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.'
            . Base64Url::encode(json_encode([
                'sub' => $subject,
                'iss' => 'https://waffle-dev.local',
                'aud' => 'waffle-skeleton',
                'iat' => $now,
                'exp' => $now + 60,
            ], JSON_THROW_ON_ERROR));
        $signature = Base64Url::encode(hash_hmac('sha256', $signingInput, $keys->jwt, binary: true));

        return ['Authorization' => 'Bearer ' . $signingInput . '.' . $signature];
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
