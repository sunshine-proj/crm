<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Entity\CustomerAddress;
use App\Entity\User;
use App\Repository\ConsentRecordRepository;
use App\Repository\CustomerAddressRepository;
use App\Repository\CustomerRepository;
use App\Repository\OnlineOrderRepository;
use App\Service\Customer\CustomerService;
use App\Service\Ecommerce\EcommerceRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Online customers (module ecommerce): customer service looks them up, keeps their details, addresses and marketing
 * consent, and exports their data; erasure is for e-commerce managers.
 */
#[Route('/api/ecommerce/customers', name: 'api_ecommerce_customers_')]
#[IsGranted('ROLE_CUSTOMER_SERVICE')]
final class CustomerController extends AbstractController
{
    public function __construct(
        private readonly CustomerService $service,
        private readonly CustomerRepository $customers,
        private readonly CustomerAddressRepository $addresses,
        private readonly ConsentRecordRepository $consents,
        private readonly OnlineOrderRepository $orders,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return $this->json(array_map(fn (Customer $customer): array => $this->summary($customer), $this->customers->search((string) $request->query->get('q', ''))));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail($this->service->save(null, $this->body($request), $this->actor())), Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}', name: 'show', methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail($this->customer($id)));
    }

    #[Route('/{id<\d+>}', name: 'update', methods: ['PUT'])]
    public function update(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail(EcommerceRefused::guard(fn (): Customer => $this->service->save($this->customer($id), $this->body($request), $this->actor()))));
    }

    #[Route('/{id<\d+>}/consent', name: 'consent', methods: ['POST'])]
    public function consent(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $body = $this->body($request);

            return $this->detail(EcommerceRefused::guard(fn (): Customer => $this->service->decideConsent($this->customer($id), $body['granted'] ?? null, $body['source'] ?? 'customer_service', $this->actor())));
        });
    }

    #[Route('/{id<\d+>}/addresses', name: 'addresses_create', methods: ['POST'])]
    public function addAddress(int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $request): array {
            $customer = $this->customer($id);
            $this->service->saveAddress($customer, null, $this->body($request));

            return $this->detail($customer);
        }, Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}/addresses/{address<\d+>}', name: 'addresses_update', methods: ['PUT'])]
    public function updateAddress(int $id, int $address, Request $request): JsonResponse
    {
        return $this->respond(function () use ($id, $address, $request): array {
            $customer = $this->customer($id);
            $this->service->saveAddress($customer, $this->address($customer, $address), $this->body($request));

            return $this->detail($customer);
        });
    }

    #[Route('/{id<\d+>}/addresses/{address<\d+>}', name: 'addresses_delete', methods: ['DELETE'])]
    public function deleteAddress(int $id, int $address): Response
    {
        try {
            $customer = $this->customer($id);
            $this->service->removeAddress($this->address($customer, $address));
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Right of access: everything held about the customer, as a JSON download. */
    #[Route('/{id<\d+>}/export', name: 'export', methods: ['GET'])]
    public function export(int $id): Response
    {
        try {
            $customer = $this->customer($id);
        } catch (EcommerceRefused $refused) {
            return $this->json(['error' => $refused->getMessage()], $refused->getStatus());
        }
        $response = $this->json($this->service->export($customer, $this->actor()));
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="customer-%d.json"', $id));

        return $response;
    }

    #[Route('/{id<\d+>}/erase', name: 'erase', methods: ['POST'])]
    #[IsGranted('ROLE_ECOMMERCE_MANAGER')]
    public function erase(int $id, Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->detail($this->service->erase($this->customer($id), $this->body($request)['reference'] ?? null, $this->actor())));
    }

    /** @return array<string, mixed> */
    private function summary(Customer $customer): array
    {
        return [
            'id' => $customer->getId(), 'name' => $customer->getName(), 'email' => $customer->getEmail(), 'phone' => $customer->getPhone(),
            'type' => $customer->isBusiness() ? 'business' : 'consumer', 'client_id' => $customer->getClient()?->getId(), 'client_title' => $customer->getClient()?->getTitle(),
            'guest' => $customer->isGuest(), 'marketing_consent' => $customer->hasMarketingConsent(), 'erased_at' => $customer->getErasedAt()?->format(\DateTimeInterface::ATOM),
            'orders' => $this->orders->count(['customer' => $customer]),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Customer $customer): array
    {
        return $this->summary($customer) + [
            'consent_changed_at' => $customer->getConsentChangedAt()?->format(\DateTimeInterface::ATOM), 'consent_source' => $customer->getConsentSource(),
            'addresses' => array_map(static fn (CustomerAddress $address): array => ['id' => $address->getId(), 'kind' => $address->getKind(), 'is_default' => $address->isDefault()] + $address->address()->toArray(), $this->addresses->findBy(['customer' => $customer], ['kind' => 'ASC', 'id' => 'ASC'])),
            'consent_history' => array_map(static fn ($record): array => ['granted' => $record->isGranted(), 'source' => $record->getSource(), 'actor' => $record->getActor(), 'recorded_at' => $record->getRecordedAt()->format(\DateTimeInterface::ATOM)], $this->consents->findBy(['customer' => $customer], ['id' => 'DESC'], 50)),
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
        if (!is_array($body)) {
            throw EcommerceRefused::invalid('Send a JSON object.');
        }

        return $body;
    }

    private function customer(int $id): Customer
    {
        return $this->customers->find($id) ?? throw EcommerceRefused::notFound('Customer not found.');
    }

    private function address(Customer $customer, int $id): CustomerAddress
    {
        $address = $this->addresses->find($id);
        if ($address === null || $address->getCustomer() !== $customer) {
            throw EcommerceRefused::notFound('Address not found.');
        }

        return $address;
    }

    private function actor(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getUserIdentifier() : 'unknown';
    }
}
