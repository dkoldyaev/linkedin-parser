<?php

declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Signs RS256 client JWTs for the standalone services: parser-api (PARSER_CLIENT_PRIVATE_JWK)
 * and scoring-api (SCORING_CLIENT_PRIVATE_JWK, a second instance configured in services.yaml).
 *
 * The private RSA JWK may be raw JSON or base64 JSON, single JWK or JWKS; its public part must be
 * listed in the service's client public JWK(S). An empty configuration disables signing (isEnabled() === false).
 */
class ParserApiTokenSigner
{
    private const TTL_SECONDS = 300;

    private ?OpenSSLAsymmetricKey $key = null;
    private string $kid = '';

    public function __construct(
        string $privateJwk,
        private readonly string $audience = 'parser-api',
        private readonly string $configName = 'PARSER_CLIENT_PRIVATE_JWK',
    ) {
        if (trim($privateJwk) === '') {
            return;
        }
        $jwk = self::parseJwk($privateJwk, $this->configName);
        $key = openssl_pkey_get_private(self::jwkToPrivatePem($jwk));
        if ($key === false) {
            throw new InvalidArgumentException($this->configName . ': cannot load RSA private key.');
        }
        $this->key = $key;
        $this->kid = (string) $jwk['kid'];
    }

    public function isEnabled(): bool
    {
        return $this->key !== null;
    }

    public function sign(): string
    {
        if ($this->key === null) {
            throw new RuntimeException($this->configName . ' is not configured.');
        }
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $this->kid];
        $claims = [
            'iss' => 'linkedin-parser-app',
            'sub' => 'linkedin-parser-backend',
            'aud' => $this->audience !== '' ? $this->audience : 'parser-api',
            'iat' => $now,
            'exp' => $now + self::TTL_SECONDS,
        ];
        $input = self::b64u((string) json_encode($header)) . '.' . self::b64u((string) json_encode($claims));
        $signature = '';
        if (!openssl_sign($input, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException(sprintf('Failed to sign %s JWT.', $this->audience));
        }

        return $input . '.' . self::b64u($signature);
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseJwk(string $raw, string $configName): array
    {
        $raw = trim($raw);
        $json = str_starts_with($raw, '{') ? $raw : base64_decode($raw, true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) {
            throw new InvalidArgumentException($configName . ' is neither JSON nor base64 JSON.');
        }
        if (isset($data['keys'][0]) && is_array($data['keys'][0])) {
            $data = $data['keys'][0];
        }
        if (($data['kty'] ?? '') !== 'RSA') {
            throw new InvalidArgumentException($configName . ' must be an RSA JWK.');
        }
        foreach (['kid', 'n', 'e', 'd', 'p', 'q', 'dp', 'dq', 'qi'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || $data[$field] === '') {
                throw new InvalidArgumentException(sprintf('%s is missing "%s".', $configName, $field));
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private static function jwkToPrivatePem(array $jwk): string
    {
        $body = self::asn1Int("\x00");
        foreach (['n', 'e', 'd', 'p', 'q', 'dp', 'dq', 'qi'] as $field) {
            $body .= self::asn1Int(self::b64uDecode((string) $jwk[$field]));
        }
        $der = "\x30" . self::asn1Len(strlen($body)) . $body;

        return "-----BEGIN RSA PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END RSA PRIVATE KEY-----\n";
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

    private static function b64u(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url value in JWK.');
        }

        return $decoded;
    }
}
