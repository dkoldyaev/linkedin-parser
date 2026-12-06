<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\BillingGrant;
use App\Entity\ScoringCharge;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Who may submit a scoring and what pays for it: first the free daily allowance, then paid grants
 * (earliest expiring first). Every submission leaves a ScoringCharge row; failed scorings are refunded.
 */
class BillingQuotaService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BillingConfig $config,
        private readonly ClockInterface $clock,
    ) {
    }

    public function isUnlimited(User $user): bool
    {
        return !$this->config->enabled || ($this->config->adminsUnlimited && $user->isAdmin());
    }

    /** Scorings the user can still submit now; null = no limit. */
    public function remaining(User $user): ?int
    {
        if ($this->isUnlimited($user)) {
            return null;
        }
        $now = $this->clock->now();
        $paid = 0;
        foreach ($this->activeGrants($user, $now) as $grant) {
            $paid += $grant->getRemaining();
        }
        return $this->freeRemaining($user, $now) + $paid;
    }

    /**
     * Reserve one scoring for a vacancy. Idempotent across message retries: an unconfirmed reservation
     * for the same vacancy is reused. Returns null when the user is not metered.
     *
     * @throws QuotaExceededException
     */
    public function reserve(User $user, int $vacancyId): ?ScoringCharge
    {
        if ($this->isUnlimited($user)) {
            return null;
        }

        // Exceeding the quota is decided inside the transaction but thrown after it: an exception escaping
        // wrapInTransaction() closes the EntityManager, which would break the long-running worker.
        $charge = $this->entityManager->wrapInTransaction(function () use ($user, $vacancyId): ?ScoringCharge {
            // Serializes reservations of one user, so parallel workers cannot spend the same allowance twice.
            $this->entityManager->lock($user, LockMode::PESSIMISTIC_WRITE);

            $pending = $this->entityManager->getRepository(ScoringCharge::class)->findOneBy([
                'user' => $user,
                'vacancyId' => $vacancyId,
                'status' => ScoringCharge::STATUS_RESERVED,
            ]);
            if ($pending !== null) {
                return $pending;
            }

            $now = $this->clock->now();
            $day = $this->config->billingDay($now);
            if ($this->freeRemaining($user, $now) > 0) {
                $charge = new ScoringCharge($user, $vacancyId, ScoringCharge::SOURCE_FREE, null, $day, $now);
            } else {
                $grant = $this->activeGrants($user, $now)[0] ?? null;
                if ($grant === null) {
                    return null;
                }
                $this->entityManager->lock($grant, LockMode::PESSIMISTIC_WRITE);
                $grant->consume();
                $charge = new ScoringCharge($user, $vacancyId, ScoringCharge::SOURCE_PLAN, $grant, $day, $now);
            }
            $this->entityManager->persist($charge);
            $this->entityManager->flush();

            return $charge;
        });
        if ($charge === null) {
            throw new QuotaExceededException($this->config->nextDayStart($this->clock->now()));
        }

        return $charge;
    }

    public function confirm(?ScoringCharge $charge, string $scoringTaskId): void
    {
        if ($charge === null) {
            return;
        }
        $charge->markCharged($scoringTaskId);
        $this->entityManager->flush();
    }

    /** Give the allowance back (submission failed for good, or scoring-api reported the task failed). */
    public function release(?ScoringCharge $charge): void
    {
        if ($charge === null || $charge->getStatus() === ScoringCharge::STATUS_REFUNDED) {
            return;
        }
        $charge->markRefunded();
        $charge->getGrant()?->giveBack();
        $this->entityManager->flush();
    }

    public function releaseForTask(string $scoringTaskId): void
    {
        $charge = $this->entityManager->getRepository(ScoringCharge::class)->findOneBy(['scoringTaskId' => $scoringTaskId]);
        $this->release($charge);
    }

    /**
     * @return array<string, mixed>
     */
    public function getStatus(User $user): array
    {
        $now = $this->clock->now();
        $grants = $this->activeGrants($user, $now);
        $paidRemaining = array_sum(array_map(static fn (BillingGrant $g): int => $g->getRemaining(), $grants));
        $unlimited = $this->isUnlimited($user);

        return [
            'enabled' => $this->config->enabled,
            'unlimited' => $unlimited,
            'free_per_day' => $this->config->freeScoringsPerDay,
            'free_used_today' => $this->freeUsed($user, $now),
            'free_remaining_today' => $this->freeRemaining($user, $now),
            'free_resets_at' => $this->config->nextDayStart($now)->format(DATE_ATOM),
            'paid_remaining' => $paidRemaining,
            'remaining' => $unlimited ? null : $this->freeRemaining($user, $now) + $paidRemaining,
            'grants' => array_map(static fn (BillingGrant $g): array => $g->toArray(), $grants),
        ];
    }

    private function freeUsed(User $user, \DateTimeImmutable $now): int
    {
        return (int)$this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(ScoringCharge::class, 'c')
            ->where('c.user = :user AND c.source = :source AND c.billingDay = :day AND c.status != :refunded')
            ->setParameter('user', $user)
            ->setParameter('source', ScoringCharge::SOURCE_FREE)
            ->setParameter('day', $this->config->billingDay($now))
            ->setParameter('refunded', ScoringCharge::STATUS_REFUNDED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function freeRemaining(User $user, \DateTimeImmutable $now): int
    {
        return max(0, $this->config->freeScoringsPerDay - $this->freeUsed($user, $now));
    }

    /**
     * @return list<BillingGrant> active grants with scorings left, earliest expiring first
     */
    private function activeGrants(User $user, \DateTimeImmutable $now): array
    {
        /** @var list<BillingGrant> $grants */
        $grants = $this->entityManager->createQueryBuilder()
            ->select('g')
            ->from(BillingGrant::class, 'g')
            ->where('g.user = :user AND g.validFrom <= :now AND g.validUntil > :now AND g.scoringsUsed < g.scoringsTotal')
            ->orderBy('g.validUntil', 'ASC')
            ->addOrderBy('g.id', 'ASC')
            ->setParameter('user', $user)
            ->setParameter('now', $now)
            ->getQuery()
            ->getResult();

        return $grants;
    }
}
