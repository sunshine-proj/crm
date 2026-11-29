<?php

namespace App\Controller;

use App\Entity\SalesChannel;
use App\EventSubscriber\StorefrontRequestSubscriber;
use App\Service\Catalog\CatalogImageStorage;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\InvoiceMoney;
use App\Service\Storefront\StorefrontService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public storefront API (module ecommerce, no user session; StorefrontRequestSubscriber checks the channel API key,
 * CORS, rate and body limits): catalog reads with caching, carts priced on the server and checkout. Cart tokens are
 * secrets of the shopper's browser; responses never contain other customers' data.
 */
#[Route('/api/storefront', name: 'api_storefront_')]
final class StorefrontController extends AbstractController
{
    public function __construct(
        private readonly StorefrontService $storefront,
        private readonly CatalogImageStorage $storage,
        private readonly InvoiceMoney $money,
    ) {
    }

    #[Route('/catalog', name: 'catalog', methods: ['GET'])]
    public function catalog(Request $request): Response
    {
        return $this->cached($request, $this->storefront->catalog($this->channel($request)));
    }

    #[Route('/catalog/{code<[a-z0-9-]{1,64}>}', name: 'catalog_item', methods: ['GET'])]
    public function item(string $code, Request $request): Response
    {
        $item = $this->storefront->item($this->channel($request), $code);

        return $item === null ? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND) : $this->cached($request, $item);
    }

    #[Route('/images/{id<\d+>}/{hash<[a-f0-9]{16}>}', name: 'image', methods: ['GET'])]
    public function image(int $id, string $hash): Response
    {
        $image = $this->storefront->publicImage($id, $hash);
        if ($image === null) {
            return $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
        }
        $response = CatalogController::serve($this->storage->path($image->getStoredName()), $image);
        $response->setPublic();
        $response->setMaxAge(86400);
        $response->headers->addCacheControlDirective('immutable');

        return $response;
    }

    #[Route('/carts', name: 'carts_create', methods: ['POST'])]
    public function createCart(Request $request): JsonResponse
    {
        [$cart, $token] = $this->storefront->openCart($this->channel($request));

        return $this->json(['token' => $token] + $this->storefront->price($cart), Response::HTTP_CREATED);
    }

    #[Route('/carts/{token<[A-Za-z0-9_-]{43}>}', name: 'carts_show', methods: ['GET'])]
    public function showCart(string $token, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->storefront->price($this->storefront->cart($this->channel($request), $token)));
    }

    #[Route('/carts/{token<[A-Za-z0-9_-]{43}>}', name: 'carts_update', methods: ['PUT'])]
    public function updateCart(string $token, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->storefront->price($this->storefront->fill($this->storefront->cart($this->channel($request), $token), $this->body($request))));
    }

    #[Route('/carts/{token<[A-Za-z0-9_-]{43}>}/checkout', name: 'carts_checkout', methods: ['POST'])]
    public function checkout(string $token, Request $request): JsonResponse
    {
        return $this->respond(function () use ($token, $request): array {
            $body = $this->body($request);
            $cart = $this->storefront->cart($this->channel($request), $token);
            $first = $cart->getOrder() === null;
            $order = $this->storefront->checkout($cart, $body);
            $payment = $first ? $this->storefront->payment($order, $body['payment_method'] ?? null) : null;

            return [
                'order_number' => $order->getSalesOrder()->getDocumentNumber(), 'reference' => $order->getExternalOrderId(), 'status' => $order->getStatus(),
                'payment_status' => $order->getPaymentStatus(), 'currency' => $order->getCurrency(), 'total' => $this->money->formatMinor($order->getTotalMinor()),
                'tax' => $this->money->formatMinor((int) ($order->getTotals()['tax_minor'] ?? 0)),
                'due' => $this->money->formatMinor($order->isCancelled() ? 0 : $this->storefront->due($order)),
                'payment' => $payment,
            ];
        }, Response::HTTP_CREATED);
    }

    /** Spends a gift card on the checked-out cart's order: {code}. */
    #[Route('/carts/{token<[A-Za-z0-9_-]{43}>}/gift-card', name: 'carts_gift_card', methods: ['POST'])]
    public function giftCard(string $token, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->storefront->redeem($this->storefront->cart($this->channel($request), $token), $this->body($request)['code'] ?? null));
    }

    /** Starts paying what is left on the checked-out cart's order: {payment_method}. */
    #[Route('/carts/{token<[A-Za-z0-9_-]{43}>}/payment', name: 'carts_payment', methods: ['POST'])]
    public function payment(string $token, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->storefront->pay($this->storefront->cart($this->channel($request), $token), $this->body($request)['payment_method'] ?? null), Response::HTTP_CREATED);
    }

    /** The balance of a gift card: {code}. Rate limited like every storefront call. */
    #[Route('/gift-cards/balance', name: 'gift_card_balance', methods: ['POST'])]
    public function giftCardBalance(Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->storefront->giftCardBalance($this->body($request)['code'] ?? null));
    }

    /** @param array<mixed> $data */
    private function cached(Request $request, array $data): Response
    {
        $response = $this->json($data);
        $response->setPublic();
        $response->setMaxAge(60);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->setVary(['X-Api-Key', 'Origin']);
        $response->isNotModified($request);

        return $response;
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

    private function channel(Request $request): SalesChannel
    {
        $channel = $request->attributes->get(StorefrontRequestSubscriber::CHANNEL_ATTRIBUTE);

        return $channel instanceof SalesChannel ? $channel : throw new \LogicException('The storefront subscriber did not resolve the channel.');
    }
}
