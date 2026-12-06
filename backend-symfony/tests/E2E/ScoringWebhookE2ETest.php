<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ProcessingQueueItem;
use App\Entity\ScoringCharge;
use App\Entity\UserLLMTokenUsage;
use App\Entity\Vacancy;
use App\Security\ParserApiTokenSigner;
use App\Tests\Support\ApiTestCase;

/**
 * scoring-api -> app webhook: signature, token/body binding, report projection and failure handling.
 * The private key below is a throwaway test key whose public part is SCORING_WEBHOOK_PUBLIC_JWK in .env.test.
 */
class ScoringWebhookE2ETest extends ApiTestCase
{
    private const TEST_WEBHOOK_PRIVATE_JWK = 'eyJrdHkiOiJSU0EiLCJhbGciOiJSUzI1NiIsInVzZSI6InNpZyIsImtpZCI6InRlc3Qtc2NvcmluZy13ZWJob29rIiwibiI6InQyTTloZnVSWGpoSWM0c2tpQjBFTGk4cE1vZkRkNTVVazhQdmVVeENYZy0taGhOZ3BTU2h5VWFyTDhsZGV3bklEQkFwU3lNX19rWVYtRGlHeHJpdTJsTG9XRUsyRGYxRW1oUC10QjBSUXdZV05NQnB3M3UwSklxa1p5eUwzbVRTOXZrZko0X29EcXBjbF9hdGdvQ1NyMGtEa0FHZmhraWx5a19UQjlyRVpIeTlSd3NjdmpsbFFvQzQwdzY2Yl9zNDlOLVFaamp1ZVJjS2hXNkpRLV90bU85aE5odFotaWNGZlFuRW9EZl9RdmpNbjhLdlpfa2dGX0l5NFNxd2d6akZiNjJqdEdnWmprVmd3NWloWnF0RVlXR3lRM2hUTTkwbGt5RVI2UXAwRy1TdFpLRDFhYnU2YngzdHh4bFE4SW5CYnlDMnhyTllYV2htdEJBRk5NdF9uUSIsImUiOiJBUUFCIiwiZCI6Ikx0a1ZVSEx4c2VZaTdCRnhwYXZ6ODNCc3o5SEs1M1gxR1VLR25MQVVqRDd0Wndid08zX2VMTEwyN0dBLWx6M3FjdHAyRWhIUk9UM2lRdVQ5MlNvNDBPRTVKY0wxQ3lIV01wNUZCUElnQk1VN1N3S1VnakhKMVVQdHQ4V3pmWDY0UGd0cUlBc3ROd0hpWVpmTXYzZmxBUTVmOEp2WmlzNW9QQVNrWG05T21IU3VLY2FBX2p2UFpqN2pmS0s5UXBlYzJYQWpSRS1XS1FrN0lFOVlsMUFOOTJFTXJ3VkNHWW80RjV4QjZGakd3NW9EOWlERjNBS0tBVEs5VVExYngwTmg3ejVLSnFYV0JGa0xFQmVJVFBHdnYxVXBGRFBnOExmRFhseFNEaTNONTUwb092Rk9OdTVJSkhseURaTUItemFWMUNKTzVwQ2ItQ09nb3hjU0dTNV9xUSIsInAiOiI3TXUxZ3hxSEl3NFNDMkYyZWtlNFFHRTdNZE44RXZfZUR3Z3hWN19NN0tZaUk5bXBPQU5yaXU5SVRnWGN6dmVZZXZUQjRyVVk5YTBtLWQzTnhjVk9wcC1JVXFCaDRDbG1zQnMwTzQ4bDkxSGQwUkdraVJ6Qy1GaUs3ajFNQlhnT040TzFXU3AtVmU5Ny1pUXBRaUlZdGdqV1VYeURtS3NCNjBybGx2N0VaU2MiLCJxIjoieGtLdnpmdnhhbU51bnRVNkI1OHVScE1qUGc3VFUtVWYxM2lOaEpqRkFhRkJVNzd6V3FaelItSGhmV0lEbmJYUnlMaDZmQkstVDdzZTZzbkVaSm5IbXhaNl9FcU5RMXhoN09yR3JuOHpaSGg5RGJzX1JGRURiQ29MNTBPbFN1M3J6eFdITVZSZFBndTBGQ0VhRllBYzdjRTlHM3VOa01YakYwWnQ2QU91VjVzIiwiZHAiOiJSOWNwMDRPNTJoWEx2YTR0RHI0eGxUNnFnZHhpdVRUdGZ1d0NaRmZwYVNhaUZ2UlRWWTRjRTRPekVSRFFRLTUwVVdGdWJVUjZOUmI2U3paUzFweWMxd3B4aG5mb0dlVVZwWG9yWjZKdloxQnNGcURlcFVhWGxGYndsNFQ3U25GNUJyaXJ6VWlLR2JKVmo3ZG0yUXlWS0swWHNKTXhMYUU4TE5HRlJFRTRfbU0iLCJkcSI6InhKcEt0Z3dhQ1hNU3RtVWlCMzdkcDlTdkJSSTBsQ1JKSUNZR3lDLXFaUVJnd01oQmtHb3hOVjRVZW42Z3NWc2s3bE9wLXJHbmtXOHdxSWx1dklnV2ZYLWNjLVVHRW45aENFeUV1M09lSmdxcGo5MVlUc203aUI1bDhXNk9VakJfUDdyTWRxbF9VVkRQd1lwVjBHNWJ3WlYzb0hJMEh4VnRMWjZFektnaDBmTSIsInFpIjoiUHRRa21pckR4ZXJMM1dKcm5PWlRxeTNZb2UwNnU3RUE4X2RYOC1DdUhmTFRzb2p2ZFMzdUEwcDJlb0ZscExNZXhzRWVFTUUzMVdkMFBCWjdDVVJfaDBRY2hjRXI3Q3NxQ0R4QUk0U3I2ZGxDRlh2YjF0elczYVZHNzdrQ1lwM1ZHTzc0REdaRHNvd1dXY1JWa1d1YmFfSVA3N1c3Y28zcm9BalZ0MHB0aWdzIn0=';

    public function testRejectsUnsignedAndForgedWebhooks(): void
    {
        $payload = $this->payload('task-1', 'vacancy:1:user:1:cv:1', 'completed');

        $this->postWebhook($payload, null);
        $this->assertSame(401, $this->client->getResponse()->getStatusCode());

        // A valid token issued for another task must not authorize this body
        $this->postWebhook($payload, $this->sign('task-other', 'vacancy:1:user:1:cv:1'));
        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testCompletedReportIsStoredAndServedAsCompatibility(): void
    {
        $this->queueItem(1, 1, 'processing');
        $usageBefore = $this->usageRows(1);
        $externalId = 'vacancy:1:user:1:cv:1';
        $this->postWebhook($this->payload('task-2', $externalId, 'completed'), $this->sign('task-2', $externalId));
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        // Token usage reported by scoring-api is recorded against the user, per provider and model.
        $newUsage = array_slice($this->usageRows(1), count($usageBefore));
        $this->assertCount(1, $newUsage);
        $this->assertSame('mistral', $newUsage[0]->getProvider());
        $this->assertSame('mistral-small-2503', $newUsage[0]->getModel());
        $this->assertSame(31000, $newUsage[0]->getPromptTokens());
        $this->assertSame(15000, $newUsage[0]->getCompletionTokens());
        $this->assertSame(46000, $newUsage[0]->getTotalTokens());

        $this->assertMercureEvent('vacancy_updated');

        $this->authenticateClientAs($this->client, 'dev@local.user', 'Dev User');
        $this->client->request('GET', '/api/v2/vacancies/1/compatibility');
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $data = $this->parseJsonResponse($this->client->getResponse());

        $this->assertSame(64.0, (float)$data['overall_score']);
        $this->assertSame('Сильный бэкенд, локация подтверждена.', $data['summary']);
        $this->assertFalse($data['is_outdated']);
        $this->assertSame('Python', $data['matched_requirements'][0]['requirement']);
        $this->assertStringContainsString('«8+ years experience in Python»', $data['matched_requirements'][0]['evidence']);
        $this->assertSame('Kubernetes: не подтверждено', $data['missing_requirements'][0]['requirement']);
        $this->assertSame('high', $data['missing_requirements'][0]['severity']);
        $this->assertSame('Требует подтверждения: право на работу', $data['critical_gaps'][0]['requirement']);
        $this->assertSame('Нужно подтвердить', $data['critical_gaps'][0]['impact']);
        $this->assertSame(['Укажите право на работу в шапке CV.'], $data['recommendations']);
        $this->assertSame('partially_matched', $data['seniority_assessment']['status']);

        $this->entityManager->clear();
        $vacancy = $this->entityManager->getRepository(Vacancy::class)->find(1);
        $this->assertSame(64.0, $vacancy->getMatchScore());
        $item = $this->entityManager->getRepository(ProcessingQueueItem::class)->findOneBy(['taskId' => 'q-1-1']);
        $this->assertSame('completed', $item->getStatus());
    }

    public function testFailedTaskFailsQueueItemAndUnknownTaskIsAcknowledged(): void
    {
        $this->queueItem(2, 1, 'processing');
        $usageBefore = count($this->usageRows(1));
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO billing_scoring_charges (user_id, vacancy_id, source, billing_day, created_at, status, scoring_task_id) VALUES (1, 2, 'free', '2026-01-01', '2026-01-01 10:00:00', 'charged', 'task-3')"
        );
        $externalId = 'vacancy:2:user:1:cv:1';
        $this->postWebhook($this->payload('task-3', $externalId, 'failed'), $this->sign('task-3', $externalId));
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->entityManager->clear();
        $item = $this->entityManager->getRepository(ProcessingQueueItem::class)->findOneBy(['taskId' => 'q-2-1']);
        $this->assertSame('failed', $item->getStatus());
        $this->assertSame('LLM timeout', $item->getError());
        $this->assertCount($usageBefore + 1, $this->usageRows(1), 'a failed task was still billed');
        $charge = $this->entityManager->getRepository(ScoringCharge::class)->findOneBy(['scoringTaskId' => 'task-3']);
        $this->assertSame(ScoringCharge::STATUS_REFUNDED, $charge?->getStatus(), 'the user does not pay for a failed scoring');

        // Vacancy 1 belongs to user 1, so user 2 cannot receive its result
        $foreign = 'vacancy:1:user:2:cv:1';
        $this->postWebhook($this->payload('task-4', $foreign, 'completed'), $this->sign('task-4', $foreign));
        $this->assertSame(202, $this->client->getResponse()->getStatusCode());
        $this->assertCount($usageBefore + 1, $this->usageRows(1), 'an ignored webhook records nothing');
    }

    /**
     * @return list<UserLLMTokenUsage>
     */
    private function usageRows(int $userId): array
    {
        $this->entityManager->clear();
        return $this->entityManager->getRepository(UserLLMTokenUsage::class)->findBy(['user' => $userId], ['id' => 'ASC']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postWebhook(array $payload, ?string $jwt): void
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($jwt !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
        }
        $this->client->request('POST', '/api/v2/webhooks/scoring', [], [], $server, (string)json_encode($payload));
    }

    private function sign(string $taskId, string $externalId): string
    {
        $jwk = json_decode((string)base64_decode(self::TEST_WEBHOOK_PRIVATE_JWK), true);
        $toPem = new \ReflectionMethod(ParserApiTokenSigner::class, 'jwkToPrivatePem');
        $key = openssl_pkey_get_private($toPem->invoke(null, $jwk));
        $b64 = static fn(string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $input = $b64((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $jwk['kid']]))
            . '.' . $b64((string)json_encode([
                'iss' => 'scoring-api', 'aud' => 'linkedin-parser-app', 'sub' => $taskId,
                'external_id' => $externalId, 'iat' => time(), 'exp' => time() + 300,
            ]));
        openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);
        return $input . '.' . $b64($signature);
    }

    private function queueItem(int $vacancyId, int $userId, string $status): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO processing_queue_items (task_id, user_id, url, status, stage, attempts, priority, vacancy_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?, ?)',
            [sprintf('q-%d-%d', $vacancyId, $userId), $userId, 'https://example.com/jobs/' . $vacancyId, $status, 'cv_scoring', $vacancyId, '2026-12-04 10:00:00', '2026-12-04 10:00:00']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $taskId, string $externalId, string $status): array
    {
        $bi = static fn(string $ru, string $en): array => ['ru' => $ru, 'en' => $en];
        $report = [
            'schema_version' => '3.1.0',
            'decision' => [
                'verdict_code' => 'conditional_blocker',
                'verdict' => $bi('Требуется подтверждение критических условий допуска', 'Critical eligibility conditions require verification'),
                'overall_eligibility' => 'verification_required',
                'technical_score' => 64,
                'overall_score' => 64,
                'insufficient_data' => false,
                'summary' => $bi('Сильный бэкенд, локация подтверждена.', 'Strong backend, location confirmed.'),
            ],
            'critical_obstacles' => [],
            'eligibility_checks' => [[
                'id' => 'R9', 'category' => 'work_permit', 'name' => 'right to work', 'status' => 'partial',
                'title' => $bi('Требует подтверждения: право на работу', 'Needs confirmation: right to work'),
                'description' => $bi('Проживание подтверждено, право на работу не указано.', 'Residence confirmed, right to work not stated.'),
                'question' => $bi('Есть ли у вас право на работу?', 'Do you have the right to work?'),
                'action' => $bi('Укажите право на работу.', 'State your right to work.'),
            ]],
            'confirmed_strengths' => [[
                'id' => 'R1', 'name' => 'Python', 'importance' => 'must', 'status' => 'matched',
                'evidence' => [['quote' => '8+ years experience in Python', 'company' => null]],
            ]],
            'unconfirmed_gaps' => [[
                'id' => 'R2', 'name' => 'Kubernetes', 'status' => 'not_found', 'criticality' => 'Высокая',
                'title' => $bi('Kubernetes: не подтверждено', 'Kubernetes: not confirmed'),
                'description' => $bi('Kubernetes в CV не упомянут.', 'Kubernetes is not mentioned in the CV.'),
            ]],
            'recommendations' => [[
                'req_ids' => ['R9'], 'scenario' => 'resolve_blocker',
                'action' => $bi('Укажите право на работу в шапке CV.', 'State the right to work in the CV header.'),
            ]],
            'requirements' => [[
                'id' => 'R3',
                'requirement' => ['category' => 'seniority', 'name' => 'senior'],
                'assessment' => ['status' => 'implied', 'gap_note' => $bi('Грейд подтверждается стажем.', 'Seniority follows from tenure.'), 'related_fact' => null],
            ]],
            'versions' => ['model_version' => 'mistral-small-2503'],
        ];

        return [
            'task_id' => $taskId,
            'external_id' => $externalId,
            'status' => $status,
            'report_status' => $status === 'completed' ? 'valid' : 'invalid',
            'validation_errors' => [],
            'report' => $status === 'completed' ? $report : null,
            'error' => $status === 'completed' ? null : 'LLM timeout',
            'usage' => [
                'calls' => 4,
                'input_tokens' => 31000,
                'output_tokens' => 15000,
                'cached_input_tokens' => 0,
                'by_model' => [[
                    'provider' => 'mistral', 'model' => 'mistral-small-2503', 'calls' => 4,
                    'input_tokens' => 31000, 'output_tokens' => 15000, 'cached_input_tokens' => 0,
                ]],
            ],
        ];
    }
}
