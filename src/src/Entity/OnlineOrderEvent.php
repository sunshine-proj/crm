<?php

namespace App\Entity;

use App\Repository\OnlineOrderEventRepository;
use Doctrine\ORM\Mapping as ORM;

/** Append-only timeline of an online order: imported, stock reserved or short, paid, cancelled, shipped. */
#[ORM\Entity(repositoryClass: OnlineOrderEventRepository::class)]
#[ORM\Table(name: 'online_order_event')]
#[ORM\Index(columns: ['order_id', 'id'], name: 'idx_online_order_event_order')]
class OnlineOrderEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OnlineOrder $order;

    #[ORM\Column(length: 24)]
    private string $type;

    #[ORM\Column(length: 500)]
    private string $message;

    #[ORM\Column(length: 180)]
    private string $actor;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(OnlineOrder $order, string $type, string $message, string $actor)
    {
        if (strlen($type) > 24) {
            throw new \LengthException('Online order event types have at most 24 characters.');
        }
        $this->order = $order;
        $this->type = $type;
        $this->message = mb_substr($message, 0, 500);
        $this->actor = mb_substr($actor, 0, 180);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getOrder(): OnlineOrder { return $this->order; }
    public function getType(): string { return $this->type; }
    public function getMessage(): string { return $this->message; }
    public function getActor(): string { return $this->actor; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
