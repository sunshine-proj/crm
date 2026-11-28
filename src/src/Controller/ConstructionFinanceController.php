<?php

namespace App\Controller;

use App\Entity\RevenueRecognitionEntry;
use App\Entity\User;
use App\Repository\RevenueRecognitionEntryRepository;
use App\Service\Construction\ConstructionLedger;
use App\Service\Construction\ConstructionMoney;
use App\Service\Construction\ContractService;
use App\Service\Construction\PayrollExport;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Finance side of construction: revenue recognition runs posted to the ledger, and the payroll export of site time. */
#[Route('/api/construction', name: 'api_construction_')]
#[IsGranted('ROLE_FINANCE')]
final class ConstructionFinanceController extends ConstructionApiController
{
    public function __construct(
        private readonly ConstructionLedger $ledger,
        private readonly RevenueRecognitionEntryRepository $recognitions,
        private readonly PayrollExport $payroll,
        private readonly ContractService $contracts,
        private readonly ConstructionMoney $money,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    #[Route('/projects/{id<\d+>}/revenue-recognition', name: 'revenue_recognition_list', methods: ['GET'])]
    public function runs(int $id): Response
    {
        return $this->respond(fn (): array => ['ledger_active' => $this->ledger->isActive(), 'runs' => array_map($this->run(...), $this->recognitions->findBy(['project' => $this->project($id)], ['asOf' => 'DESC', 'id' => 'DESC']))]);
    }

    #[Route('/projects/{id<\d+>}/revenue-recognition', name: 'revenue_recognition_run', methods: ['POST'])]
    public function recognise(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true) ?: [];
            $entry = $this->ledger->recognise($this->project($id), $this->contracts->date($body['as_of'] ?? null, 'As of'), $user, new \DateTimeImmutable('today'));
            $this->auditLogger->info('Revenue recognition posted.', ['project_id' => $id, 'entry_id' => $entry->getId(), 'change_minor' => $entry->getChangeMinor(), 'actor' => $user->getUserIdentifier()]);

            return $this->run($entry);
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/payroll-export', name: 'payroll_export', methods: ['GET'])]
    public function payroll(Request $request): Response
    {
        return $this->respond(function (User $user) use ($request): Response {
            $from = $this->contracts->date($request->query->get('from'), 'From');
            $to = $this->contracts->date($request->query->get('to'), 'To');
            $export = $this->payroll->export($from, $to);
            $this->auditLogger->info('Payroll export downloaded.', ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'rows' => $export['rows'], 'actor' => $user->getUserIdentifier()]);
            $response = new Response($export['csv'], Response::HTTP_OK, ['Content-Type' => 'text/csv; charset=UTF-8']);
            $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('site-payroll-%s-%s.csv', $from->format('Ymd'), $to->format('Ymd'))));

            return $response;
        });
    }

    private function run(RevenueRecognitionEntry $entry): array
    {
        return [
            'id' => $entry->getId(), 'as_of' => $entry->getAsOf()->format('Y-m-d'), 'currency' => $entry->getCurrency(),
            'percent_complete' => $entry->getPercentCompleteBp() !== null ? $this->money->formatPercent($entry->getPercentCompleteBp()) : null,
            'earned' => $this->money->format($entry->getEarnedMinor()), 'certified' => $this->money->format($entry->getCertifiedMinor()),
            'position' => $this->money->format($entry->getPositionMinor()), 'change' => $this->money->format($entry->getChangeMinor()),
            'created_by' => $entry->getCreatedBy()->getUserIdentifier(),
        ];
    }
}
