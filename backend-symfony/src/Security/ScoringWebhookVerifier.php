<?php

declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Verifies RS256 webhook JWTs sent by scoring-api ("Authorization: Bearer <jwt>").
 *
 * SCORING_WEBHOOK_PUBLIC_JWK holds the public part of scoring-api's SCORING_WEBHOOK_PRIVATE_JWK
 * (raw JSON or base64 JSON, single JWK or JWKS). An empty configuration disables verification:
 * isEnabled() === false and every webhook is rejected.
 */
class ScoringWebhookVerifier
{
    public const EXPECTED_ISSUER = 'scoring-api';
    public const EXPECTED_AUDIENCE = 'linkedin-parser-app';
    private const CLOCK_SKEW_SECONDS = 60;

    /** @var list<array{kid: string, key: OpenSSLAsymmetricKey}> */
    private array $keys = [];

    public function __construct(string $publicJwk)
    {
        $raw = trim($publicJwk);
        if ($raw === '') {
            return;
        }
        $json = str_starts_with($raw, '{') ? $raw : base64_decode($raw, true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) {
            throw new InvalidArgumentException('SCORING_WEBHOOK_PUBLIC_JWK is neither JSON nor base64 JSON.');
        }
        $items = isset($data['keys']) && is_array($data['keys']) ? array_values($data['keys']) : [$data];
        foreach ($items as $jwk) {
            if (!is_array($jwk) || ($jwk['kty'] ?? '') !== 'RSA' || !is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null)) {
                throw new InvalidArgumentException('SCORING_WEBHOOK_PUBLIC_JWK must contain RSA public keys (kty, n, e).');
            }
            $key = openssl_pkey_get_public(self::jwkToPublicPem($jwk['n'], $jwk['e']));
            if ($key === false) {
                throw new InvalidArgumentException('SCORING_WEBHOOK_PUBLIC_JWK: cannot load RSA public key.');
            }
            $this->keys[] = ['kid' => (string)($jwk['kid'] ?? ''), 'key' => $key];
        }
    }

    public function isEnabled(): bool
    {
        return $this->keys !== [];
    }

    /**
     * @return array<string, mixed> verified claims
     */
    public function verifyAuthorizationHeader(?string $header): array
    {
        if (!$this->isEnabled()) {
            throw new RuntimeException('SCORING_WEBHOOK_PUBLIC_JWK is not configured.');
        }
        $header = trim((string)$header);
        if (!str_starts_with($header, 'Bearer ')) {
            throw new RuntimeException('Missing Bearer token.');
        }
        $parts = explode('.', trim(substr($header, 7)));
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed JWT.');
        }
        [$h64, $p64, $s64] = $parts;
        $jwtHeader = json_decode(self::b64uDecode($h64), true);
        $claims = json_decode(self::b64uDecode($p64), true);
        if (!is_array($jwtHeader) || !is_array($claims) || ($jwtHeader['alg'] ?? '') !== 'RS256') {
            throw new RuntimeException('Unsupported or malformed JWT header.');
        }

        $kid = isset($jwtHeader['kid']) ? (string)$jwtHeader['kid'] : '';
        $signature = self::b64uDecode($s64);
        $verified = false;
        foreach ($this->keys as $k) {
            if ($kid !== '' && $k['kid'] !== '' && $k['kid'] !== $kid) {
                continue;
            }
            if (openssl_verify($h64 . '.' . $p64, $signature, $k['key'], OPENSSL_ALGO_SHA256) === 1) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            throw new RuntimeException('Invalid JWT signature.');
        }

        $now = time();
        if (!isset($claims['exp']) || !is_numeric($claims['exp']) || (int)$claims['exp'] < $now - self::CLOCK_SKEW_SECONDS) {
            throw new RuntimeException('JWT is expired or has no exp claim.');
        }
        if (($claims['iss'] ?? null) !== self::EXPECTED_ISSUER) {
            throw new RuntimeException('Unexpected JWT issuer.');
        }
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if (!in_array(self::EXPECTED_AUDIENCE, $audiences, true)) {
            throw new RuntimeException('Unexpected JWT audience.');
        }

        return $claims;
    }

    private static function jwkToPublicPem(string $n, string $e): string
    {
        $rsaKey = self::asn1Seq(self::asn1Int(self::b64uDecode($n)) . self::asn1Int(self::b64uDecode($e)));
        $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03" . self::asn1Len(strlen($rsaKey) + 1) . "\x00" . $rsaKey;
        $der = self::asn1Seq($algorithm . $bitString);

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function asn1Seq(string $body): string
    {
        return "\x30" . self::asn1Len(strlen($body)) . $body;
    }

    private static function asn1Len(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\x00");

        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function asn1Int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . self::asn1Len(strlen($bytes)) . $bytes;
    }

    private static function b64uDecode(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url segment.');
        }

        return $decoded;
    }
}
