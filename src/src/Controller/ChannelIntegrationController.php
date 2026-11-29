<?php

namespace App\Controller;

use App\Entity\ChannelApiKey;
use App\Entity\ChannelSyncLog;
use App\Entity\OutboxMessage;
use App\Entity\SalesChannel;
use App\Entity\WebhookEndpoint;
use App\Repository\ChannelApiKeyRepository;
use App\Repository\ChannelSyncLogRepository;
use App\Repository\OutboxMessageRepository;
use App\Repository\SalesChannelRepository;
use App\Repository\WebhookEndpointRepository;
use App\Service\Ecommerce\EcommerceEvents;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * How a channel talks to the outside (module ecommerce, e-commerce managers): storefront API keys, the connector
 * signing secret, webhook endpoints, allowed browser origins, the sync log and the outbox. Secrets and keys are shown
 * once when created and stored only hashed or encrypted.
 */
#[Route('/api/ecommerce/channels/{id<\d+>}', name: 'api_ecommerce_integration_')]
#[IsGranted('ROLE_CUSTOMER_SERVICE')]
#[IsGranted('ROLE_ECOMMERCE_MANAGER')]
final class ChannelIntegrationController extends AbstractController
{
    public function __construct(
        private readonly SalesChannelRepository $channels,
        private readonly ChannelApiKeyRepository $keys,
        private readonly WebhookEndpointRepository $endpoints,
        private readonly OutboxMessageRepository $outbox,
        private readonly ChannelSyncLogRepository $syncLog,
        private readonly EcommerceEvents $events,
        private readonly SecretBox $secrets,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    #[Route('/integration', name: 'show', methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->overview($this->channel($id)));
    }

    #[Route('/api-keys', name: 'keys_create', methods: ['POST'])]
    public function createKey(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $channel = $this->channel($id);
            $label = (string) ($this->body($request)['label'] ?? '');
            [$key, $plain] = EcommerceRefused::guard(static fn (): array => ChannelApiKey::issue($channel, $label));
            $this->entityManager->persist($key);
            $this->entityManager->flush();
            $this->auditLogger->info('Storefront API key created.', ['channel' => $channel->getCode(), 'key_prefix' => $key->getPrefix(), 'actor' => $this->getUser()?->getUserIdentifier()]);

            return ['key' => $plain, 'note' => 'Copy the key now; it is not shown again.'] + $this->overview($channel);
        }, Response::HTTP_CREATED);
    }

    #[Route('/api-keys/{key<\d+>}', name: 'keys_revoke', methods: ['DELETE'])]
    public function revokeKey(int $id, int $key): JsonResponse
    {
        return $this->respond(function () use ($id, $key): array {
            $channel = $this->channel($id);
            $found = $this->keys->find($key);
            if ($found === null || $found->getChannel() !== $channel) {
                throw EcommerceRefused::notFound('API key not found.');
            }
            $found->revoke();
            $this->entityManager->flush();
            $this->auditLogger->info('Storefront API key revoked.', ['channel' => $channel->getCode(), 'key_prefix' => $found->getPrefix(), 'actor' => $this->getUser()?->getUserIdentifier()]);

            return $this->overview($channel);
        });
    }

    /** A new connector signing secret; the previous one stops working at once. */
    #[Route('/connector-secret', name: 'connector_secret', methods: ['POST'])]
    public function connectorSecret(int $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $channel = $this->channel($id);
            $plain = SecretBox::generate('cs_');
            $channel->setConnectorSecret($this->secrets->seal($plain), $plain);
            $this->entityManager->flush();
            $this->auditLogger->info('Connector secret rotated.', ['channel' => $channel->getCode(), 'actor' => $this->getUser()?->getUserIdentifier()]);

            return ['secret' => $plain, 'note' => 'Copy the secret now; it is not shown again.'] + $this->overview($channel);
        }, Response::HTTP_CREATED);
    }

    #[Route('/origins', name: 'origins', methods: ['PUT'])]
    public function origins(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $channel = $this->channel($id);
            $origins = $this->body($request)['origins'] ?? null;
            EcommerceRefused::guard(static fn (): SalesChannel => $channel->allowOrigins(is_array($origins) ? array_values($origins) : []));
            $this->entityManager->flush();

            return $this->overview($channel);
        });
    }

    #[Route('/endpoints', name: 'endpoints_create', methods: ['POST'])]
    public function createEndpoint(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $channel = $this->channel($id);
            $body = $this->body($request);
            $plain = SecretBox::generate('whsec_');
            $endpoint = EcommerceRefused::guard(fn (): WebhookEndpoint => new WebhookEndpoint($channel, (string) ($body['url'] ?? ''), is_array($body['events'] ?? null) ? array_values($body['events']) : [], $this->secrets->seal($plain), $plain));
            $this->entityManager->persist($endpoint);
            $this->entityManager->flush();

            return ['secret' => $plain, 'note' => 'Copy the signing secret now; it is not shown again.'] + $this->overview($channel);
        }, Response::HTTP_CREATED);
    }

    #[Route('/endpoints/{endpoint<\d+>}', name: 'endpoints_update', methods: ['PUT'])]
    public function updateEndpoint(int $id, int $endpoint, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $endpoint, $request): array {
            $channel = $this->channel($id);
            $found = $this->endpoint($channel, $endpoint);
            $body = $this->body($request);
            EcommerceRefused::guard(static fn (): WebhookEndpoint => $found->configure((string) ($body['url'] ?? ''), is_array($body['events'] ?? null) ? array_values($body['events']) : [], ($body['active'] ?? true) === true));
            $this->entityManager->flush();

            return $this->overview($channel);
        });
    }

    #[Route('/endpoints/{endpoint<\d+>}/secret', name: 'endpoints_rotate', methods: ['POST'])]
    public function rotateEndpoint(int $id, int $endpoint): JsonResponse
    {
        return $this->respond(function () use ($id, $endpoint): array {
            $channel = $this->channel($id);
            $plain = SecretBox::generate('whsec_');
            $this->endpoint($channel, $endpoint)->rotate($this->secrets->seal($plain), $plain);
            $this->entityManager->flush();

            return ['secret' => $plain, 'note' => 'Copy the signing secret now; it is not shown again.'] + $this->overview($channel);
        }, Response::HTTP_CREATED);
    }

    #[Route('/endpoints/{endpoint<\d+>}', name: 'endpoints_delete', methods: ['DELETE'])]
    public function deleteEndpoint(int $id, int $endpoint): Response
    {
        try {
            $this->entityManager->remove($this->endpoint($this->channel($id), $endpoint));
            $this->entityManager->flush();
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Queues the channel's full stock and prices for its endpoints (a resynchronization). */
    #[Route('/sync', name: 'sync', methods: ['POST'])]
    public function sync(int $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $channel = $this->channel($id);
            $queued = $this->events->fullSync($channel);
            $this->entityManager->flush();

            return ['queued' => $queued] + $this->overview($channel);
        });
    }

    #[Route('/sync-log', name: 'sync_log', methods: ['GET'])]
    public function log(int $id): JsonResponse
    {
        return $this->respond(fn (): array => array_map(static fn (ChannelSyncLog $entry): array => [
            'id' => $entry->getId(), 'direction' => $entry->getDirection(), 'kind' => $entry->getKind(), 'status' => $entry->getStatus(), 'message' => $entry->getMessage(), 'reference' => $entry->getReference(), 'created_at' => $entry->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ], $this->syncLog->findBy(['channel' => $this->channel($id)], ['id' => 'DESC'], 200)));
    }

    #[Route('/outbox', name: 'outbox', methods: ['GET'])]
    public function outbox(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $endpoints = $this->endpoints->findBy(['channel' => $this->channel($id)]);
            $criteria = ['endpoint' => $endpoints];
            if (is_string($status = $request->query->get('status')) && in_array($status, ['pending', 'failed', 'dead', 'delivered'], true)) {
                $criteria['status'] = $status;
            }

            return $endpoints === [] ? [] : array_map(static fn (OutboxMessage $message): array => [
                'id' => $message->getId(), 'delivery_id' => $message->getDeliveryId(), 'endpoint_id' => $message->getEndpoint()?->getId(), 'event' => $message->getEvent(), 'status' => $message->getStatus(),
                'attempts' => $message->getAttempts(), 'next_attempt_at' => $message->getNextAttemptAt()->format(\DateTimeInterface::ATOM), 'last_status_code' => $message->getLastStatusCode(), 'last_error' => $message->getLastError(),
                'created_at' => $message->getCreatedAt()->format(\DateTimeInterface::ATOM), 'delivered_at' => $message->getDeliveredAt()?->format(\DateTimeInterface::ATOM),
            ], $this->outbox->findBy($criteria, ['id' => 'DESC'], 200));
        });
    }

    #[Route('/outbox/{message<\d+>}/retry', name: 'outbox_retry', methods: ['POST'])]
    public function retry(int $id, int $message): JsonResponse
    {
        return $this->respond(function () use ($id, $message): array {
            $found = $this->outbox->find($message);
            if ($found === null || $found->getEndpoint()?->getChannel() !== $this->channel($id)) {
                throw EcommerceRefused::notFound('Message not found.');
            }
            EcommerceRefused::guard(static fn () => $found->retry(new \DateTimeImmutable()));
            $this->entityManager->flush();

            return ['id' => $found->getId(), 'status' => $found->getStatus()];
        });
    }

    /** @return array<string, mixed> */
    private function overview(SalesChannel $channel): array
    {
        return [
            'channel_id' => $channel->getId(), 'allowed_origins' => $channel->getAllowedOrigins(),
            'connector_secret_hint' => $channel->getConnectorSecretHint(), 'connector_url' => '/api/connectors/'.$channel->getCode().'/orders',
            'api_keys' => array_map(static fn (ChannelApiKey $key): array => ['id' => $key->getId(), 'label' => $key->getLabel(), 'prefix' => $key->getPrefix(), 'created_at' => $key->getCreatedAt()->format(\DateTimeInterface::ATOM), 'last_used_at' => $key->getLastUsedAt()?->format(\DateTimeInterface::ATOM), 'revoked_at' => $key->getRevokedAt()?->format(\DateTimeInterface::ATOM)], $this->keys->findBy(['channel' => $channel], ['id' => 'ASC'])),
            'endpoints' => array_map(static fn (WebhookEndpoint $endpoint): array => ['id' => $endpoint->getId(), 'url' => $endpoint->getUrl(), 'events' => $endpoint->getEvents(), 'active' => $endpoint->isActive(), 'secret_hint' => $endpoint->getSecretHint()], $this->endpoints->findBy(['channel' => $channel], ['id' => 'ASC'])),
            'events' => WebhookEndpoint::EVENTS,
        ];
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

    private function channel(int $id): SalesChannel
    {
        return $this->channels->find($id) ?? throw EcommerceRefused::notFound('Sales channel not found.');
    }

    private function endpoint(SalesChannel $channel, int $id): WebhookEndpoint
    {
        $endpoint = $this->endpoints->find($id);
        if ($endpoint === null || $endpoint->getChannel() !== $channel) {
            throw EcommerceRefused::notFound('Webhook endpoint not found.');
        }

        return $endpoint;
    }
}
