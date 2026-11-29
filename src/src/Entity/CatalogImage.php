<?php

namespace App\Entity;

use App\Repository\CatalogImageRepository;
use Doctrine\ORM\Mapping as ORM;

/** A picture of a catalog item, stored under a server-generated name after type detection and virus scanning. */
#[ORM\Entity(repositoryClass: CatalogImageRepository::class)]
#[ORM\Table(name: 'catalog_image')]
#[ORM\Index(columns: ['item_id', 'position'], name: 'idx_catalog_image_item')]
class CatalogImage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CatalogItem::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CatalogItem $item;

    #[ORM\Column(length: 64)]
    private string $storedName;

    #[ORM\Column(length: 32)]
    private string $mimeType;

    #[ORM\Column]
    private int $sizeBytes;

    #[ORM\Column(length: 64)]
    private string $sha256;

    #[ORM\Column(length: 255)]
    private string $altText;

    #[ORM\Column]
    private int $position;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(CatalogItem $item, StoredFile $file, string $altText, int $position)
    {
        $altText = trim($altText);
        if ($altText === '' || mb_strlen($altText) > 255) {
            throw new \InvalidArgumentException('Describe the picture for people who cannot see it (alt text, up to 255 characters).');
        }
        [$this->item, $this->storedName, $this->mimeType, $this->sizeBytes, $this->sha256, $this->altText, $this->position] = [$item, $file->storedName, $file->mimeType, $file->sizeBytes, $file->sha256, $altText, $position];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getItem(): CatalogItem { return $this->item; }
    public function getStoredName(): string { return $this->storedName; }
    public function getMimeType(): string { return $this->mimeType; }
    public function getSizeBytes(): int { return $this->sizeBytes; }
    public function getSha256(): string { return $this->sha256; }
    public function getAltText(): string { return $this->altText; }
    public function getPosition(): int { return $this->position; }
}
