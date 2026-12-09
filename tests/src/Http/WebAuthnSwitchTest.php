<?php

declare(strict_types=1);

namespace AppTests\Http;

use App\Exception\NonAtomicWebAuthnStoreException;
use App\Factory\AppKernelFactory;
use AppTests\AbstractTestCase;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Waffle\Commons\Contracts\Auth\Constant as AuthConstant;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;

/**
 * S-WA-03 : `waffle.auth.webauthn.enabled` coupe les passkeys. Une application de
 * production sans passkeys démarre alors sur un cache `file` ou `array` : ni routes de
 * cérémonie, ni magasins, ni authenticator, ni garde-fou du stockage atomique. Activées,
 * le garde-fou reste entier. Les deux environnements (tests/config/app_nopasskeys.yaml,
 * tests/config/app_filepasskeys.yaml) reçoivent les garde-fous de la production ; le
 * cache `file` écrit dans un dossier propre au test, effacé ensuite.
 */
final class WebAuthnSwitchTest extends AbstractTestCase
{
    private const string DIRECTORY_ENV = 'WAFFLE_TEST_CACHE_DIRECTORY';

    private string $directory = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = 'var/cache/test-webauthn-switch-' . bin2hex(random_bytes(8));
        putenv(self::DIRECTORY_ENV . '=' . $this->directory);
        putenv('APP_SECRET=' . bin2hex(random_bytes(32)));
        putenv('WAFFLE_AUTH_SECRET=' . bin2hex(random_bytes(32)));
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv(self::DIRECTORY_ENV);
        putenv('APP_SECRET');
        putenv('WAFFLE_AUTH_SECRET');
        self::removeDirectory(APP_ROOT . DIRECTORY_SEPARATOR . $this->directory);
    }

    /**
     * Les routes de cérémonie n'existent plus : chacune répond comme un chemin inconnu.
     * Dans ce squelette, un POST inconnu rencontre la route GET attrape-tout de
     * HelloController, d'où un 405 (`Allow: GET, HEAD, OPTIONS`) plutôt qu'un 404.
     */
    #[Test]
    public function without_passkeys_a_production_kernel_boots_on_a_file_cache(): void
    {
        $kernel = AppKernelFactory::create(env: 'nopasskeys');
        $kernel->boot()->configure();

        $unknown = self::post($kernel, '/route/inconnue', []);
        self::assertSame(405, $unknown->getStatusCode());

        foreach (['/webauthn/register-start', '/webauthn/register-finish', '/webauthn/assert-start'] as $path) {
            $response = self::post($kernel, $path, []);
            self::assertSame($unknown->getStatusCode(), $response->getStatusCode(), $path);
            self::assertSame($unknown->getHeaderLine('Allow'), $response->getHeaderLine('Allow'), $path);
        }

        // Sans authenticator WebAuthn, l'en-tête de connexion ne choisit plus aucun schéma :
        // la requête reste anonyme et finit au routage, jamais en 401.
        $login = self::post($kernel, '/webauthn/register-finish', [
            AuthConstant::WEBAUTHN_CEREMONY_HEADER => '0123456789abcdef0123456789abcdef',
        ]);
        self::assertSame($unknown->getStatusCode(), $login->getStatusCode());

        $kernel->reset();
    }

    #[Test]
    public function with_passkeys_a_production_kernel_still_refuses_a_file_cache(): void
    {
        $this->expectException(NonAtomicWebAuthnStoreException::class);
        $this->expectExceptionMessageMatches('/« file »/');

        AppKernelFactory::create(env: 'filepasskeys');
    }

    /**
     * @param array<string, string> $headers
     */
    private static function post(KernelInterface $kernel, string $path, array $headers): ResponseInterface
    {
        $request = new ServerRequestFactory()
            ->createServerRequest('POST', 'https://localhost' . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream('{}'));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $kernel->handle($request);
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($directory);
    }
}
