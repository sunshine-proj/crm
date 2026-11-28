<?php

namespace App\Service\Construction;

use App\Entity\Invoice;
use App\Repository\PaymentApplicationRepository;
use App\Repository\RetentionReleaseRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps draft invoices generated from payment certificates and retention releases in step with their source. Such a
 * draft cannot be edited (its amount comes from the certificate); deleting it frees the certificate to be invoiced
 * again and puts released retention back on hold.
 */
final class ConstructionInvoiceLinks
{
    public function __construct(
        private readonly PaymentApplicationRepository $applications,
        private readonly RetentionReleaseRepository $releases,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Why the invoice cannot be edited by hand, or null when it is not generated from construction billing. */
    public function editRefusal(Invoice $invoice): ?string
    {
        if ($this->applications->count(['invoice' => $invoice]) > 0) {
            return 'This invoice was generated from a payment certificate; delete the draft and invoice the certificate again instead of editing it.';
        }
        if ($this->releases->count(['invoice' => $invoice]) > 0) {
            return 'This invoice was generated from a retention release; delete the draft and release the retention again instead of editing it.';
        }

        return null;
    }

    /** Call before removing a draft invoice; the caller flushes. */
    public function releaseDraft(Invoice $invoice): void
    {
        foreach ($this->applications->findBy(['invoice' => $invoice]) as $application) {
            $application->releaseInvoice();
        }
        foreach ($this->releases->findBy(['invoice' => $invoice]) as $release) {
            $this->entityManager->remove($release);
        }
    }
}
