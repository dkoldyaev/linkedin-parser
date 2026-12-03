<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\ParserApiTokenSigner;
use App\Service\Scraper\ParserApiUnavailableException;
use App\Service\Scraper\RemoteParserApiClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ParserApiClientTest extends TestCase
{
    /** @var array{jwk: string, public: \OpenSSLAsymmetricKey} */
    private static array $keys;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64u = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $jwk = [
            'kty' => 'RSA', 'kid' => 'app-test',
            'n' => $b64u($rsa['n']), 'e' => $b64u($rsa['e']), 'd' => $b64u($rsa['d']),
            'p' => $b64u($rsa['p']), 'q' => $b64u($rsa['q']),
            'dp' => $b64u($rsa['dmp1']), 'dq' => $b64u($rsa['dmq1']), 'qi' => $b64u($rsa['iqmp']),
        ];
        self::$keys = [
            'jwk' => base64_encode((string) json_encode($jwk)),
            'public' => openssl_pkey_get_public(openssl_pkey_get_details($key)['key']),
        ];
    }

    public function testSignsVerifiableRs256Token(): void
    {
        $token = (new ParserApiTokenSigner(self::$keys['jwk'], 'parser-api'))->sign();
        [$h, $p, $s] = explode('.', $token);
        $sig = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
        self::assertSame(1, openssl_verify("$h.$p", $sig, self::$keys['public'], OPENSSL_ALGO_SHA256));
        $header = json_decode(base64_decode(strtr($h, '-_', '+/')), true);
        $claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
        self::assertSame(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'app-test'], $header);
        self::assertSame('parser-api', $claims['aud']);
        self::assertSame(300, $claims['exp'] - $claims['iat']);
    }

    public function testDisabledWithoutKey(): void
    {
        self::assertFalse((new ParserApiTokenSigner(''))->isEnabled());
    }

    public function testCallsV1WithJwtAndUnwrapsVacancy(): void
    {
        $captured = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse((string) json_encode([
                'url' => 'https://career.habr.com/vacancies/1',
                'vacancy' => ['source' => 'Habr Career', 'title' => 'Go Developer'],
            ]), ['http_code' => 200]);
        });
        $client = new RemoteParserApiClient($http, 'http://parser-api:4000/', new ParserApiTokenSigner(self::$keys['jwk']), new NullLogger());

        $result = $client->parseJob('https://career.habr.com/vacancies/1?utm=x', null);

        self::assertSame('POST', $captured['method']);
        self::assertSame('http://parser-api:4000/api/v1/parse', $captured['url']);
        self::assertSame(['url' => 'https://career.habr.com/vacancies/1?utm=x'], json_decode($captured['options']['body'], true));
        self::assertMatchesRegularExpression('/^Authorization: Bearer [\w-]+\.[\w-]+\.[\w-]+$/', implode("\n", array_filter($captured['options']['headers'], static fn ($h) => str_starts_with($h, 'Authorization'))));
        self::assertSame(['source' => 'Habr Career', 'title' => 'Go Developer', 'url' => 'https://career.habr.com/vacancies/1'], $result);
    }

    public function testSendsHtmlAndFallsBackOnError(): void
    {
        $body = null;
        $http = new MockHttpClient(function (string $m, string $u, array $options) use (&$body) {
            $body = json_decode($options['body'], true);

            return new MockResponse('{"detail":"Upstream responded with HTTP 404","retryable":false}', ['http_code' => 502]);
        });
        $client = new RemoteParserApiClient($http, 'http://parser-api:4000', new ParserApiTokenSigner(self::$keys['jwk']), new NullLogger());

        $result = $client->parseJob('https://www.linkedin.com/jobs/view/1/', '<html>x</html>');

        self::assertSame('<html>x</html>', $body['html']);
        self::assertSame('LinkedIn', $result['source']);
        self::assertNull($result['title']);
    }

    public function testThrowsRetryableErrorWhenSiteRateLimits(): void
    {
        $http = new MockHttpClient(new MockResponse(
            '{"detail":"Upstream responded with HTTP 429","upstream_status":429,"retryable":true,"retry_after":60}',
            ['http_code' => 502],
        ));
        $client = new RemoteParserApiClient($http, 'http://parser-api:4000', new ParserApiTokenSigner(self::$keys['jwk']), new NullLogger());

        try {
            $client->parseJob('https://www.linkedin.com/jobs/view/1/', null);
            self::fail('Expected ParserApiUnavailableException');
        } catch (ParserApiUnavailableException $e) {
            self::assertStringContainsString('HTTP 429', $e->getMessage());
            self::assertSame(60, $e->getRetryAfterSeconds());
        }
    }

    public function testThrowsRetryableErrorWhenParserApiIsUnreachable(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host: parser-api']));
        $client = new RemoteParserApiClient($http, 'http://parser-api:4000', new ParserApiTokenSigner(self::$keys['jwk']), new NullLogger());

        $this->expectException(ParserApiUnavailableException::class);
        $client->parseJob('https://career.habr.com/vacancies/1', null);
    }

    public function testSkipsRequestWithoutKey(): void
    {
        $http = new MockHttpClient(static fn () => throw new \LogicException('must not be called'));
        $client = new RemoteParserApiClient($http, 'http://parser-api:4000', new ParserApiTokenSigner(''), new NullLogger());

        self::assertSame('Upwork', $client->parseJob('https://upwork.com/jobs/~1', null)['source']);
    }
}
