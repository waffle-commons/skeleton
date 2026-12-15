<?php

declare(strict_types=1);

namespace AppTests\Factory;

use App\Factory\AuthKeySeparation;
use App\Factory\SecretFactory;
use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * S-A04-03 : partager WAFFLE_AUTH_SECRET ne suffit pas à un pair du pont, qui doit
 * dériver les mêmes clés. Le README et config/app.yaml donnent les contextes HKDF et
 * le repli d'interopérabilité, tels que le code les applique, et ne prétendent plus
 * que tout service qui reçoit le secret dérive les mêmes clés.
 */
final class BridgeInteropDocumentationTest extends AbstractTestCase
{
    /** @return list<string> */
    private static function labels(): array
    {
        return [
            SecretFactory::AUTH_ASSERTION_KEY_INFO,
            SecretFactory::AUTH_JWT_KEY_INFO,
            SecretFactory::AUTH_OAUTH_TRANSACTION_KEY_INFO,
            SecretFactory::CSRF_KEY_INFO,
        ];
    }

    #[Test]
    public function the_readme_gives_the_derivation_and_the_legacy_fallback(): void
    {
        $readme = self::read('README.md');

        self::assertStringContainsString('### Bridge interop', $readme);
        self::assertStringContainsString("hash_hkdf('sha256', \$secret, 32, \$label)", $readme);
        foreach (self::labels() as $label) {
            self::assertStringContainsString('`' . $label . '`', $readme);
        }
        self::assertStringContainsString('`' . AuthKeySeparation::LEGACY_RAW_ASSERTION_KEY . ': true`', $readme);
        self::assertStringContainsString(SecretFactory::AUTH_ASSERTION_ENV_KEY, $readme);
    }

    #[Test]
    public function the_configuration_no_longer_claims_every_peer_derives_the_same_keys(): void
    {
        $config = self::read('config/app.yaml');

        self::assertStringNotContainsString('reçoit dérive les mêmes clés', $config);
        foreach (array_slice(self::labels(), 0, 3) as $label) {
            self::assertStringContainsString($label, $config);
        }
        self::assertStringContainsString('legacy_raw_assertion_key: false', $config);
    }

    private static function read(string $file): string
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        self::assertIsString($content);

        return $content;
    }
}
