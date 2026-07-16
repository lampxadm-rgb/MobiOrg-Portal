<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Generates VAPID keypairs for Web Push notifications.
 *
 * Uses PHP's native OpenSSL extension (EC P-256 / prime256v1) — no external
 * composer dependency required. The output format matches what the
 * Minishlink\WebPush library and browser PushManager.subscribe() expect:
 *   - public key: 65-byte uncompressed point (0x04 || X(32) || Y(32)), base64url
 *   - private key: 32-byte scalar D, base64url
 *
 * Usage:
 *   $keys = VapidKeyGenerator::generate();
 *   // $keys['publicKey']  → put in VAPID_PUBLIC_KEY
 *   // $keys['privateKey'] → put in VAPID_PRIVATE_KEY
 */
final class VapidKeyGenerator
{
    /**
     * Generate a fresh VAPID EC P-256 keypair.
     *
     * @return array{publicKey: string, privateKey: string} base64url-encoded keys
     * @throws \RuntimeException if OpenSSL key generation fails
     */
    public static function generate(): array
    {
        $key = openssl_pkey_new([
            'curve_name'        => 'prime256v1',
            'private_key_type'  => OPENSSL_KEYTYPE_EC,
        ]);

        if ($key === false) {
            throw new \RuntimeException(
                'VAPID key generation failed: openssl_pkey_new() returned false. '
                . 'Ensure PHP OpenSSL extension supports EC (prime256v1).'
            );
        }

        $details = openssl_pkey_get_details($key);
        if ($details === false || !isset($details['ec']['x'], $details['ec']['y'], $details['ec']['d'])) {
            throw new \RuntimeException(
                'VAPID key generation failed: openssl_pkey_get_details() did not return EC coordinates.'
            );
        }

        $ec = $details['ec'];

        // Build the 65-byte uncompressed public key point: 0x04 || X(32) || Y(32)
        // x/y are raw binary strings — pad to 32 bytes in case of leading zero bytes.
        $x = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $publicKeyBytes = chr(0x04) . $x . $y;

        // Private key scalar D — raw binary, pad to 32 bytes.
        $d = str_pad($ec['d'], 32, "\0", STR_PAD_LEFT);

        return [
            'publicKey'  => self::base64UrlEncode($publicKeyBytes),
            'privateKey' => self::base64UrlEncode($d),
        ];
    }

    /**
     * Base64url encode (RFC 4648 §5 — no padding).
     */
    private static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}