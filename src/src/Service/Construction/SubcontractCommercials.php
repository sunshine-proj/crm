<?php

namespace App\Service\Construction;

use App\Entity\BackCharge;
use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractorDocument;
use App\Entity\SubcontractorRating;
use App\Entity\SubcontractVariation;
use App\Entity\Supplier;
use App\Entity\User;
use App\Repository\BackChargeRepository;
use App\Repository\SubcontractorRatingRepository;
use App\Repository\SubcontractVariationRepository;
use App\Service\Dms\DmsFileStorage;
use App\Service\Dms\ScannerUnavailable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Commercial records around a subcontract: variations (four-eyes, they change the value), back-charges (deducted
 * from the next bill), ratings of the subcontractor, and the files of compliance documents with their review.
 */
final class SubcontractCommercials
{
    public function __construct(
        private readonly SubcontractVariationRepository $variations,
        private readonly BackChargeRepository $backCharges,
        private readonly SubcontractorRatingRepository $ratings,
        private readonly SubcontractService $subcontracts,
        private readonly ContractService $contracts,
        private readonly DmsFileStorage $storage,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input description, amount (negative for an omission) */
    public function proposeVariation(SubcontractAgreement $agreement, array $input, User $actor): SubcontractVariation
    {
        $amount = $this->contracts->amount($input['amount'] ?? null, 'Variation amount', true);
        $number = 1 + count($this->variations->findBy(['agreement' => $agreement]));
        $variation = ConstructionRefused::guard(static fn (): SubcontractVariation => new SubcontractVariation($agreement, $number, (string) ($input['description'] ?? ''), $amount, $actor));
        $this->entityManager->persist($variation);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another variation was numbered at the same time; please try again.');
        }

        return $variation;
    }

    public function decideVariation(SubcontractVariation $variation, bool $approve, ?string $comment, User $actor): SubcontractVariation
    {
        $agreement = $variation->getAgreement();
        $this->entityManager->wrapInTransaction(function () use ($variation, $agreement, $approve, $comment, $actor): void {
            $this->entityManager->lock($agreement, LockMode::PESSIMISTIC_WRITE);
            ConstructionRefused::guard(static fn (): SubcontractVariation => $variation->decide($approve, $comment, $actor));
            if ($approve) {
                ConstructionRefused::guard(fn (): SubcontractAgreement => $agreement->vary($variation->getAmountMinor(), $this->subcontracts->approvedToDate($agreement)));
            }
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Subcontract variation decided.', ['variation_id' => $variation->getId(), 'subcontract_id' => $agreement->getId(), 'status' => $variation->getStatus(), 'amount_minor' => $variation->getAmountMinor(), 'value_minor' => $agreement->getValueMinor(), 'actor' => $actor->getUserIdentifier()]);

        return $variation;
    }

    /** @param array<string, mixed> $input description, amount, charged_on */
    public function recordBackCharge(SubcontractAgreement $agreement, array $input, User $actor): BackCharge
    {
        $amount = $this->contracts->amount($input['amount'] ?? null, 'Back-charge amount');
        $chargedOn = $this->contracts->date($input['charged_on'] ?? null, 'Charged on');
        $charge = ConstructionRefused::guard(static fn (): BackCharge => new BackCharge($agreement, (string) ($input['description'] ?? ''), $amount, $chargedOn, $actor));
        $this->entityManager->persist($charge);
        $this->entityManager->flush();
        $this->auditLogger->info('Back-charge recorded.', ['back_charge_id' => $charge->getId(), 'subcontract_id' => $agreement->getId(), 'amount_minor' => $amount, 'actor' => $actor->getUserIdentifier()]);

        return $charge;
    }

    public function cancelBackCharge(BackCharge $charge, User $actor): BackCharge
    {
        ConstructionRefused::guard(static fn (): BackCharge => $charge->cancel());
        $this->entityManager->flush();
        $this->auditLogger->info('Back-charge cancelled.', ['back_charge_id' => $charge->getId(), 'actor' => $actor->getUserIdentifier()]);

        return $charge;
    }

    /** @param array<string, mixed> $input quality, time, safety, communication (1–5), comment */
    public function rate(SubcontractAgreement $agreement, array $input, User $actor): SubcontractorRating
    {
        $scores = [];
        foreach (SubcontractorRating::ASPECTS as $aspect) {
            $scores[$aspect] = $input[$aspect] ?? null;
        }
        $comment = (string) ($input['comment'] ?? '');
        $rating = $this->ratings->findOneBy(['agreement' => $agreement, 'ratedBy' => $actor]);
        if ($rating === null) {
            $rating = ConstructionRefused::guard(static fn (): SubcontractorRating => new SubcontractorRating($agreement, $actor, $scores, $comment));
            $this->entityManager->persist($rating);
        } else {
            ConstructionRefused::guard(static fn (): SubcontractorRating => $rating->rate($scores, $comment));
        }
        $this->entityManager->flush();

        return $rating;
    }

    /**
     * Average scores of a subcontractor over all ratings (in hundredths, to stay exact), and the number of ratings.
     *
     * @return array{count: int, averages: array<string, string|null>, ratings: list<SubcontractorRating>}
     */
    public function supplierRatings(Supplier $supplier): array
    {
        $ratings = $this->ratings->createQueryBuilder('rating')
            ->innerJoin('rating.agreement', 'agreement')
            ->andWhere('agreement.supplier = :supplier')->setParameter('supplier', $supplier)
            ->orderBy('rating.updatedAt', 'DESC')
            ->getQuery()->getResult();
        $averages = [];
        foreach (SubcontractorRating::ASPECTS as $aspect) {
            $sum = array_sum(array_map(static fn (SubcontractorRating $rating): int => $rating->getScores()[$aspect], $ratings));
            $averages[$aspect] = $ratings === [] ? null : $this->hundredths(intdiv(200 * $sum + count($ratings), 2 * count($ratings)));
        }

        return ['count' => count($ratings), 'averages' => $averages, 'ratings' => $ratings];
    }

    /** Attaches the certificate file to a recorded compliance document, which then waits for review. */
    public function attachDocumentFile(SubcontractorDocument $document, ?UploadedFile $upload): SubcontractorDocument
    {
        if (!$upload instanceof UploadedFile) {
            throw ConstructionRefused::invalid('Upload a file using the file field.');
        }
        if ($document->getStoredName() !== null) {
            throw new ConstructionRefused('The document already has its file; record a renewal as a new document.');
        }
        try {
            $stored = $this->storage->store($upload);
        } catch (\InvalidArgumentException $exception) {
            throw ConstructionRefused::invalid($exception->getMessage());
        } catch (ScannerUnavailable $exception) {
            throw new ConstructionRefused($exception->getMessage(), Response::HTTP_SERVICE_UNAVAILABLE);
        }
        try {
            ConstructionRefused::guard(static fn (): SubcontractorDocument => $document->attachFile($stored));
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $this->storage->delete($stored->storedName);
            throw $exception;
        }

        return $document;
    }

    public function reviewDocument(SubcontractorDocument $document, bool $accept, string $note, User $actor): SubcontractorDocument
    {
        ConstructionRefused::guard(static fn (): SubcontractorDocument => $document->review($accept, $note, $actor));
        $this->entityManager->flush();
        $this->auditLogger->info('Subcontractor document reviewed.', ['document_id' => $document->getId(), 'status' => $document->getReviewStatus(), 'actor' => $actor->getUserIdentifier()]);

        return $document;
    }

    public function documentPath(SubcontractorDocument $document): string
    {
        $name = $document->getStoredName() ?? throw ConstructionRefused::notFound('This document has no file.');

        return $this->storage->path($name);
    }

    private function hundredths(int $value): string
    {
        return sprintf('%d.%02d', intdiv($value, 100), $value % 100);
    }
}
