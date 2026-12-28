<?php

declare(strict_types=1);

namespace App\Security\WebAuthn;

use JsonException;

/**
 * L'enveloppe d'options émises (défi + JSON) que les magasins de cérémonie gardent
 * dans le stockage partagé, et la forme de l'identifiant de cérémonie qu'ils acceptent.
 */
final class PendingOptions
{
    /** Durée de vie d'une cérémonie, en secondes : le délai d'une action humaine. */
    public const int DEFAULT_TTL = 300;

    /** Forme de l'identifiant émis par le contrôleur : 16 octets aléatoires en hexadécimal. */
    private const string CEREMONY_ID_PATTERN = '/^[0-9a-f]{32}$/';

    /** Vrai pour un identifiant de la forme émise ; tout autre est inconnu sans lecture. */
    public static function isCeremonyId(string $ceremonyId): bool
    {
        return preg_match(self::CEREMONY_ID_PATTERN, $ceremonyId) === 1;
    }

    /** @throws JsonException */
    public static function encode(string $challenge, string $json): string
    {
        return json_encode(['challenge' => $challenge, 'json' => $json], JSON_THROW_ON_ERROR);
    }

    /**
     * Le défi et le JSON d'une enveloppe, ou null pour une enveloppe absente ou abîmée
     * (jamais crue).
     *
     * @return array{string, string}|null
     */
    public static function decode(?string $envelope): ?array
    {
        if ($envelope === null) {
            return null;
        }

        try {
            $entry = json_decode($envelope, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (
            !is_array($entry)
            || !is_string($entry['challenge'] ?? null)
            || $entry['challenge'] === ''
            || !is_string($entry['json'] ?? null)
            || $entry['json'] === ''
        ) {
            return null;
        }

        return [$entry['challenge'], $entry['json']];
    }
}
