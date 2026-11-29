<?php

namespace App\Entity;

use App\Repository\ReturnRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A customer's request to send back items of an online order (RMA), with its reason, the window it falls in, what
 * arrived and in which condition, and how it ends: refunded (through the payment rules, with a credit note when the
 * order was invoiced), exchanged for a replacement order, or rejected.
 */
#[ORM\Entity(repositoryClass: ReturnRequestRepository::class)]
#[ORM\Table(name: 'return_request')]
#[ORM\UniqueConstraint(name: 'uniq_return_request_number', columns: ['number'])]
#[ORM\Index(columns: ['order_id'], name: 'idx_return_request_order')]
class ReturnRequest
{
    public const REASONS = ['damaged', 'defective', 'wrong_item', 'not_as_described', 'changed_mind', 'withdrawal', 'other'];
    public const STATUSES = ['requested', 'approved', 'received', 'refund_pending', 'refunded', 'exchanged', 'rejected'];
    public const RESOLUTIONS = ['refund', 'exchange'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 24)]
    private string $number;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private OnlineOrder $order;

    #[ORM\Column(length: 20)]
    private string $reason;

    #[ORM\Column(length: 1000)]
    private string $note;

    #[ORM\Column(length: 12)]
    private string $resolution;

    /** @var list<array{product_id: int, sku: string, description: string, quantity: int, received?: int, condition?: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $lines;

    #[ORM\Column(options: ['default' => false])]
    private bool $refundShipping = false;

    #[ORM\Column(length: 20)]
    private string $status = 'requested';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $windowEndsOn;

    /** Why a request outside the window was accepted, and by whom. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $windowOverride = null;

    #[ORM\Column(length: 180)]
    private string $requestedBy;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $decidedBy = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $refundMinor = null;

    #[ORM\ManyToOne(targetEntity: PaymentRefund::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?PaymentRefund $refund = null;

    #[ORM\ManyToOne(targetEntity: CreditNote::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CreditNote $creditNote = null;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OnlineOrder $replacementOrder = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param list<array{product_id: int, sku: string, description: string, quantity: int}> $lines */
    public function __construct(OnlineOrder $order, string $reason, string $note, string $resolution, array $lines, bool $refundShipping, \DateTimeImmutable $windowEndsOn, string $requestedBy)
    {
        $note = trim($note);
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Reason must be one of '.implode(', ', self::REASONS).'.');
        }
        if (!in_array($resolution, self::RESOLUTIONS, true)) {
            throw new \InvalidArgumentException('Ask for a refund or an exchange.');
        }
        if (mb_strlen($note) > 1000) {
            throw new \InvalidArgumentException('The note has at most 1000 characters.');
        }
        if ($lines === []) {
            throw new \InvalidArgumentException('Name the items to return.');
        }
        [$this->order, $this->reason, $this->note, $this->resolution, $this->lines, $this->refundShipping, $this->windowEndsOn, $this->requestedBy] = [$order, $reason, $note, $resolution, $lines, $refundShipping, $windowEndsOn, $requestedBy];
        $this->number = 'RMA-pending';
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getNumber(): string { return $this->number; }
    public function getOrder(): OnlineOrder { return $this->order; }
    public function getReason(): string { return $this->reason; }
    public function getNote(): string { return $this->note; }
    public function getResolution(): string { return $this->resolution; }
    /** @return list<array{product_id: int, sku: string, description: string, quantity: int, received?: int, condition?: string}> */
    public function getLines(): array { return $this->lines; }
    public function refundsShipping(): bool { return $this->refundShipping; }
    public function getStatus(): string { return $this->status; }
    public function getWindowEndsOn(): \DateTimeImmutable { return $this->windowEndsOn; }
    public function getWindowOverride(): ?string { return $this->windowOverride; }
    public function getRequestedBy(): string { return $this->requestedBy; }
    public function getDecidedBy(): ?string { return $this->decidedBy; }
    public function getRefundMinor(): ?int { return $this->refundMinor; }
    public function getRefund(): ?PaymentRefund { return $this->refund; }
    public function getCreditNote(): ?CreditNote { return $this->creditNote; }
    public function getReplacementOrder(): ?OnlineOrder { return $this->replacementOrder; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isOpen(): bool { return !in_array($this->status, ['refunded', 'exchanged', 'rejected'], true); }

    public function numbered(): void
    {
        $this->number = sprintf('RMA-%s-%05d', $this->createdAt->format('Y'), (int) $this->id);
    }

    public function overrideWindow(string $reason, string $actor): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 400) {
            throw new \InvalidArgumentException('Give the reason for accepting a return outside its window.');
        }
        $this->windowOverride = $reason.' ('.$actor.')';
    }

    public function approve(string $actor): void
    {
        $this->move(['requested'], 'approved');
        $this->decidedBy = $actor;
    }

    public function reject(string $actor): void
    {
        $this->move(['requested', 'approved'], 'rejected');
        $this->decidedBy = $actor;
    }

    /** @param list<array{product_id: int, received: int, condition: string}> $received */
    public function receive(array $received): void
    {
        $this->move(['approved'], 'received');
        foreach ($this->lines as $index => $line) {
            foreach ($received as $row) {
                if ($row['product_id'] === $line['product_id']) {
                    $this->lines[$index]['received'] = $row['received'];
                    $this->lines[$index]['condition'] = $row['condition'];
                }
            }
        }
    }

    public function refunding(int $amountMinor, PaymentRefund $refund): void
    {
        $this->move(['received'], $refund->getStatus() === 'completed' ? 'refunded' : 'refund_pending');
        [$this->refundMinor, $this->refund] = [$amountMinor, $refund];
    }

    public function refunded(?CreditNote $note): void
    {
        $this->move(['refund_pending', 'refunded'], 'refunded');
        $this->creditNote = $note ?? $this->creditNote;
    }

    public function credited(CreditNote $note): void
    {
        $this->creditNote = $note;
    }

    public function exchanged(OnlineOrder $replacement): void
    {
        $this->move(['received'], 'exchanged');
        $this->replacementOrder = $replacement;
    }

    /** @param list<string> $from */
    private function move(array $from, string $to): void
    {
        if (!in_array($this->status, $from, true)) {
            throw new \DomainException(sprintf('A %s return cannot become %s.', str_replace('_', ' ', $this->status), str_replace('_', ' ', $to)));
        }
        $this->status = $to;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
