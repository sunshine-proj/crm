<?php

namespace App\Service\Ecommerce;

use App\Entity\ChannelSyncLog;
use App\Entity\OutboxMessage;
use App\Repository\OutboxMessageRepository;
use App\Service\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Delivers due outbox messages: a signed JSON POST per message (X-Crm-Event, X-Crm-Delivery, X-Crm-Signature with
 * "t=<unix time>,v1=<HMAC-SHA256 of 'time.body'>"), 2xx counts as delivered, anything else is retried with backoff
 * until the message is dead. No redirects are followed. Every attempt is written to the channel's sync log.
 */
final class WebhookDispatcher
{
    public function __construct(
        private readonly OutboxMessageRepository $messages,
        private readonly HttpClientInterface $httpClient,
        private readonly SecretBox $secrets,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array{delivered: int, failed: int, dead: int} */
    public function run(\DateTimeImmutable $now, int $limit = 100): array
    {
        $result = ['delivered' => 0, 'failed' => 0, 'dead' => 0];
        foreach ($this->messages->findDue($now, $limit) as $message) {
            $this->deliver($message, $now);
            $result[$message->getStatus() === 'delivered' ? 'delivered' : ($message->getStatus() === 'dead' ? 'dead' : 'failed')]++;
            $this->entityManager->flush();
        }

        return $result;
    }

    private function deliver(OutboxMessage $message, \DateTimeImmutable $now): void
    {
        $endpoint = $message->getEndpoint();
        $body = json_encode($message->getPayload() + ['delivery_id' => $message->getDeliveryId()], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $status = null;
        try {
            $signature = SecretBox::sign($this->secrets->open($message->getSealedSecret()), $now->getTimestamp(), $body);
            $response = $this->httpClient->request('POST', $message->getUrl(), [
                'body' => $body, 'timeout' => 10, 'max_redirects' => 0,
                'headers' => ['Content-Type' => 'application/json', 'User-Agent' => 'crm-webhooks/1', 'X-Crm-Event' => $message->getEvent(), 'X-Crm-Delivery' => $message->getDeliveryId(), 'X-Crm-Signature' => $signature],
            ]);
            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                $message->delivered($status, $now);
            } else {
                $message->failed($status, sprintf('The endpoint answered HTTP %d.', $status), $now);
            }
        } catch (TransportExceptionInterface $exception) {
            $message->failed(null, 'Not reachable: '.$exception->getMessage(), $now);
        } catch (\RuntimeException $exception) {
            $message->failed(null, $exception->getMessage(), $now);
        }
        if ($endpoint === null) {
            // Partner messages keep their result on the message itself.
            return;
        }
        $this->entityManager->persist(new ChannelSyncLog(
            $endpoint->getChannel(), 'out', $message->getEvent(), $message->getStatus() === 'delivered' ? 'ok' : 'failed',
            $message->getStatus() === 'delivered' ? sprintf('Delivered to %s (HTTP %d).', parse_url($endpoint->getUrl(), PHP_URL_HOST), $status) : sprintf('Attempt %d of %d: %s', $message->getAttempts(), OutboxMessage::MAX_ATTEMPTS, $message->getLastError()),
            $message->getDeliveryId(),
        ));
    }
}
