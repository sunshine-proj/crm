<?php

namespace App\Entity;

use App\Repository\OnlineOrderRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An order from a sales channel. It is imported once per external order id and runs as an ordinary sales order
 * (shipments, dispatch, invoice), so the online fields live here: who ordered, where it goes, the lines as charged,
 * and payment. Fulfilment is the sales order's status; cancellation is possible until something has shipped, and
 * delivery is confirmed once everything has shipped.
 */
#[ORM\Entity(repositoryClass: OnlineOrderRepository::class)]
#[ORM\Table(name: 'online_order')]
#[ORM\UniqueConstraint(name: 'uniq_online_order_external', columns: ['channel_id', 'external_order_id'])]
#[ORM\UniqueConstraint(name: 'uniq_online_order_sales_order', columns: ['sales_order_id'])]
#[ORM\Index(columns: ['status', 'payment_status'], name: 'idx_online_order_state')]
class OnlineOrder
{
    public const PAYMENT_STATUSES = ['pending', 'paid'];
    public const STATUSES = ['open', 'cancelled'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SalesChannel $channel;

    #[ORM\Column(length: 64)]
    private string $externalOrderId;

    #[ORM\OneToOne(targetEntity: SalesDocument::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SalesDocument $salesOrder;

    #[ORM\Column(length: 180)]
    private string $customerName;

    #[ORM\Column(length: 180)]
    private string $customerEmail;

    #[ORM\Column(length: 1000)]
    private string $shippingAddress;

    #[ORM\Column(type: Types::BIGINT)]
    private int $totalMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 16)]
    private string $paymentStatus = 'pending';

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $paymentReference = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(length: 16)]
    private string $status = 'open';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $cancelReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deliveredAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $placedAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(SalesChannel $channel, string $externalOrderId, SalesDocument $salesOrder, string $customerName, string $customerEmail, string $shippingAddress, \DateTimeImmutable $placedAt)
    {
        [$externalOrderId, $customerName, $customerEmail, $shippingAddress] = [trim($externalOrderId), trim($customerName), mb_strtolower(trim($customerEmail)), trim($shippingAddress)];
        if ($externalOrderId === '' || mb_strlen($externalOrderId) > 64) {
            throw new \InvalidArgumentException('Give the channel\'s order id in up to 64 characters.');
        }
        if ($customerName === '' || mb_strlen($customerName) > 180) {
            throw new \InvalidArgumentException('Give the customer\'s name in up to 180 characters.');
        }
        if (mb_strlen($customerEmail) > 180 || filter_var($customerEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Give the customer\'s email address.');
        }
        if ($shippingAddress === '' || mb_strlen($shippingAddress) > 1000) {
            throw new \InvalidArgumentException('Give the shipping address in up to 1000 characters.');
        }
        $this->channel = $channel;
        $this->externalOrderId = $externalOrderId;
        $this->salesOrder = $salesOrder;
        $this->customerName = $customerName;
        $this->customerEmail = $customerEmail;
        $this->shippingAddress = $shippingAddress;
        $this->totalMinor = $salesOrder->getTotalMinor();
        $this->currency = $salesOrder->getCurrency();
        $this->placedAt = $placedAt;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): SalesChannel { return $this->channel; }
    public function getExternalOrderId(): string { return $this->externalOrderId; }
    public function getSalesOrder(): SalesDocument { return $this->salesOrder; }
    public function getCustomerName(): string { return $this->customerName; }
    public function getCustomerEmail(): string { return $this->customerEmail; }
    public function getShippingAddress(): string { return $this->shippingAddress; }
    public function getTotalMinor(): int { return $this->totalMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getPaymentStatus(): string { return $this->paymentStatus; }
    public function getPaymentReference(): ?string { return $this->paymentReference; }
    public function getPaidAt(): ?\DateTimeImmutable { return $this->paidAt; }
    public function getStatus(): string { return $this->status; }
    public function getCancelReason(): ?string { return $this->cancelReason; }
    public function getDeliveredAt(): ?\DateTimeImmutable { return $this->deliveredAt; }
    public function getPlacedAt(): \DateTimeImmutable { return $this->placedAt; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isCancelled(): bool { return $this->status === 'cancelled'; }

    public function markPaid(string $reference, \DateTimeImmutable $paidAt): static
    {
        $reference = trim($reference);
        if ($this->isCancelled()) {
            throw new \DomainException('A cancelled order cannot be paid.');
        }
        if ($this->paymentStatus === 'paid') {
            throw new \DomainException('The order is already paid.');
        }
        if ($reference === '' || mb_strlen($reference) > 120) {
            throw new \InvalidArgumentException('Give the payment reference in up to 120 characters.');
        }
        $this->paymentStatus = 'paid';
        $this->paymentReference = $reference;
        $this->paidAt = $paidAt;

        return $this;
    }

    public function markDelivered(\DateTimeImmutable $deliveredAt): static
    {
        if ($this->isCancelled()) {
            throw new \DomainException('A cancelled order is not delivered.');
        }
        if ($this->deliveredAt !== null) {
            throw new \DomainException('Delivery of this order is already confirmed.');
        }
        if (!in_array($this->salesOrder->getStatus(), ['shipped', 'invoiced'], true)) {
            throw new \DomainException('Confirm delivery once the whole order has shipped.');
        }
        if ($deliveredAt < $this->placedAt) {
            throw new \InvalidArgumentException('The delivery time lies before the order was placed.');
        }
        $this->deliveredAt = $deliveredAt;

        return $this;
    }

    public function cancel(string $reason): static
    {
        $reason = trim($reason);
        if ($this->isCancelled()) {
            throw new \DomainException('The order is already cancelled.');
        }
        if (!in_array($this->salesOrder->getStatus(), ['open'], true)) {
            throw new \DomainException('Part of the order has shipped; handle it as a return instead.');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new \InvalidArgumentException('Give the reason for the cancellation in up to 500 characters.');
        }
        $this->status = 'cancelled';
        $this->cancelReason = $reason;
        $this->salesOrder->setStatus('cancelled');

        return $this;
    }
}
