<?php

namespace App\EventSubscriber;

use App\Repository\ChannelApiKeyRepository;
use App\Repository\SalesChannelRepository;
use App\Entity\ChannelApiKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Guards the public storefront API (/api/storefront/, no user session): CORS preflight for origins a channel allows,
 * the channel API key (X-Api-Key, stored hashed), a rate limit per key, and a 64 KB body limit. The resolved channel
 * is put on the request as `_storefront_channel`. Pictures are public and need no key.
 */
final class StorefrontRequestSubscriber implements EventSubscriberInterface
{
    public const CHANNEL_ATTRIBUTE = '_storefront_channel';
    private const PREFIX = '/api/storefront/';
    private const MAX_BODY = 65536;
    private const ALLOWED_HEADERS = 'Content-Type, X-Api-Key';

    public function __construct(
        private readonly ChannelApiKeyRepository $keys,
        private readonly SalesChannelRepository $channels,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'limiter.storefront')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Preflight before routing (the routes do not accept OPTIONS); the key check after the module switch.
            KernelEvents::REQUEST => [['onPreflight', 40], ['onRequest', 3]],
            KernelEvents::RESPONSE => ['onResponse', 0],
        ];
    }

    public function onPreflight(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->getMethod() !== 'OPTIONS' || !str_starts_with($request->getPathInfo(), self::PREFIX)) {
            return;
        }
        $origin = (string) $request->headers->get('Origin', '');
        $response = new Response(null, $this->originKnown($origin) ? Response::HTTP_NO_CONTENT : Response::HTTP_FORBIDDEN);
        if ($response->getStatusCode() === Response::HTTP_NO_CONTENT) {
            $response->headers->add(['Access-Control-Allow-Origin' => $origin, 'Access-Control-Allow-Methods' => 'GET, POST, PUT, OPTIONS', 'Access-Control-Allow-Headers' => self::ALLOWED_HEADERS, 'Access-Control-Max-Age' => '600', 'Vary' => 'Origin']);
        }
        $event->setResponse($response);
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !is_string($route) || !str_starts_with($route, 'api_storefront_') || $route === 'api_storefront_image') {
            return;
        }
        $plain = (string) $request->headers->get('X-Api-Key', '');
        $prefix = ChannelApiKey::prefixOf($plain);
        $key = $prefix === null ? null : $this->keys->findOneBy(['prefix' => $prefix]);
        if ($key === null || !$key->matches($plain) || !$key->getChannel()->isActive()) {
            $event->setResponse($this->cors($request, new JsonResponse(['error' => 'A valid storefront API key is required (X-Api-Key).'], Response::HTTP_UNAUTHORIZED), null));

            return;
        }
        $channel = $key->getChannel();
        if (!$this->limiter->create('key-'.$key->getId())->consume()->isAccepted()) {
            $event->setResponse($this->cors($request, new JsonResponse(['error' => 'Too many requests; slow down.'], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '60']), $channel->getAllowedOrigins()));

            return;
        }
        if (strlen($request->getContent()) > self::MAX_BODY) {
            $event->setResponse($this->cors($request, new JsonResponse(['error' => 'The body is larger than 64 KB.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE), $channel->getAllowedOrigins()));

            return;
        }
        $now = new \DateTimeImmutable();
        if ($key->getLastUsedAt() === null || $key->getLastUsedAt() < $now->modify('-5 minutes')) {
            $key->touch($now);
            $this->entityManager->flush();
        }
        $request->attributes->set(self::CHANNEL_ATTRIBUTE, $channel);
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->getMethod() === 'OPTIONS' || !str_starts_with($request->getPathInfo(), self::PREFIX)) {
            return;
        }
        $channel = $request->attributes->get(self::CHANNEL_ATTRIBUTE);
        $this->cors($request, $event->getResponse(), $channel instanceof \App\Entity\SalesChannel ? $channel->getAllowedOrigins() : null);
        $event->getResponse()->headers->set('X-Content-Type-Options', 'nosniff');
    }

    /** @param list<string>|null $origins null: any origin some channel allows (pictures, refusals before the key) */
    private function cors(Request $request, Response $response, ?array $origins): Response
    {
        $origin = strtolower(rtrim((string) $request->headers->get('Origin', ''), '/'));
        if ($origin !== '' && ($origins === null ? $this->originKnown($origin) : in_array($origin, $origins, true))) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Vary', 'Origin', false);
        }

        return $response;
    }

    private function originKnown(string $origin): bool
    {
        $origin = strtolower(rtrim($origin, '/'));
        if ($origin === '') {
            return false;
        }
        foreach ($this->channels->findBy(['active' => true]) as $channel) {
            if ($channel->allowsOrigin($origin)) {
                return true;
            }
        }

        return false;
    }
}
