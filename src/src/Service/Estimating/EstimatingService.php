<?php

namespace App\Service\Estimating;

use App\Entity\ContractItem;
use App\Entity\CostCode;
use App\Entity\CostResource;
use App\Entity\CostResourcePrice;
use App\Entity\Deal;
use App\Entity\Estimate;
use App\Entity\EstimateItem;
use App\Entity\EstimateSection;
use App\Entity\Project;
use App\Entity\Tender;
use App\Entity\User;
use App\Repository\ContractItemRepository;
use App\Repository\CostCodeRepository;
use App\Repository\CostResourceRepository;
use App\Repository\EstimateItemRepository;
use App\Repository\EstimateRepository;
use App\Repository\EstimateSectionRepository;
use App\Repository\ProductRepository;
use App\Repository\SupplierRepository;
use App\Repository\TenderRepository;
use App\Service\Construction\ConstructionMoney;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractService;
use App\Service\FinanceCatalog;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Estimating and tendering: the cost database, priced bills of quantities in versions, CSV import and export,
 * tenders on deals, and turning the submitted estimate of a won tender into a project's contract items and
 * cost-code budgets. All pricing goes through EstimateCalculator.
 */
final class EstimatingService
{
    public const MAX_IMPORT_ROWS = 2000;

    public function __construct(
        private readonly CostResourceRepository $resources,
        private readonly EstimateRepository $estimates,
        private readonly EstimateSectionRepository $sections,
        private readonly EstimateItemRepository $items,
        private readonly TenderRepository $tenders,
        private readonly ProductRepository $products,
        private readonly SupplierRepository $suppliers,
        private readonly CostCodeRepository $costCodes,
        private readonly ContractItemRepository $contractItems,
        private readonly ContractService $contracts,
        private readonly EstimateCalculator $calculator,
        private readonly ConstructionMoney $money,
        private readonly FinanceCatalog $financeCatalog,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input code, name, kind, unit, unit_price, currency, wastage_percent, price_date, product_id, supplier_id */
    public function createResource(array $input, User $actor): CostResource
    {
        $currency = (string) ($input['currency'] ?? '');
        if (!$this->financeCatalog->supportsCurrency($currency)) {
            throw ConstructionRefused::invalid('Choose a supported currency: EUR, GBP or USD.');
        }
        if ($this->resources->findOneBy(['code' => trim((string) ($input['code'] ?? ''))]) !== null) {
            throw new ConstructionRefused('Another cost resource already uses this code.');
        }
        $resource = ConstructionRefused::guard(fn (): CostResource => new CostResource((string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), (string) ($input['kind'] ?? ''), (string) ($input['unit'] ?? ''), $this->contracts->amount($input['unit_price'] ?? null, 'Unit price'), $currency, $this->percent($input['wastage_percent'] ?? '0', 'Wastage'), $this->contracts->date($input['price_date'] ?? null, 'Price date')));
        $this->linkResource($resource, $input);
        $this->entityManager->persist($resource);
        $this->entityManager->persist(new CostResourcePrice($resource, $actor));
        $this->flushUnique('Another cost resource already uses this code.');

        return $resource;
    }

    /** @param array<string, mixed> $input */
    public function updateResource(CostResource $resource, array $input, User $actor): CostResource
    {
        ConstructionRefused::guard(static fn (): CostResource => $resource->describe((string) ($input['code'] ?? $resource->getCode()), (string) ($input['name'] ?? $resource->getName()), (string) ($input['kind'] ?? $resource->getKind()), (string) ($input['unit'] ?? $resource->getUnit())));
        $existing = $this->resources->findOneBy(['code' => $resource->getCode()]);
        if ($existing !== null && $existing !== $resource) {
            throw new ConstructionRefused('Another cost resource already uses this code.');
        }
        $price = isset($input['unit_price']) ? $this->contracts->amount($input['unit_price'], 'Unit price') : $resource->getUnitPriceMinor();
        $wastage = isset($input['wastage_percent']) ? $this->percent($input['wastage_percent'], 'Wastage') : $resource->getWastageBp();
        $date = isset($input['price_date']) ? $this->contracts->date($input['price_date'], 'Price date') : $resource->getPriceDate();
        if ($price !== $resource->getUnitPriceMinor() || $wastage !== $resource->getWastageBp() || $date != $resource->getPriceDate()) {
            ConstructionRefused::guard(static fn (): CostResource => $resource->reprice($price, $wastage, $date));
            $this->entityManager->persist(new CostResourcePrice($resource, $actor));
        }
        if (array_key_exists('product_id', $input) || array_key_exists('supplier_id', $input)) {
            $this->linkResource($resource, $input);
        }
        if (isset($input['active'])) {
            $resource->setActive((bool) $input['active']);
        }
        $this->flushUnique('Another cost resource already uses this code.');

        return $resource;
    }

    /** @param array<string, mixed> $input title, currency, based_on_id */
    public function createEstimate(Deal $deal, array $input, User $actor): Estimate
    {
        $basedOn = null;
        if (isset($input['based_on_id'])) {
            $basedOn = is_int($input['based_on_id']) ? $this->estimates->find($input['based_on_id']) : null;
            if (!$basedOn instanceof Estimate || $basedOn->getDeal()->getId() !== $deal->getId()) {
                throw ConstructionRefused::invalid('Base the new version on an estimate of this deal.');
            }
        }
        $currency = $basedOn?->getCurrency() ?? (string) ($input['currency'] ?? '');
        if (!$this->financeCatalog->supportsCurrency($currency)) {
            throw ConstructionRefused::invalid('Choose a supported currency: EUR, GBP or USD.');
        }
        $version = 1 + (int) $this->estimates->createQueryBuilder('estimate')->select('MAX(estimate.version)')
            ->andWhere('estimate.deal = :deal')->setParameter('deal', $deal)->getQuery()->getSingleScalarResult();
        $title = (string) ($input['title'] ?? $basedOn?->getTitle() ?? '');
        $estimate = ConstructionRefused::guard(static fn (): Estimate => new Estimate($deal, $version, $title, $currency, $actor, $basedOn));
        $this->entityManager->wrapInTransaction(function () use ($estimate, $basedOn): void {
            $this->entityManager->persist($estimate);
            if ($basedOn !== null) {
                foreach ($this->sectionsOf($basedOn) as $section) {
                    $copy = $section->copyFor($estimate);
                    $this->entityManager->persist($copy);
                    foreach ($this->itemsOf($section) as $item) {
                        $this->entityManager->persist($item->copyFor($copy));
                    }
                }
                if ($basedOn->getStatus() !== 'converted') {
                    $basedOn->supersede();
                }
            }
            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                throw new ConstructionRefused('Another version was created at the same time; please try again.');
            }
        });

        return $estimate;
    }

    /** @param array<string, mixed> $input title, markups {overhead, contingency, risk, profit} as percent strings */
    public function updateEstimate(Estimate $estimate, array $input): Estimate
    {
        if (isset($input['title'])) {
            ConstructionRefused::guard(static fn (): Estimate => $estimate->rename((string) $input['title']));
        }
        if (isset($input['markups'])) {
            $markups = $this->markups($input['markups']);
            ConstructionRefused::guard(static fn (): Estimate => $estimate->setMarkups($markups));
        }
        $this->entityManager->flush();

        return $estimate;
    }

    public function transition(Estimate $estimate, string $action): Estimate
    {
        ConstructionRefused::guard(static fn (): Estimate => $action === 'finalize' ? $estimate->finalize() : $estimate->reopen());
        if ($action === 'reopen' && $this->tenders->findOneBy(['submittedEstimate' => $estimate]) !== null) {
            throw new ConstructionRefused('This estimate was submitted with a tender and cannot be reopened; create a new version.');
        }
        $this->entityManager->flush();

        return $estimate;
    }

    /** @param array<string, mixed> $input code, title, markups (null to use the estimate's) */
    public function saveSection(Estimate $estimate, ?EstimateSection $section, array $input): EstimateSection
    {
        ConstructionRefused::guard(static fn () => $estimate->requireDraft());
        $code = trim((string) ($input['code'] ?? $section?->getCode() ?? ''));
        $existing = $this->sections->findOneBy(['estimate' => $estimate, 'code' => $code]);
        if ($existing !== null && $existing !== $section) {
            throw new ConstructionRefused('Another section of this estimate already uses this code.');
        }
        $section ??= ConstructionRefused::guard(fn (): EstimateSection => new EstimateSection($estimate, $code, (string) ($input['title'] ?? ''), 1 + $this->sections->count(['estimate' => $estimate])));
        ConstructionRefused::guard(static fn (): EstimateSection => $section->describe($code, (string) ($input['title'] ?? $section->getTitle())));
        if (array_key_exists('markups', $input)) {
            $markups = $input['markups'] === null ? null : $this->markups($input['markups']);
            ConstructionRefused::guard(static fn (): EstimateSection => $section->overrideMarkups($markups));
        }
        $this->entityManager->persist($section);
        $this->entityManager->flush();

        return $section;
    }

    public function removeSection(EstimateSection $section): void
    {
        ConstructionRefused::guard(static fn () => $section->getEstimate()->requireDraft());
        $this->entityManager->remove($section);
        $this->entityManager->flush();
    }

    /**
     * @param array<string, mixed> $input code, description, unit, quantity, cost_code, and either rate or
     *                                    build_up [{resource_id, quantity_per_unit}]
     */
    public function saveItem(EstimateSection $section, ?EstimateItem $item, array $input): EstimateItem
    {
        $estimate = $section->getEstimate();
        ConstructionRefused::guard(static fn () => $estimate->requireDraft());
        $code = trim((string) ($input['code'] ?? $item?->getCode() ?? ''));
        $existing = $this->items->findOneBy(['section' => $section, 'code' => $code]);
        if ($existing !== null && $existing !== $item) {
            throw new ConstructionRefused('Another item of this section already uses this code.');
        }
        $quantity = isset($input['quantity']) ? $this->quantity($input['quantity'], 'Quantity') : ($item?->getQuantityMilli() ?? 0);
        $fields = [$code, (string) ($input['description'] ?? $item?->getDescription() ?? ''), (string) ($input['unit'] ?? $item?->getUnit() ?? ''), $quantity, (string) ($input['cost_code'] ?? $item?->getCostCodeLabel() ?? '')];
        if ($item === null) {
            $item = ConstructionRefused::guard(fn (): EstimateItem => new EstimateItem($section, ...[...$fields, 1 + $this->items->count(['section' => $section])]));
        } else {
            ConstructionRefused::guard(static fn (): EstimateItem => $item->describe(...$fields));
        }
        if (array_key_exists('rate', $input) || array_key_exists('build_up', $input) || $item->getId() === null) {
            [$rate, $buildUp] = $this->pricing($estimate, $input);
            ConstructionRefused::guard(static fn (): EstimateItem => $item->price($rate, $buildUp));
        }
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        return $item;
    }

    public function removeItem(EstimateItem $item): void
    {
        ConstructionRefused::guard(static fn () => $item->getSection()->getEstimate()->requireDraft());
        $this->entityManager->remove($item);
        $this->entityManager->flush();
    }

    /** @return array{estimate: Estimate, sections: list<EstimateSection>, items: array<int, list<EstimateItem>>, totals: array<string, mixed>} */
    public function priced(Estimate $estimate): array
    {
        $sections = $this->sectionsOf($estimate);
        $items = [];
        foreach ($sections as $section) {
            $items[(int) $section->getId()] = $this->itemsOf($section);
        }
        try {
            $totals = $this->calculator->price($estimate, $sections, $items);
        } catch (\OverflowException $exception) {
            throw ConstructionRefused::invalid($exception->getMessage());
        }

        return ['estimate' => $estimate, 'sections' => $sections, 'items' => $items, 'totals' => $totals];
    }

    /**
     * Item-by-item difference of two versions of the same deal, matched by section and item code.
     *
     * @return array<string, mixed>
     */
    public function compare(Estimate $base, Estimate $other): array
    {
        if ($base->getDeal()->getId() !== $other->getDeal()->getId()) {
            throw ConstructionRefused::invalid('Compare versions of the same deal.');
        }
        $flatten = function (Estimate $estimate): array {
            $rows = [];
            foreach ($this->priced($estimate)['totals']['sections'] as $section) {
                foreach ($section['items'] as $row) {
                    $rows[$section['section']->getCode().'/'.$row['item']->getCode()] = ['description' => $row['item']->getDescription(), 'quantity' => $row['item']->getQuantityMilli(), 'cost' => $row['cost'], 'price' => $row['price']];
                }
            }

            return $rows;
        };
        $left = $flatten($base);
        $right = $flatten($other);
        $rows = [];
        foreach (array_unique([...array_keys($left), ...array_keys($right)]) as $key) {
            $a = $left[$key] ?? null;
            $b = $right[$key] ?? null;
            if ($a !== null && $b !== null && $a['quantity'] === $b['quantity'] && $a['cost'] === $b['cost'] && $a['price'] === $b['price']) {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'description' => ($b ?? $a)['description'],
                'change' => $a === null ? 'added' : ($b === null ? 'removed' : 'changed'),
                'quantity_before' => $a !== null ? $this->formatQuantity($a['quantity']) : null,
                'quantity_after' => $b !== null ? $this->formatQuantity($b['quantity']) : null,
                'price_before' => $a !== null ? $this->money->format($a['price']) : null,
                'price_after' => $b !== null ? $this->money->format($b['price']) : null,
                'price_difference' => $this->money->format(($b['price'] ?? 0) - ($a['price'] ?? 0)),
            ];
        }
        $totalA = $this->priced($base)['totals'];
        $totalB = $this->priced($other)['totals'];

        return [
            'base_id' => $base->getId(), 'base_version' => $base->getVersion(), 'other_id' => $other->getId(), 'other_version' => $other->getVersion(),
            'rows' => $rows,
            'cost_difference' => $this->money->format($totalB['cost'] - $totalA['cost']),
            'price_difference' => $this->money->format($totalB['price'] - $totalA['price']),
        ];
    }

    /** CSV of the priced bill; cells a spreadsheet would read as a formula are prefixed with a quote. */
    public function exportCsv(Estimate $estimate): string
    {
        $priced = $this->priced($estimate);
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['section_code', 'section_title', 'item_code', 'description', 'unit', 'quantity', 'rate', 'cost_code', 'cost', 'price'], escape: '');
        foreach ($priced['totals']['sections'] as $section) {
            foreach ($section['items'] as $row) {
                $item = $row['item'];
                fputcsv($handle, array_map(self::safeCell(...), [$section['section']->getCode(), $section['section']->getTitle(), $item->getCode(), $item->getDescription(), $item->getUnit(), $this->formatQuantity($item->getQuantityMilli()), $this->money->format($row['unit_rate']), $item->getCostCodeLabel(), $this->money->format($row['cost']), $this->money->format($row['price'])]), escape: '');
            }
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Adds the rows of a CSV (same columns as the export; cost and price are ignored) to a draft estimate as items
     * priced at the given rate. All rows are added or none.
     *
     * @return int number of items added
     */
    public function importCsv(Estimate $estimate, string $csv): int
    {
        ConstructionRefused::guard(static fn () => $estimate->requireDraft());
        if (strlen($csv) > 2_000_000) {
            throw ConstructionRefused::invalid('The CSV is limited to 2 MB.');
        }
        $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];
        $header = str_getcsv(array_shift($lines) ?? '', escape: '');
        $required = ['section_code', 'section_title', 'item_code', 'description', 'unit', 'quantity', 'rate', 'cost_code'];
        $columns = array_flip(array_map(static fn (string $name): string => strtolower(trim($name)), $header));
        if (array_diff($required, array_keys($columns)) !== []) {
            throw ConstructionRefused::invalid('The CSV needs the columns '.implode(', ', $required).'.');
        }
        if (count($lines) > self::MAX_IMPORT_ROWS) {
            throw ConstructionRefused::invalid(sprintf('Import at most %d rows at a time.', self::MAX_IMPORT_ROWS));
        }
        $count = 0;
        $this->entityManager->wrapInTransaction(function () use ($estimate, $lines, $columns, &$count): void {
            $sections = [];
            foreach ($this->sectionsOf($estimate) as $section) {
                $sections[$section->getCode()] = $section;
            }
            foreach ($lines as $index => $line) {
                if (trim($line) === '') {
                    continue;
                }
                $cells = str_getcsv($line, escape: '');
                $cell = static fn (string $name): string => ltrim(trim((string) ($cells[$columns[$name]] ?? '')), "'");
                $label = sprintf('Row %d: ', $index + 2);
                try {
                    $code = $cell('section_code');
                    $section = $sections[$code] ??= $this->saveSection($estimate, null, ['code' => $code, 'title' => $cell('section_title') !== '' ? $cell('section_title') : $code]);
                    $this->saveItem($section, null, ['code' => $cell('item_code'), 'description' => $cell('description'), 'unit' => $cell('unit'), 'quantity' => $cell('quantity'), 'rate' => $cell('rate'), 'cost_code' => $cell('cost_code')]);
                } catch (ConstructionRefused $refused) {
                    throw new ConstructionRefused($label.$refused->getMessage(), $refused->getStatus());
                }
                ++$count;
            }
        });

        return $count;
    }

    /** @param array<string, mixed> $input currency, submission_deadline, bid_bond, bid_bond_expiry */
    public function saveTender(Deal $deal, array $input): Tender
    {
        $tender = $this->tenders->findOneBy(['deal' => $deal]);
        $deadline = $this->contracts->date($input['submission_deadline'] ?? null, 'Submission deadline');
        if ($tender === null) {
            $currency = (string) ($input['currency'] ?? $deal->getCurrency() ?? '');
            if (!$this->financeCatalog->supportsCurrency($currency)) {
                throw ConstructionRefused::invalid('Choose a supported tender currency: EUR, GBP or USD.');
            }
            $tender = new Tender($deal, $currency, $deadline);
            $this->entityManager->persist($tender);
        }
        $bond = isset($input['bid_bond']) && $input['bid_bond'] !== '' ? $this->contracts->amount($input['bid_bond'], 'Bid bond') : 0;
        $expiry = $this->contracts->optionalDate(is_string($input['bid_bond_expiry'] ?? null) ? $input['bid_bond_expiry'] : null, 'Bid bond expiry');
        ConstructionRefused::guard(static fn (): Tender => $tender->plan($deadline, $bond, $expiry));
        $this->entityManager->flush();

        return $tender;
    }

    public function submitTender(Tender $tender, Estimate $estimate, User $actor): Tender
    {
        if ($estimate->getStatus() !== 'final') {
            throw new ConstructionRefused('Finalize the estimate before submitting it.');
        }
        $price = $this->priced($estimate)['totals']['price'];
        ConstructionRefused::guard(static fn (): Tender => $tender->submit($estimate, $price));
        $this->entityManager->flush();
        $this->auditLogger->info('Tender submitted.', ['tender_id' => $tender->getId(), 'deal_id' => $tender->getDeal()->getId(), 'estimate_id' => $estimate->getId(), 'price_minor' => $price, 'actor' => $actor->getUserIdentifier()]);

        return $tender;
    }

    /** @param array<string, mixed> $input result, reason, winning_price */
    public function decideTender(Tender $tender, array $input, User $actor): Tender
    {
        $winning = isset($input['winning_price']) && $input['winning_price'] !== '' ? $this->contracts->amount($input['winning_price'], 'Winning price') : null;
        ConstructionRefused::guard(static fn (): Tender => $tender->decide((string) ($input['result'] ?? ''), is_string($input['reason'] ?? null) ? $input['reason'] : null, $winning));
        $this->entityManager->flush();
        $this->auditLogger->info('Tender result recorded.', ['tender_id' => $tender->getId(), 'result' => $tender->getResult(), 'actor' => $actor->getUserIdentifier()]);

        return $tender;
    }

    /**
     * Turns the submitted estimate of a won tender into the contract of a project: one contract item per estimate item
     * (code "section.item", amount = item price) and one cost code per cost-code label (budget = item cost), added
     * to codes that already exist. The project must have a contract in the estimate currency that has not started
     * billing and has no items yet.
     *
     * @return array{items: int, cost_codes: int}
     */
    public function convert(Estimate $estimate, Project $project, User $actor): array
    {
        $tender = $this->tenders->findOneBy(['submittedEstimate' => $estimate]);
        if ($tender === null || $tender->getResult() !== 'won') {
            throw new ConstructionRefused('Only the submitted estimate of a won tender can be converted.');
        }
        $contract = $this->contracts->contractFor($project);
        if ($contract->getCurrency() !== $estimate->getCurrency()) {
            throw new ConstructionRefused('The contract and the estimate must use the same currency.');
        }
        if ($contract->isBillingStarted() || $this->contractItems->count(['contract' => $contract]) > 0) {
            throw new ConstructionRefused('The contract must have no items and no billing yet.');
        }
        if ($project->getClient()?->getId() !== $estimate->getDeal()->getClient()->getId()) {
            throw new ConstructionRefused('The project belongs to another client than the deal.');
        }
        $priced = $this->priced($estimate);
        $budgets = [];
        $lines = [];
        foreach ($priced['totals']['sections'] as $section) {
            foreach ($section['items'] as $row) {
                $code = $section['section']->getCode().'.'.$row['item']->getCode();
                if (mb_strlen($code) > 32 || preg_match('/^CO-\d+$/i', $code)) {
                    throw new ConstructionRefused(sprintf('Item code %s is too long for a contract item (32 characters) or reserved.', $code));
                }
                $label = $row['item']->getCostCodeLabel();
                $budgets[$label] = ($budgets[$label] ?? 0) + $row['cost'];
                $lines[] = [$code, $row['item']->getDescription(), $row['price'], $label];
            }
        }
        $created = 0;
        $this->entityManager->wrapInTransaction(function () use ($project, $contract, $budgets, $lines, $estimate, &$created): void {
            $codes = [];
            foreach ($this->costCodes->findForProject($project) as $code) {
                $codes[$code->getCode()] = $code;
            }
            foreach ($budgets as $label => $budget) {
                if (isset($codes[$label])) {
                    $codes[$label]->setBudgetMinor($codes[$label]->getBudgetMinor() + $budget);
                } else {
                    $codes[$label] = ConstructionRefused::guard(static fn (): CostCode => new CostCode($project, (string) $label, 'From estimate: '.$label, $budget));
                    $this->entityManager->persist($codes[$label]);
                    ++$created;
                }
            }
            foreach ($lines as [$code, $description, $price, $label]) {
                $this->entityManager->persist(ConstructionRefused::guard(static fn (): ContractItem => new ContractItem($contract, $code, $description, $price, $codes[$label])));
            }
            $estimate->markConverted($project);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Estimate converted into a contract.', ['estimate_id' => $estimate->getId(), 'project_id' => $project->getId(), 'items' => count($lines), 'actor' => $actor->getUserIdentifier()]);

        return ['items' => count($lines), 'cost_codes' => $created];
    }

    /** @return list<EstimateSection> */
    public function sectionsOf(Estimate $estimate): array
    {
        return $this->sections->findBy(['estimate' => $estimate], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /** @return list<EstimateItem> */
    public function itemsOf(EstimateSection $section): array
    {
        return $this->items->findBy(['section' => $section], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /** "12.5" units → 12500 thousandths. */
    public function quantity(mixed $value, string $label): int
    {
        if (!is_string($value) || !preg_match('/^(0|[1-9]\d{0,5})(?:\.(\d{1,3}))?$/D', trim($value), $matches)) {
            throw ConstructionRefused::invalid(sprintf('%s must be a number with at most three decimals.', $label));
        }
        $milli = (int) $matches[1] * 1000 + (int) str_pad($matches[2] ?? '', 3, '0');
        if ($milli > EstimateItem::MAX_QUANTITY_MILLI) {
            throw ConstructionRefused::invalid(sprintf('%s is limited to 100000.', $label));
        }

        return $milli;
    }

    public function formatQuantity(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** @return array{0: int|null, 1: list<array<string, mixed>>} */
    private function pricing(Estimate $estimate, array $input): array
    {
        $lines = $input['build_up'] ?? [];
        if (!is_array($lines)) {
            throw ConstructionRefused::invalid('build_up must be a list of resource lines.');
        }
        if ($lines === []) {
            return [$this->contracts->amount($input['rate'] ?? null, 'Unit rate'), []];
        }
        $buildUp = [];
        foreach ($lines as $line) {
            $resource = is_array($line) && is_int($line['resource_id'] ?? null) ? $this->resources->find($line['resource_id']) : null;
            if (!$resource instanceof CostResource || !$resource->isActive()) {
                throw ConstructionRefused::invalid('Each build-up line needs an active cost resource.');
            }
            if ($resource->getCurrency() !== $estimate->getCurrency()) {
                throw ConstructionRefused::invalid(sprintf('%s is priced in %s, the estimate in %s.', $resource->getCode(), $resource->getCurrency(), $estimate->getCurrency()));
            }
            $buildUp[] = [
                'resource_id' => (int) $resource->getId(), 'code' => $resource->getCode(), 'name' => $resource->getName(), 'kind' => $resource->getKind(), 'unit' => $resource->getUnit(),
                'unit_price_minor' => $resource->getUnitPriceMinor(), 'wastage_bp' => $resource->getWastageBp(),
                'quantity_per_unit_milli' => $this->quantity($line['quantity_per_unit'] ?? null, 'Quantity per unit'),
            ];
        }

        return [null, $buildUp];
    }

    /** @return array{overhead: int, contingency: int, risk: int, profit: int} */
    private function markups(mixed $input): array
    {
        if (!is_array($input)) {
            throw ConstructionRefused::invalid('Markups must be an object of percentages.');
        }
        $markups = [];
        foreach (Estimate::MARKUPS as $name) {
            $markups[$name] = $this->percent($input[$name] ?? '0', ucfirst($name));
        }

        return $markups;
    }

    private function percent(mixed $value, string $label): int
    {
        $bp = is_string($value) ? $this->money->parsePercent(trim($value)) : null;
        if ($bp === null) {
            throw ConstructionRefused::invalid(sprintf('%s must be a percentage from 0 to 100 with at most two decimals.', $label));
        }

        return $bp;
    }

    /** @param array<string, mixed> $input */
    private function linkResource(CostResource $resource, array $input): void
    {
        $product = isset($input['product_id']) ? $this->products->find((int) $input['product_id']) : null;
        $supplier = isset($input['supplier_id']) ? $this->suppliers->find((int) $input['supplier_id']) : null;
        if ((isset($input['product_id']) && $product === null) || (isset($input['supplier_id']) && $supplier === null)) {
            throw ConstructionRefused::invalid('The linked product or supplier does not exist.');
        }
        $resource->link($product, $supplier);
    }

    private function flushUnique(string $message): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused($message);
        }
    }

    private static function safeCell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
