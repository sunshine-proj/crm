<?php

namespace App\Controller;

use App\Entity\ChannelSyncLog;
use App\Entity\SalesChannel;
use App\Repository\OnlineOrderRepository;
use App\Repository\SalesChannelRepository;
use App\Service\Ecommerce\EcommercePresenter;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The generic connector (module ecommerce, no user session): a shop platform posts its orders and cancellations to
 * the channel, signed with the channel's connector secret (X-Crm-Signature: t=<unix time>,v1=<HMAC-SHA256 of
 * "time.body">, at most five minutes old, compared in constant time). Imports are idempotent by the platform's order
 * id. Every call, accepted or refused, is written to the channel's sync log.
 */
#[Route('/api/connectors/{code}', name: 'api_connectors_', requirements: ['code' => '[A-Za-z0-9_-]{1,32}'])]
final class ConnectorController extends AbstractController
{
    private const MAX_BODY = 1048576;

    public function __construct(
        private readonly SalesChannelRepository $channels,
        private readonly OnlineOrderRepository $orders,
        private readonly OnlineOrderService $service,
        private readonly \App\Service\Returns\ReturnService $returnService,
        private readonly EcommercePresenter $presenter,
        private readonly SecretBox $secrets,
        private readonly EntityManagerInterface $entityManager,
        private readonly \Doctrine\Persistence\ManagerRegistry $registry,
        #[Autowire(service: 'limiter.connector')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/orders', name: 'orders', methods: ['POST'])]
    public function orders(string $code, Request $request): JsonResponse
    {
        return $this->signed($code, $request, 'order_import', function (SalesChannel $channel, array $body): JsonResponse {
            $result = $this->service->import($channel, $body, 'connector:'.$channel->getCode());
            $order = $result['order'];

            return $this->json(['id' => $order->getId(), 'external_order_id' => $order->getExternalOrderId(), 'order_number' => $order->getSalesOrder()->getDocumentNumber(), 'status' => $order->getStatus(), 'payment_status' => $order->getPaymentStatus(), 'total' => $this->presenter->order($order)['total'], 'duplicate' => !$result['created']], $result['created'] ? Response::HTTP_CREATED : Response::HTTP_OK);
        });
    }

    /** The platform cancelled the order: {"external_order_id", "reason"}. */
    #[Route('/cancellations', name: 'cancellations', methods: ['POST'])]
    public function cancel(string $code, Request $request): JsonResponse
    {
        return $this->signed($code, $request, 'order_cancel', function (SalesChannel $channel, array $body): JsonResponse {
            $order = $this->orders->findOneBy(['channel' => $channel, 'externalOrderId' => is_string($body['external_order_id'] ?? null) ? trim($body['external_order_id']) : '']) ?? throw EcommerceRefused::notFound('No order with this external order id on the channel.');
            if ($order->isCancelled()) {
                return $this->json(['id' => $order->getId(), 'status' => 'cancelled', 'duplicate' => true]);
            }
            $this->service->cancel($order, $body['reason'] ?? 'Cancelled on the channel.', 'connector:'.$channel->getCode());

            return $this->json(['id' => $order->getId(), 'status' => $order->getStatus(), 'duplicate' => false]);
        });
    }

    /** The customer asked the platform to return items: {external_order_id, reason, note, resolution, lines: [{sku, quantity}]}. */
    #[Route('/returns', name: 'returns', methods: ['POST'])]
    public function returns(string $code, Request $request): JsonResponse
    {
        return $this->signed($code, $request, 'return_request', function (SalesChannel $channel, array $body): JsonResponse {
            $order = $this->orders->findOneBy(['channel' => $channel, 'externalOrderId' => is_string($body['external_order_id'] ?? null) ? trim($body['external_order_id']) : '']) ?? throw EcommerceRefused::notFound('No order with this external order id on the channel.');
            $return = $this->returnService->request($order, $body, 'connector:'.$channel->getCode(), false);

            return $this->json(['id' => $return->getId(), 'number' => $return->getNumber(), 'status' => $return->getStatus(), 'window_ends_on' => $return->getWindowEndsOn()->format('Y-m-d')], Response::HTTP_CREATED);
        });
    }

    /** @param callable(SalesChannel, array<string, mixed>): JsonResponse $handle */
    private function signed(string $code, Request $request, string $kind, callable $handle): JsonResponse
    {
        $channel = $this->channels->findOneBy(['code' => strtoupper($code)]);
        // Unknown channels and channels without a secret look the same from outside.
        if ($channel === null || $channel->getConnectorSecret() === null) {
            return $this->json(['error' => 'Signature check failed.'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->limiter->create('channel-'.$channel->getId())->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many requests; slow down.'], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '60']);
        }
        $content = $request->getContent();
        if (strlen($content) > self::MAX_BODY) {
            return $this->refuse($channel, $kind, 'The body is larger than 1 MB.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        try {
            $secret = $this->secrets->open((string) $channel->getConnectorSecret());
        } catch (\RuntimeException $exception) {
            return $this->refuse($channel, $kind, $exception->getMessage(), Response::HTTP_UNAUTHORIZED);
        }
        if (!SecretBox::verify($secret, $request->headers->get('X-Crm-Signature'), $content, time())) {
            return $this->refuse($channel, $kind, 'Signature check failed.', Response::HTTP_UNAUTHORIZED);
        }
        $body = json_decode($content, true);
        if (!is_array($body)) {
            return $this->refuse($channel, $kind, 'The body is not a JSON object.', Response::HTTP_BAD_REQUEST);
        }
        try {
            $response = $handle($channel, $body);
        } catch (EcommerceRefused $refused) {
            return $this->refuse($channel, $kind, $refused->getMessage(), $refused->getStatus(), is_string($body['external_order_id'] ?? null) ? $body['external_order_id'] : null);
        }
        $this->entityManager->persist(new ChannelSyncLog($channel, 'in', $kind, 'ok', sprintf('Accepted (HTTP %d).', $response->getStatusCode()), is_string($body['external_order_id'] ?? null) ? $body['external_order_id'] : null));
        $this->entityManager->flush();

        return $response;
    }

    private function refuse(SalesChannel $channel, string $kind, string $message, int $status, ?string $reference = null): JsonResponse
    {
        $entityManager = $this->entityManager;
        if (!$entityManager->isOpen()) {
            // A refusal inside the import transaction closed the entity manager; log with a fresh one.
            $entityManager = $this->registry->resetManager();
            $channel = $entityManager->getReference(SalesChannel::class, $channel->getId());
        }
        $entityManager->persist(new ChannelSyncLog($channel, 'in', $kind, 'refused', $message, $reference));
        $entityManager->flush();

        return $this->json(['error' => $message], $status);
    }
}
