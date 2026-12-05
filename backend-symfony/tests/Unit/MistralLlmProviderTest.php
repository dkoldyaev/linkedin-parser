<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Llm\LlmManager;
use App\Service\Llm\MistralLlmProvider;
use App\Service\Llm\MockLlmProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MistralLlmProviderTest extends TestCase
{
    public function testSummarizesVacancyThroughStrictJsonSchema(): void
    {
        $captured = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true), 'headers' => $options['headers']];

            return new MockResponse((string) json_encode(['choices' => [['message' => ['content' => json_encode([
                'title' => 'Backend Engineer',
                'company' => 'Wizeline',
                'location' => 'Remote, Mexico',
                'city' => null,
                'country' => 'Mexico',
                'is_closed' => false,
                'summary' => 'Разрабатывать сервисы на Go.',
                'tech_stack' => ['Go', ' ', 'Kafka'],
                'company_info' => '',
                'workplace_type' => 'remote',
                'salary_min' => 9000,
                'salary_max' => 6000,
                'salary_currency' => 'usd',
                'salary_period' => 'month',
            ])]]]]));
        });

        $result = (new MistralLlmProvider($http, 'key-1', 'mistral-small-latest'))
            ->summarizeVacancy('Backend Engineer', 'Wizeline', 'Build Go services with Kafka.', 'Remote', 'ru', []);

        self::assertSame('POST', $captured['method']);
        self::assertSame('https://api.mistral.ai/v1/chat/completions', $captured['url']);
        self::assertContains('Authorization: Bearer key-1', $captured['headers']);
        self::assertSame('mistral-small-latest', $captured['body']['model']);
        self::assertSame('json_schema', $captured['body']['response_format']['type']);
        self::assertTrue($captured['body']['response_format']['json_schema']['strict']);
        self::assertStringContainsString('Build Go services with Kafka.', $captured['body']['messages'][1]['content']);

        self::assertSame('Разрабатывать сервисы на Go.', $result['summary']);
        self::assertSame(['Go', 'Kafka'], $result['tech_stack']);
        self::assertNull($result['city']);
        self::assertSame(6000.0, $result['salary_min']);
        self::assertSame(9000.0, $result['salary_max']);
        self::assertSame('USD', $result['salary_currency']);
        self::assertSame('remote', $result['workplace_type']);
    }

    public function testFailsOnApiError(): void
    {
        $http = new MockHttpClient(new MockResponse('{"message":"Unauthorized"}', ['http_code' => 401]));

        $this->expectExceptionMessage('Mistral API error (401)');
        (new MistralLlmProvider($http, 'bad', 'mistral-small-latest'))
            ->summarizeVacancy('T', 'C', 'Description', '', 'ru', []);
    }

    public function testManagerNoLongerFallsBackToMockForMistral(): void
    {
        $mistral = new MistralLlmProvider(new MockHttpClient(), 'k', 'm');
        $manager = new LlmManager('mistral', new MockLlmProvider(), $mistral);

        self::assertSame($mistral, $manager->getDefaultProvider());
        self::assertSame('mock', $manager->getProvider('mock')->getName());
    }
}
