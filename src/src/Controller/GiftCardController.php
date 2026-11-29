<?php

namespace App\Controller;

use App\Entity\GiftCard;
use App\Entity\GiftCardTransaction;
use App\Entity\User;
use App\Repository\GiftCardRepository;
use App\Repository\GiftCardTransactionRepository;
use App\Repository\OnlineOrderRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use App\Service\Payments\GiftCards;
use App\Service\Payments\PaymentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gift cards (module payments, setting gift_cards). Customer service looks cards up, blocks them, gives a new code and
 * spends a card on an order; finance sells cards by hand, cancels them, changes expiry dates and checks the liability.
 * Codes appear only in the response that made them.
 */
#[Route('/api/payments', name: 'api_payments_')]
final class GiftCardController extends AbstractController
{
    public function __construct(
        private readonly GiftCards $giftCards,
        private readonly PaymentService $payments,
        private readonly GiftCardRepository $cards,
        private readonly GiftCardTransactionRepository $transactions,
        private readonly OnlineOrderRepository $orders,
        private readonly InvoiceMoney $money,
        private readonly \App\Service\Construction\ConstructionMoney $signed,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** ?status=&last4=&order_id= : the newest 200 cards. */
    #[Route('/gift-cards', name: 'gift_cards', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function list(Request $request): JsonResponse
    {
        $criteria = [];
        $status = $request->query->getString('status');
        if (in_array($status, GiftCard::STATUSES, true)) {
            $criteria['status'] = $status;
        }
        $lastFour = strtoupper($request->query->getString('last4'));
        if (preg_match('/^[A-Z0-9]{4}$/D', $lastFour) === 1) {
            $criteria['lastFour'] = $lastFour;
        }
        if ($request->query->getInt('order_id') > 0) {
            $criteria['order'] = $request->query->getInt('order_id');
        }

        return $this->json(array_map($this->view(...), $this->cards->findBy($criteria, ['id' => 'DESC'], 200)));
    }

    /** {value, currency, expires_on?, reference?}: a card sold by hand; the response holds its code, once. */
    #[Route('/gift-cards', name: 'gift_cards_issue', methods: ['POST'])]
    #[IsGranted('ROLE_FINANCE')]
    public function issue(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $body = $this->body($request);
            $value = is_string($body['value'] ?? null) ? $this->money->parseMinor($body['value']) : null;
            if ($value === null) {
                throw EcommerceRefused::invalid('The value is a decimal with at most two places.');
            }
            $currency = is_string($body['currency'] ?? null) ? strtoupper(trim($body['currency'])) : '';
            ['card' => $card, 'code' => $code] = $this->giftCards->issueManual($value, $currency, $this->date($body['expires_on'] ?? null), is_string($body['reference'] ?? null) ? $body['reference'] : null, $this->actor());

            return $this->view($card) + ['code' => GiftCards::format($code)];
        }, Response::HTTP_CREATED);
    }

    #[Route('/gift-cards/{id<\d+>}', name: 'gift_cards_show', methods: ['GET'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function show(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail($this->card($id)));
    }

    /** {code}: finds a card by its code (for a customer asking about their balance). */
    #[Route('/gift-cards/lookup', name: 'gift_cards_lookup', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function lookup(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request): array {
            $code = $this->body($request)['code'] ?? null;
            $card = is_string($code) ? $this->giftCards->find($code) : null;

            return $card === null ? throw EcommerceRefused::notFound('No gift card has this code.') : $this->detail($card);
        });
    }

    /** {blocked: bool}: a blocked card cannot be spent until it is unblocked. */
    #[Route('/gift-cards/{id<\d+>}/block', name: 'gift_cards_block', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function block(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $card = $this->card($id);
            $blocked = ($this->body($request)['blocked'] ?? true) === true;
            EcommerceRefused::guard(static fn (): GiftCard => $card->block($blocked));
            $this->entityManager->flush();

            return $this->detail($card);
        });
    }

    /** A new code for a lost one (the old code stops working); the channel's webhook gets it too. */
    #[Route('/gift-cards/{id<\d+>}/new-code', name: 'gift_cards_new_code', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function newCode(int $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $card = $this->card($id);
            $code = $this->giftCards->replaceCode($card, $this->actor());

            return $this->detail($card) + ['code' => GiftCards::format($code)];
        });
    }

    /** {expires_on: "YYYY-MM-DD"|null} */
    #[Route('/gift-cards/{id<\d+>}/expiry', name: 'gift_cards_expiry', methods: ['PUT'])]
    #[IsGranted('ROLE_FINANCE')]
    public function expiry(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $card = $this->card($id);
            $day = $this->date($this->body($request)['expires_on'] ?? null);
            EcommerceRefused::guard(static fn (): GiftCard => $card->expireOn($day, new \DateTimeImmutable('today')));
            $this->entityManager->flush();

            return $this->detail($card);
        });
    }

    /** {reason}: cancels the card and takes its balance off (a card sold by hand is paid back from cash). */
    #[Route('/gift-cards/{id<\d+>}/void', name: 'gift_cards_void', methods: ['POST'])]
    #[IsGranted('ROLE_FINANCE')]
    public function void(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail($this->giftCards->void($this->card($id), (string) ($this->body($request)['reason'] ?? ''), $this->actor())));
    }

    /** ?currency=EUR : what is owed on gift cards and how it compares with the ledger. */
    #[Route('/gift-cards/liability', name: 'gift_cards_liability', methods: ['GET'])]
    #[IsGranted('ROLE_FINANCE')]
    public function liability(Request $request): JsonResponse
    {
        $currency = strtoupper($request->query->getString('currency', 'EUR'));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return $this->json(['error' => 'The currency is a three-letter ISO code.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $figures = $this->giftCards->liability($currency);
        foreach ($figures as $key => $value) {
            if (str_ends_with($key, '_minor')) {
                $figures[substr($key, 0, -6)] = $value === null ? null : $this->signed->format($value);
            }
        }

        return $this->json($figures);
    }

    /** {code}: customer service spends a gift card on an order (for example a phone order). */
    #[Route('/orders/{id<\d+>}/gift-card', name: 'gift_card_redeem', methods: ['POST'])]
    #[IsGranted('ROLE_CUSTOMER_SERVICE')]
    public function redeem(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $order = $this->orders->find($id) ?? throw EcommerceRefused::notFound('Online order not found.');
            $result = $this->payments->redeemGiftCard($order, $this->body($request)['code'] ?? null, $this->actor());

            return ['paid' => $this->money->formatMinor($result['amount_minor']), 'due' => $this->money->formatMinor($result['due_minor']), 'card_balance' => $this->money->formatMinor($result['balance_minor']), 'payment_status' => $order->getPaymentStatus()];
        }, Response::HTTP_CREATED);
    }

    /** @return array<string, mixed> */
    private function view(GiftCard $card): array
    {
        return [
            'id' => $card->getId(), 'last4' => $card->getLastFour(), 'currency' => $card->getCurrency(),
            'value' => $this->money->formatMinor($card->getInitialMinor()), 'balance' => $this->money->formatMinor($card->getBalanceMinor()),
            'status' => $card->getStatus(), 'origin' => $card->getOrigin(), 'reference' => $card->getReference(),
            'order_id' => $card->getOrder()?->getId(), 'external_order_id' => $card->getOrder()?->getExternalOrderId(),
            'expires_on' => $card->getExpiresOn()?->format('Y-m-d'), 'created_by' => $card->getCreatedBy(), 'created_at' => $card->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(GiftCard $card): array
    {
        $signed = $this->signed;

        return $this->view($card) + ['transactions' => array_map(static fn (GiftCardTransaction $transaction): array => [
            'id' => $transaction->getId(), 'type' => $transaction->getType(), 'amount' => $signed->format($transaction->getAmountMinor()),
            'balance_after' => $signed->format($transaction->getBalanceAfterMinor()), 'note' => $transaction->getNote(), 'actor' => $transaction->getActor(),
            'order_id' => $transaction->getPayment()?->getOrder()->getId(), 'created_at' => $transaction->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ], $this->transactions->findBy(['card' => $card], ['id' => 'ASC']))];
    }

    private function card(int $id): GiftCard
    {
        return $this->cards->find($id) ?? throw EcommerceRefused::notFound('Gift card not found.');
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $day = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $day === false ? throw EcommerceRefused::invalid('Give the date as YYYY-MM-DD.') : $day;
    }

    /** @param callable(): array<mixed> $operation */
    private function respond(callable $operation, int $status = Response::HTTP_OK): JsonResponse
    {
        try {
            return $this->json($operation(), $status);
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true);

        return is_array($body) ? $body : throw EcommerceRefused::invalid('Send a JSON object.');
    }

    private function actor(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : 'unknown';
    }
}
