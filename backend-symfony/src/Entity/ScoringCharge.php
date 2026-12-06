<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ledger entry for one scoring submitted to scoring-api: which allowance paid for it.
 *
 * reserved → charged when scoring-api accepted the task; reserved/charged → refunded when the task could not be
 * submitted or scoring-api reported it failed, so users pay only for delivered reports.
 */
#[ORM\Entity]
#[ORM\Table(name: 'billing_scoring_charges')]
#[ORM\Index(name: 'idx_scoring_charge_user_day', columns: ['user_id', 'billing_day'])]
#[ORM\Index(name: 'idx_scoring_charge_task', columns: ['scoring_task_id'])]
#[ORM\Index(name: 'idx_scoring_charge_user_vacancy', columns: ['user_id', 'vacancy_id', 'status'])]
class ScoringCharge
{
    public const SOURCE_FREE = 'free';
    public const SOURCE_PLAN = 'plan';

    public const STATUS_RESERVED = 'reserved';
    public const STATUS_CHARGED = 'charged';
    public const STATUS_REFUNDED = 'refunded';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::STATUS_RESERVED;

    #[ORM\Column(name: 'scoring_task_id', type: Types::STRING, length: 64, nullable: true)]
    private ?string $scoringTaskId = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(name: 'vacancy_id', type: Types::INTEGER)]
        private int $vacancyId,
        #[ORM\Column(type: Types::STRING, length: 16)]
        private string $source,
        #[ORM\ManyToOne(targetEntity: BillingGrant::class)]
        #[ORM\JoinColumn(name: 'grant_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
        private ?BillingGrant $grant,
        #[ORM\Column(name: 'billing_day', type: Types::STRING, length: 10)]
        private string $billingDay,
        #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getVacancyId(): int { return $this->vacancyId; }
    public function getSource(): string { return $this->source; }
    public function getGrant(): ?BillingGrant { return $this->grant; }
    public function getBillingDay(): string { return $this->billingDay; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getStatus(): string { return $this->status; }
    public function getScoringTaskId(): ?string { return $this->scoringTaskId; }

    public function markCharged(string $scoringTaskId): void
    {
        $this->status = self::STATUS_CHARGED;
        $this->scoringTaskId = $scoringTaskId;
    }

    public function markRefunded(): void
    {
        $this->status = self::STATUS_REFUNDED;
    }
}
