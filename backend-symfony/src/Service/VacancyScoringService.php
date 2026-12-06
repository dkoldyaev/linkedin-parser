<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApprovedCV;
use App\Entity\ProcessingQueueItem;
use App\Entity\User;
use App\Entity\UserLLMTokenUsage;
use App\Entity\Vacancy;
use App\Entity\UserSetting;
use App\Entity\VacancyCVAnalysis;
use App\Message\ScoreVacancyMessage;
use App\Service\Billing\BillingQuotaService;
use App\Service\Billing\QuotaExceededException;
use App\Service\Mercure\MercurePublisherService;
use App\Service\Scoring\ScoringApiClient;
use App\Service\Scoring\ScoringApiUnavailableException;
use App\Service\Scoring\ScoringReportMapper;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Vacancy-to-CV scoring through the standalone scoring-api.
 *
 * Flow: a ScoreVacancyMessage submits a task to scoring-api (handleScoreMessage); scoring-api processes it
 * asynchronously and POSTs the v3.1 report to the app webhook, which calls applyScoringWebhook().
 * The queue item for the vacancy stays "processing" until the webhook arrives.
 */
class VacancyScoringService
{
    public const SCORING_POLICY_VERSION = 'scoring-api-v3.1';
    private const MAX_SUBMIT_ATTEMPTS = 4;

    private EntityManagerInterface $entityManager;
    private ScoringApiClient $scoringApi;
    private ScoringReportMapper $reportMapper;
    private MercurePublisherService $mercure;
    private MessageBusInterface $messageBus;
    private SerializerInterface $serializer;
    private LoggerInterface $logger;

    public function __construct(
        EntityManagerInterface $entityManager,
        ScoringApiClient $scoringApi,
        ScoringReportMapper $reportMapper,
        MercurePublisherService $mercure,
        MessageBusInterface $messageBus,
        SerializerInterface $serializer,
        LoggerInterface $logger,
        private readonly BillingQuotaService $billingQuota,
    ) {
        $this->entityManager = $entityManager;
        $this->scoringApi = $scoringApi;
        $this->reportMapper = $reportMapper;
        $this->mercure = $mercure;
        $this->messageBus = $messageBus;
        $this->serializer = $serializer;
        $this->logger = $logger;
    }

    public static function buildExternalId(int $vacancyId, int $userId, int $cvRevision): string
    {
        return sprintf('vacancy:%d:user:%d:cv:%d', $vacancyId, $userId, $cvRevision);
    }

    /**
     * @return array{vacancy_id: int, user_id: int, cv_revision: int}|null
     */
    public static function parseExternalId(?string $externalId): ?array
    {
        if ($externalId === null || preg_match('/^vacancy:(\d+):user:(\d+):cv:(\d+)$/', $externalId, $m) !== 1) {
            return null;
        }
        return ['vacancy_id' => (int)$m[1], 'user_id' => (int)$m[2], 'cv_revision' => (int)$m[3]];
    }

    public function triggerScoringForUserVacancies(User $user): int
    {
        $analysisRepo = $this->entityManager->getRepository(VacancyCVAnalysis::class);
        $analysisRepo->createQueryBuilder('a')
            ->update()
            ->set('a.isOutdated', ':true')
            ->where('a.user = :user')
            ->setParameter('true', true)
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();

        $vacancyRepo = $this->entityManager->getRepository(Vacancy::class);
        $vacancies = $vacancyRepo->findBy([
            'user' => $user,
            'status' => Vacancy::STATUS_NOT_CONTACTED,
        ]);

        $queueRepo = $this->entityManager->getRepository(ProcessingQueueItem::class);
        $pendingItems = $queueRepo->findBy([
            'user' => $user,
            'stage' => 'cv_scoring',
            'status' => 'pending',
        ]);
        $pendingVacIds = [];
        foreach ($pendingItems as $pi) {
            $pvId = $pi->getVacancyId();
            if ($pvId !== null) {
                $pendingVacIds[$pvId] = true;
            }
        }

        $now = new \DateTimeImmutable();
        $queuedCount = 0;
        // Re-scoring after a CV change queues only what the user can still pay for; the rest stays outdated.
        $allowance = $this->billingQuota->remaining($user);

        foreach ($vacancies as $vacancy) {
            if ($allowance !== null && $queuedCount >= $allowance) {
                break;
            }
            $desc = $vacancy->getDescription();
            if ($desc === null || trim($desc) === '') {
                continue;
            }

            $vId = $vacancy->getId();
            if ($vId !== null && isset($pendingVacIds[$vId])) {
                continue;
            }

            $taskId = Uuid::v4()->toRfc4122();
            $item = new ProcessingQueueItem(
                $taskId,
                $vacancy->getUrl() ?? ('vacancy://' . $vacancy->getId()),
                'pending',
                'cv_scoring',
                0,
                $now
            );
            $item->setUser($user);
            $item->setVacancyId($vacancy->getId());
            $this->entityManager->persist($item);

            $this->messageBus->dispatch(new ScoreVacancyMessage((int)$vacancy->getId(), (int)$user->getId(), true));
            $queuedCount++;
        }

        $this->entityManager->flush();

        $queueRepo = $this->entityManager->getRepository(ProcessingQueueItem::class);
        $totalRemaining = (int)$queueRepo->count([
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);

        $this->mercure->publish(
            'vacancies:' . $user->getId(),
            MercurePublisherService::EVENT_QUEUE_UPDATED,
            MercurePublisherService::MSG_QUEUE_UPDATED,
            [
                'total_remaining' => $totalRemaining,
                'queued_count' => $queuedCount,
            ]
        );

        $this->logger->info(sprintf('Enqueued %d vacancies for scoring for user %d', $queuedCount, $user->getId()));

        return $queuedCount;
    }

    public function markAnalysisOutdatedForVacancy(Vacancy $vacancy, User $user): void
    {
        $analysisRepo = $this->entityManager->getRepository(VacancyCVAnalysis::class);
        $analysisRepo->createQueryBuilder('a')
            ->update()
            ->set('a.isOutdated', ':true')
            ->where('a.vacancy = :vacancy AND a.user = :user')
            ->setParameter('true', true)
            ->setParameter('vacancy', $vacancy)
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    public function triggerScoringForVacancy(Vacancy $vacancy, User $user): void
    {
        $this->markAnalysisOutdatedForVacancy($vacancy, $user);

        $cvRepo = $this->entityManager->getRepository(ApprovedCV::class);
        $cv = $cvRepo->findOneBy(['user' => $user]);
        if ($cv === null || trim((string)$cv->getContent()) === '') {
            return;
        }

        $desc = $vacancy->getDescription();
        if ($desc === null || trim($desc) === '') {
            return;
        }

        $now = new \DateTimeImmutable();
        $taskId = Uuid::v4()->toRfc4122();
        $item = new ProcessingQueueItem(
            $taskId,
            $vacancy->getUrl() ?? ('vacancy://' . $vacancy->getId()),
            'pending',
            'cv_scoring',
            0,
            $now
        );
        $item->setUser($user);
        $item->setVacancyId($vacancy->getId());
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        $queueRepo = $this->entityManager->getRepository(ProcessingQueueItem::class);
        $totalRemaining = (int)$queueRepo->count([
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);

        $this->mercure->publish(
            'vacancies:' . $user->getId(),
            MercurePublisherService::EVENT_QUEUE_UPDATED,
            MercurePublisherService::MSG_QUEUE_UPDATED,
            [
                'total_remaining' => $totalRemaining,
                'queued_count' => 1,
                'vacancy_id' => $vacancy->getId(),
            ]
        );

        $this->messageBus->dispatch(new ScoreVacancyMessage((int)$vacancy->getId(), (int)$user->getId(), true));
    }

    public function handleScoreMessage(int $vacancyId, int $userId, bool $force): void
    {
        $vacancyRepo = $this->entityManager->getRepository(Vacancy::class);
        $userRepo = $this->entityManager->getRepository(User::class);
        $cvRepo = $this->entityManager->getRepository(ApprovedCV::class);
        $queueRepo = $this->entityManager->getRepository(ProcessingQueueItem::class);

        $vacancy = $vacancyRepo->find($vacancyId);
        $user = $userRepo->find($userId);

        if ($vacancy === null || $user === null) {
            return;
        }

        $cv = $cvRepo->findOneBy(['user' => $user]);
        if ($cv === null || trim((string)$cv->getContent()) === '') {
            $this->completeQueueItemsForVacancy($vacancyId, $user);
            return;
        }

        $description = $vacancy->getDescription();
        if ($description === null || trim($description) === '') {
            $this->completeQueueItemsForVacancy($vacancyId, $user);
            return;
        }

        try {
            $charge = $this->billingQuota->reserve($user, $vacancyId);
        } catch (QuotaExceededException $e) {
            $this->logger->info(sprintf('Scoring of vacancy %d skipped for user %d: quota exceeded', $vacancyId, (int)$user->getId()));
            $this->failQueueItemsForVacancy($vacancyId, $user, $e->getMessage());
            $this->publishQueueUpdated($user, $vacancyId);
            return;
        }

        try {
            $taskId = $this->scoringApi->createTask(
                $description,
                (string)$cv->getContent(),
                $this->resolveLanguage($user),
                self::buildExternalId($vacancyId, (int)$user->getId(), $cv->getRevision())
            );
            $this->billingQuota->confirm($charge, $taskId);
            $this->markQueueItemsProcessing($vacancyId, $user, $taskId);
            $this->logger->info(sprintf('Submitted vacancy %d to scoring-api as task %s', $vacancyId, $taskId));
            return;
        } catch (ScoringApiUnavailableException $e) {
            if ($this->registerSubmitAttempt($vacancyId, $user) < self::MAX_SUBMIT_ATTEMPTS) {
                $this->logger->warning(sprintf('scoring-api unavailable for vacancy %d, retrying: %s', $vacancyId, $e->getMessage()));
                throw new RecoverableMessageHandlingException($e->getMessage(), 0, $e);
            }
            $this->logger->error(sprintf('scoring-api unavailable for vacancy %d, giving up: %s', $vacancyId, $e->getMessage()));
            $this->billingQuota->release($charge);
            $this->failQueueItemsForVacancy($vacancyId, $user, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Error submitting vacancy %d to scoring-api: %s', $vacancyId, $e->getMessage()), [
                'exception' => $e,
            ]);
            $this->billingQuota->release($charge);
            $this->failQueueItemsForVacancy($vacancyId, $user, $e->getMessage());
        }

        $totalRemaining = (int)$queueRepo->count([
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);

        $this->mercure->publish(
            'vacancies:' . $user->getId(),
            MercurePublisherService::EVENT_QUEUE_UPDATED,
            MercurePublisherService::MSG_QUEUE_UPDATED,
            [
                'total_remaining' => $totalRemaining,
                'vacancy_id' => $vacancyId,
            ]
        );
    }

    /**
     * Apply a scoring-api webhook payload (already authenticated by the controller).
     *
     * @param array<string, mixed> $payload
     * @return bool false when the payload does not belong to this app (unknown external_id / vacancy / user)
     */
    public function applyScoringWebhook(array $payload): bool
    {
        $ids = self::parseExternalId(isset($payload['external_id']) ? (string)$payload['external_id'] : null);
        if ($ids === null) {
            return false;
        }
        $vacancy = $this->entityManager->getRepository(Vacancy::class)->find($ids['vacancy_id']);
        $user = $this->entityManager->getRepository(User::class)->find($ids['user_id']);
        if ($vacancy === null || $user === null || $vacancy->getUser()?->getId() !== $user->getId()) {
            return false;
        }

        $taskId = (string)($payload['task_id'] ?? '');
        $report = $payload['report'] ?? null;
        if (($payload['status'] ?? null) === 'completed' && is_array($report) && isset($report['decision'])) {
            $this->storeReport($vacancy, $user, $ids['cv_revision'], $report, $taskId);
            $this->completeQueueItemsForVacancy($ids['vacancy_id'], $user);
        } else {
            $error = (string)($payload['error'] ?? '');
            if ($error === '') {
                $errors = is_array($payload['validation_errors'] ?? null) ? $payload['validation_errors'] : [];
                $error = $errors !== [] ? implode('; ', array_map('strval', $errors)) : 'scoring-api task failed';
            }
            $this->logger->error(sprintf('scoring-api task %s for vacancy %d failed: %s', $taskId, $ids['vacancy_id'], $error));
            $this->failQueueItemsForVacancy($ids['vacancy_id'], $user, $error);
            // The user pays only for delivered reports: give the scoring back.
            if ($taskId !== '') {
                $this->billingQuota->releaseForTask($taskId);
            }
        }

        $this->recordTokenUsage($user, $payload['usage'] ?? null);
        $this->publishQueueUpdated($user, $ids['vacancy_id']);
        return true;
    }

    /**
     * Records the task's LLM token usage (sent by scoring-api per provider/model) against the user, as the legacy
     * backend did for its own LLM calls. Failed tasks are recorded too: their tokens were billed.
     */
    private function recordTokenUsage(User $user, mixed $usage): void
    {
        $byModel = is_array($usage) && is_array($usage['by_model'] ?? null) ? $usage['by_model'] : [];
        $now = new \DateTimeImmutable();
        $recorded = false;
        foreach ($byModel as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $prompt = max(0, (int)($entry['input_tokens'] ?? 0));
            $completion = max(0, (int)($entry['output_tokens'] ?? 0));
            if ($prompt + $completion === 0) {
                continue;
            }
            $this->entityManager->persist(new UserLLMTokenUsage(
                $user,
                mb_substr((string)($entry['provider'] ?? 'scoring-api'), 0, 32),
                mb_substr((string)($entry['model'] ?? 'unknown'), 0, 64),
                $prompt,
                $completion,
                $prompt + $completion,
                $now
            ));
            $recorded = true;
        }
        if ($recorded) {
            $this->entityManager->flush();
        }
    }

    /**
     * @param array<string, mixed> $report
     */
    private function storeReport(Vacancy $vacancy, User $user, int $cvRevision, array $report, string $taskId): VacancyCVAnalysis
    {
        $result = $this->reportMapper->toAnalysisResult($report, $this->resolveLanguage($user), $taskId);
        $overallScore = $this->reportMapper->overallScore($report);
        $modelId = (string)($report['versions']['model_version'] ?? 'scoring-api');
        $now = new \DateTimeImmutable();

        $currentCv = $this->entityManager->getRepository(ApprovedCV::class)->findOneBy(['user' => $user]);
        $isOutdated = $currentCv === null || $currentCv->getRevision() !== $cvRevision;

        /** @var VacancyCVAnalysis|null $analysis */
        $analysis = $this->entityManager->getRepository(VacancyCVAnalysis::class)->findOneBy(['vacancy' => $vacancy, 'user' => $user]);
        if ($analysis !== null) {
            $analysis->setCvRevision($cvRevision);
            $analysis->setScoringPolicyVersion(self::SCORING_POLICY_VERSION);
            $analysis->setModelId(mb_substr($modelId, 0, 128));
            $analysis->setOverallScore($overallScore);
            $analysis->setResult($result);
            $analysis->setIsOutdated($isOutdated);
            $analysis->setUpdatedAt($now);
        } else {
            $analysis = new VacancyCVAnalysis(
                $user,
                $vacancy,
                $cvRevision,
                self::SCORING_POLICY_VERSION,
                mb_substr($modelId, 0, 128),
                $overallScore,
                $result,
                null,
                $now
            );
            $analysis->setIsOutdated($isOutdated);
            $analysis->setUpdatedAt($now);
            $this->entityManager->persist($analysis);
        }

        $vacancy->setMatchScore($overallScore);
        $vacancy->setUpdatedAt($now);
        $this->entityManager->flush();

        $payload = json_decode($this->serializer->serialize($vacancy, 'json', ['groups' => ['vacancy:read']]), true);
        $this->mercure->publish(
            'vacancies:' . $user->getId(),
            MercurePublisherService::EVENT_VACANCY_UPDATED,
            MercurePublisherService::MSG_VACANCY_UPDATED,
            [
                'vacancy' => $payload,
                'vacancy_id' => $vacancy->getId(),
                'title' => $vacancy->getTitle(),
                'company' => $vacancy->getCompany(),
                'data' => $payload,
            ]
        );

        return $analysis;
    }

    private function resolveLanguage(User $user): string
    {
        $setting = $this->entityManager->getRepository(UserSetting::class)->findOneBy(['user' => $user, 'key' => 'locale']);
        $locale = $setting !== null ? strtolower(trim((string)$setting->getValue())) : 'ru';
        return str_starts_with($locale, 'en') ? 'en' : 'ru';
    }

    private function publishQueueUpdated(User $user, int $vacancyId): void
    {
        $totalRemaining = (int)$this->entityManager->getRepository(ProcessingQueueItem::class)->count([
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);
        $this->mercure->publish(
            'vacancies:' . $user->getId(),
            MercurePublisherService::EVENT_QUEUE_UPDATED,
            MercurePublisherService::MSG_QUEUE_UPDATED,
            [
                'total_remaining' => $totalRemaining,
                'vacancy_id' => $vacancyId,
            ]
        );
    }

    private function markQueueItemsProcessing(int $vacancyId, User $user, string $scoringTaskId): void
    {
        $items = $this->entityManager->getRepository(ProcessingQueueItem::class)->findBy([
            'vacancyId' => $vacancyId,
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);
        $now = new \DateTimeImmutable();
        foreach ($items as $item) {
            $item->setStatus('processing');
            $item->setStage('cv_scoring');
            $item->setError(null);
            $item->setUpdatedAt($now);
        }
        $this->entityManager->flush();
    }

    private function registerSubmitAttempt(int $vacancyId, User $user): int
    {
        $items = $this->entityManager->getRepository(ProcessingQueueItem::class)->findBy([
            'vacancyId' => $vacancyId,
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);
        $max = 0;
        foreach ($items as $item) {
            $item->setAttempts($item->getAttempts() + 1);
            $item->setUpdatedAt(new \DateTimeImmutable());
            $max = max($max, $item->getAttempts());
        }
        $this->entityManager->flush();
        return $max;
    }

    private function completeQueueItemsForVacancy(int $vacancyId, User $user): void
    {
        $queueRepo = $this->entityManager->getRepository(ProcessingQueueItem::class);
        $items = $queueRepo->findBy([
            'vacancyId' => $vacancyId,
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);

        $now = new \DateTimeImmutable();
        foreach ($items as $item) {
            $item->setStatus('completed');
            $item->setStage('completed');
            $item->setUpdatedAt($now);
        }
        $this->entityManager->flush();
    }

    private function failQueueItemsForVacancy(int $vacancyId, User $user, string $error): void
    {
        $queueRepo = $this->entityManager->getRepository(ProcessingQueueItem::class);
        $items = $queueRepo->findBy([
            'vacancyId' => $vacancyId,
            'user' => $user,
            'status' => ['pending', 'processing'],
        ]);

        $now = new \DateTimeImmutable();
        foreach ($items as $item) {
            $item->setStatus('failed');
            $item->setStage('failed');
            $item->setError($error);
            $item->setUpdatedAt($now);
        }
        $this->entityManager->flush();
    }
}
