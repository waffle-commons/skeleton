<?php

declare(strict_types=1);

namespace AppTests\Setup;

use AppTests\AbstractTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Le Caddyfile de l'image borne la lecture de chaque requête : un client lent ne
 * garde pas un thread worker indéfiniment (Caddy n'a pas de délai de lecture du
 * corps par défaut), et un corps trop gros est refusé avant PHP.
 */
final class CaddyfileTest extends AbstractTestCase
{
    #[Test]
    public function the_server_bounds_header_and_body_reads(): void
    {
        $caddyfile = self::caddyfile();

        self::assertMatchesRegularExpression(
            '/servers\s*\{\s*timeouts\s*\{[^}]*read_header\s+\{\$CADDY_READ_HEADER_TIMEOUT:10s\}'
            . '[^}]*read_body\s+\{\$CADDY_READ_BODY_TIMEOUT:30s\}/s',
            $caddyfile,
        );
    }

    #[Test]
    public function the_site_caps_the_request_body(): void
    {
        self::assertMatchesRegularExpression(
            '/request_body\s*\{\s*max_size\s+\{\$CADDY_MAX_BODY_SIZE:16MiB\}\s*\}/',
            self::caddyfile(),
        );
    }

    private static function caddyfile(): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/docker/frankenphp/Caddyfile');
        self::assertIsString($contents);

        return $contents;
    }
}
