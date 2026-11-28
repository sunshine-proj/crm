<?php

namespace App\Entity;

use App\Repository\CostCodeTemplateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A reusable list of cost codes (code and name) that a quantity surveyor applies to a new project. */
#[ORM\Entity(repositoryClass: CostCodeTemplateRepository::class)]
#[ORM\Table(name: 'cost_code_template')]
#[ORM\UniqueConstraint(name: 'uniq_cost_code_template_name', columns: ['name'])]
class CostCodeTemplate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name;

    /** @var list<array{code: string, name: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $lines;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param list<array{code: string, name: string}> $lines */
    public function __construct(string $name, array $lines)
    {
        $this->define($name, $lines);
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    /** @return list<array{code: string, name: string}> */
    public function getLines(): array { return $this->lines; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** @param list<array{code: string, name: string}> $lines */
    public function define(string $name, array $lines): static
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Name the template in up to 120 characters.');
        }
        if ($lines === [] || count($lines) > 300) {
            throw new \InvalidArgumentException('A template has 1 to 300 cost codes.');
        }
        $seen = [];
        $clean = [];
        foreach ($lines as $line) {
            $code = trim((string) ($line['code'] ?? ''));
            $label = trim((string) ($line['name'] ?? ''));
            if ($code === '' || mb_strlen($code) > 32 || $label === '' || mb_strlen($label) > 255) {
                throw new \InvalidArgumentException('Each cost code needs a code of up to 32 characters and a name of up to 255.');
            }
            if (isset($seen[mb_strtolower($code)])) {
                throw new \InvalidArgumentException(sprintf('Cost code %s appears twice.', $code));
            }
            $seen[mb_strtolower($code)] = true;
            $clean[] = ['code' => $code, 'name' => $label];
        }
        $this->name = $name;
        $this->lines = $clean;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
