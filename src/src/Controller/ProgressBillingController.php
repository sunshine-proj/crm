<?php

namespace App\Controller;

use App\Dto\CertificationInput;
use App\Dto\ConstructionInvoiceInput;
use App\Dto\PaymentApplicationInput;
use App\Dto\RetentionReleaseInput;
use App\Entity\PaymentApplication;
use App\Entity\User;
use App\Repository\PaymentApplicationRepository;
use App\Service\Construction\ConstructionPdfService;
use App\Service\Construction\ConstructionPresenter;
use App\Service\Construction\ContractService;
use App\Service\Construction\ProgressBillingService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Payment applications, certificates and retention of a construction contract (ROLE_QUANTITY_SURVEYOR). Invoicing a
 * certificate or a retention release creates a draft invoice; issuing it stays with finance.
 */
#[Route('/api/construction', name: 'api_construction_')]
#[IsGranted('ROLE_QUANTITY_SURVEYOR')]
final class ProgressBillingController extends ConstructionApiController
{
    public function __construct(
        private readonly ProgressBillingService $billing,
        private readonly ContractService $contracts,
        private readonly PaymentApplicationRepository $applications,
        private readonly ConstructionPresenter $presenter,
        private readonly ConstructionPdfService $pdf,
    ) {
    }

    #[Route('/projects/{id<\d+>}/payment-applications', name: 'payment_applications_list', methods: ['GET'])]
    public function list(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->application(...), $this->applications->findForProject($this->project($id))));
    }

    #[Route('/projects/{id<\d+>}/payment-applications', name: 'payment_applications_create', methods: ['POST'])]
    public function create(int $id, #[MapRequestPayload] PaymentApplicationInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->application($this->billing->create($this->project($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/payment-applications/{id<\d+>}', name: 'payment_applications_show', methods: ['GET'])]
    public function show(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->application($this->application($id)));
    }

    #[Route('/payment-applications/{id<\d+>}', name: 'payment_applications_update', methods: ['PUT'])]
    public function update(int $id, #[MapRequestPayload] PaymentApplicationInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->application($this->billing->update($this->application($id), $input->toArray())));
    }

    #[Route('/payment-applications/{id<\d+>}', name: 'payment_applications_delete', methods: ['DELETE'])]
    public function delete(int $id): Response
    {
        return $this->respond(function () use ($id): JsonResponse {
            $this->billing->delete($this->application($id));

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        });
    }

    #[Route('/payment-applications/{id<\d+>}/submit', name: 'payment_applications_submit', methods: ['POST'])]
    public function submit(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->application($this->billing->submit($this->application($id))));
    }

    #[Route('/payment-applications/{id<\d+>}/return', name: 'payment_applications_return', methods: ['POST'])]
    public function returnToDraft(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->application($this->billing->returnToDraft($this->application($id))));
    }

    #[Route('/payment-applications/{id<\d+>}/certify', name: 'payment_applications_certify', methods: ['POST'])]
    public function certify(int $id, #[MapRequestPayload] CertificationInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->application($this->billing->certify($this->application($id), $input->toArray(), $user)));
    }

    #[Route('/payment-applications/{id<\d+>}/invoice', name: 'payment_applications_invoice', methods: ['POST'])]
    public function invoice(int $id, #[MapRequestPayload] ConstructionInvoiceInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $application = $this->application($id);
            $this->billing->invoice($application, $input->toArray(), $user);

            return $this->presenter->application($application);
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/payment-applications/{id<\d+>}/pdf', name: 'payment_applications_pdf', methods: ['GET'])]
    public function pdf(int $id): Response
    {
        return $this->respond(function () use ($id): Response {
            $application = $this->application($id);

            return $this->pdfResponse($this->pdf->application($application), strtolower($application->getReference()).'.pdf');
        });
    }

    /** Draft invoice for the contract's advance payment. */
    #[Route('/projects/{id<\d+>}/advance/invoice', name: 'advance_invoice', methods: ['POST'])]
    public function invoiceAdvance(int $id, #[MapRequestPayload] ConstructionInvoiceInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $project = $this->project($id);
            $invoice = $this->billing->invoiceAdvance($project, $input->toArray(), $user);

            return ['invoice_id' => $invoice->getId(), 'invoice_number' => $invoice->getInvoiceNumber(), 'status' => $invoice->getStatus()];
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/projects/{id<\d+>}/retention', name: 'retention_show', methods: ['GET'])]
    public function retention(int $id): Response
    {
        return $this->respond(function () use ($id): array {
            $project = $this->project($id);

            return $this->presenter->retention($this->contracts->contractFor($project), $this->billing->retention($project));
        });
    }

    #[Route('/projects/{id<\d+>}/retention/releases', name: 'retention_release', methods: ['POST'])]
    public function release(int $id, #[MapRequestPayload] RetentionReleaseInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->release($this->billing->releaseRetention($this->project($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    private function application(int $id): PaymentApplication
    {
        return $this->found($this->applications->find($id), 'Payment application');
    }
}
