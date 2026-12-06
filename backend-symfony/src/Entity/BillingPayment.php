<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One checkout of a paid plan through a payment gateway adapter (mock, stripe).
 * The plan terms are copied in, so later BILLING_PLANS edits do not change what was bought.
 */
#[ORM\Entity]
#[ORM\Table(name: 'billing_payments')]
#[ORM\UniqueConstraint(name: 'uq_billing_payment_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_billing_payment_gateway_id', columns: ['gateway', 'gateway_payment_id'])]
class BillingPayment
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELED = 'canceled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'gateway_payment_id', type: Types::STRING, length: 255, nullable: true)]
    private ?string $gatewayPaymentId = null;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(name: 'paid_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    public function __construct(
        #[ORM\Column(name: 'public_id', type: Types::STRING, length: 36)]
        private string $publicId,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(name: 'plan_code', type: Types::STRING, length: 32)]
        private string $planCode,
        #[ORM\Column(type: Types::INTEGER)]
        private int $scorings,
        #[ORM\Column(name: 'period_days', type: Types::INTEGER)]
        private int $periodDays,
        #[ORM\Column(type: Types::INTEGER)]
        private int $amount,
        #[ORM\Column(type: Types::STRING, length: 3)]
        private string $currency,
        #[ORM\Column(type: Types::STRING, length: 32)]
        private string $gateway,
        #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getPublicId(): string { return $this->publicId; }
    public function getUser(): User { return $this->user; }
    public function getPlanCode(): string { return $this->planCode; }
    public function getScorings(): int { return $this->scorings; }
    public function getPeriodDays(): int { return $this->periodDays; }
    public function getAmount(): int { return $this->amount; }
    public function getCurrency(): string { return $this->currency; }
    public function getGateway(): string { return $this->gateway; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getGatewayPaymentId(): ?string { return $this->gatewayPaymentId; }
    public function getStatus(): string { return $this->status; }
    public function getPaidAt(): ?\DateTimeImmutable { return $this->paidAt; }

    public function setGatewayPaymentId(string $gatewayPaymentId): void
    {
        $this->gatewayPaymentId = $gatewayPaymentId;
    }

    public function isFinal(): bool
    {
        return $this->status !== self::STATUS_PENDING;
    }

    public function markPaid(\DateTimeImmutable $at): void
    {
        $this->status = self::STATUS_PAID;
        $this->paidAt = $at;
    }

    public function markClosed(string $status): void
    {
        $this->status = $status;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->publicId,
            'plan' => $this->planCode,
            'scorings' => $this->scorings,
            'period_days' => $this->periodDays,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'gateway' => $this->gateway,
            'status' => $this->status,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'paid_at' => $this->paidAt?->format(DATE_ATOM),
        ];
    }
}
