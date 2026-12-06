<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A pool of paid scorings, usable until valid_until. Created when a payment succeeds
 * (one grant per payment, enforced by the unique payment_id).
 */
#[ORM\Entity]
#[ORM\Table(name: 'billing_grants')]
#[ORM\UniqueConstraint(name: 'uq_billing_grant_payment', columns: ['payment_id'])]
#[ORM\Index(name: 'idx_billing_grant_user_valid', columns: ['user_id', 'valid_until'])]
class BillingGrant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'scorings_used', type: Types::INTEGER)]
    private int $scoringsUsed = 0;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\ManyToOne(targetEntity: BillingPayment::class)]
        #[ORM\JoinColumn(name: 'payment_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
        private ?BillingPayment $payment,
        #[ORM\Column(name: 'plan_code', type: Types::STRING, length: 32)]
        private string $planCode,
        #[ORM\Column(name: 'scorings_total', type: Types::INTEGER)]
        private int $scoringsTotal,
        #[ORM\Column(name: 'valid_from', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $validFrom,
        #[ORM\Column(name: 'valid_until', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $validUntil,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getPayment(): ?BillingPayment { return $this->payment; }
    public function getPlanCode(): string { return $this->planCode; }
    public function getScoringsTotal(): int { return $this->scoringsTotal; }
    public function getScoringsUsed(): int { return $this->scoringsUsed; }
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    public function getValidUntil(): \DateTimeImmutable { return $this->validUntil; }

    public function getRemaining(): int
    {
        return max(0, $this->scoringsTotal - $this->scoringsUsed);
    }

    public function isActive(\DateTimeImmutable $at): bool
    {
        return $this->validFrom <= $at && $at < $this->validUntil && $this->getRemaining() > 0;
    }

    public function consume(): void
    {
        $this->scoringsUsed++;
    }

    public function giveBack(): void
    {
        $this->scoringsUsed = max(0, $this->scoringsUsed - 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'plan' => $this->planCode,
            'scorings_total' => $this->scoringsTotal,
            'scorings_used' => $this->scoringsUsed,
            'scorings_remaining' => $this->getRemaining(),
            'valid_from' => $this->validFrom->format(DATE_ATOM),
            'valid_until' => $this->validUntil->format(DATE_ATOM),
        ];
    }
}
