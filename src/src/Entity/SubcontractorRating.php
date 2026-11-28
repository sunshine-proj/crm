<?php

namespace App\Entity;

use App\Repository\SubcontractorRatingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A rating of a subcontractor's performance on one subcontract, 1 to 5 per aspect; one per person and subcontract. */
#[ORM\Entity(repositoryClass: SubcontractorRatingRepository::class)]
#[ORM\Table(name: 'subcontractor_rating')]
#[ORM\UniqueConstraint(name: 'uniq_subcontractor_rating', columns: ['agreement_id', 'rated_by_id'])]
class SubcontractorRating
{
    public const ASPECTS = ['quality', 'time', 'safety', 'communication'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SubcontractAgreement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SubcontractAgreement $agreement;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $quality;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $time;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $safety;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $communication;

    #[ORM\Column(length: 2000)]
    private string $comment;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $ratedBy;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param array<string, int> $scores quality, time, safety, communication */
    public function __construct(SubcontractAgreement $agreement, User $ratedBy, array $scores, string $comment)
    {
        $this->agreement = $agreement;
        $this->ratedBy = $ratedBy;
        $this->rate($scores, $comment);
    }

    public function getId(): ?int { return $this->id; }
    public function getAgreement(): SubcontractAgreement { return $this->agreement; }
    public function getRatedBy(): User { return $this->ratedBy; }
    public function getComment(): string { return $this->comment; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** @return array<string, int> */
    public function getScores(): array
    {
        return ['quality' => $this->quality, 'time' => $this->time, 'safety' => $this->safety, 'communication' => $this->communication];
    }

    /** @param array<string, int> $scores */
    public function rate(array $scores, string $comment): static
    {
        foreach (self::ASPECTS as $aspect) {
            if (!isset($scores[$aspect]) || !is_int($scores[$aspect]) || $scores[$aspect] < 1 || $scores[$aspect] > 5) {
                throw new \InvalidArgumentException('Score quality, time, safety and communication from 1 to 5.');
            }
        }
        if (mb_strlen($comment) > 2000) {
            throw new \InvalidArgumentException('Keep the comment to 2000 characters.');
        }
        [$this->quality, $this->time, $this->safety, $this->communication] = [$scores['quality'], $scores['time'], $scores['safety'], $scores['communication']];
        $this->comment = trim($comment);
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
