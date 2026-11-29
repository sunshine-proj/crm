<?php

namespace App\Service\Customer;

use App\Entity\ConsentRecord;
use App\Entity\Customer;
use App\Entity\CustomerAddress;
use App\Entity\OnlineOrder;
use App\Entity\PostalAddress;
use App\Repository\ClientRepository;
use App\Repository\ConsentRecordRepository;
use App\Repository\CustomerAddressRepository;
use App\Repository\CustomerRepository;
use App\Repository\OnlineOrderRepository;
use App\Service\Ecommerce\EcommerceRefused;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Online customers: guests matched by email, B2B accounts linked to a business client, addresses, marketing consent
 * with its history, and the privacy rights: a full export of what is held, and erasure that anonymizes the person
 * while keeping the orders and invoices the law requires. Audit entries name customers by id only.
 */
final class CustomerService
{
    public const MAX_ADDRESSES = 20;

    public function __construct(
        private readonly CustomerRepository $customers,
        private readonly CustomerAddressRepository $addresses,
        private readonly ConsentRecordRepository $consents,
        private readonly OnlineOrderRepository $orders,
        private readonly ClientRepository $clients,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /**
     * The customer an online order belongs to: found by email, or created as a guest. A consent given with the order
     * is recorded; the name and phone of an existing customer are kept (the order carries what was given).
     *
     * @param array<string, mixed> $input name, email, phone, marketing_consent
     */
    public function forOrder(array $input, string $source, string $actor): Customer
    {
        $email = Customer::normalizeEmail(is_string($input['email'] ?? null) ? $input['email'] : '');
        $customer = $email === '' ? null : $this->customers->findOneBy(['email' => $email]);
        if ($customer === null) {
            $customer = EcommerceRefused::guard(static fn (): Customer => new Customer(is_string($input['name'] ?? null) ? $input['name'] : '', $email));
            if (is_string($input['phone'] ?? null) && trim($input['phone']) !== '') {
                EcommerceRefused::guard(static fn (): Customer => $customer->rename($customer->getName(), $customer->getEmail(), $input['phone']));
            }
            $this->entityManager->persist($customer);
        }
        if (is_bool($input['marketing_consent'] ?? null) && $input['marketing_consent'] !== $customer->hasMarketingConsent()) {
            $this->recordConsent($customer, $input['marketing_consent'], $source, $actor);
        }

        return $customer;
    }

    /** @param array<string, mixed> $input name, email, phone, client_id, marketing_consent */
    public function save(?Customer $customer, array $input, string $actor): Customer
    {
        [$name, $email, $phone] = [is_string($input['name'] ?? null) ? $input['name'] : '', is_string($input['email'] ?? null) ? $input['email'] : '', is_string($input['phone'] ?? null) ? $input['phone'] : null];
        $client = null;
        if (($input['client_id'] ?? null) !== null) {
            $client = is_int($input['client_id']) ? $this->clients->find($input['client_id']) : null;
            if ($client === null) {
                throw EcommerceRefused::invalid('The business client does not exist.');
            }
        }

        return $this->entityManager->wrapInTransaction(function () use ($customer, $name, $email, $phone, $client, $input, $actor): Customer {
            if ($customer === null) {
                $customer = EcommerceRefused::guard(static fn (): Customer => new Customer($name, $email));
                $this->entityManager->persist($customer);
            }
            EcommerceRefused::guard(static fn (): Customer => $customer->rename($name, $email, $phone)->linkTo($client));
            if (is_bool($input['marketing_consent'] ?? null) && $input['marketing_consent'] !== $customer->hasMarketingConsent()) {
                $this->recordConsent($customer, $input['marketing_consent'], 'customer_service', $actor);
            }
            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                throw new EcommerceRefused('Another customer already uses this email address.');
            }

            return $customer;
        });
    }

    public function recordConsent(Customer $customer, bool $granted, string $source, string $actor): ConsentRecord
    {
        $now = new \DateTimeImmutable();
        $record = EcommerceRefused::guard(static fn (): ConsentRecord => new ConsentRecord($customer, $granted, $source, $actor, $now));
        EcommerceRefused::guard(static fn (): Customer => $customer->decideConsent($granted, $source, $now));
        $this->entityManager->persist($record);

        return $record;
    }

    public function decideConsent(Customer $customer, mixed $granted, mixed $source, string $actor): Customer
    {
        if (!is_bool($granted)) {
            throw EcommerceRefused::invalid('Say whether marketing consent is granted (true) or withdrawn (false).');
        }
        $this->recordConsent($customer, $granted, is_string($source) ? $source : 'customer_service', $actor);
        $this->entityManager->flush();

        return $customer;
    }

    /** @param array<string, mixed> $input kind, is_default and the address fields */
    public function saveAddress(Customer $customer, ?CustomerAddress $address, array $input): CustomerAddress
    {
        if ($customer->isErased()) {
            throw new EcommerceRefused('This customer\'s data was erased.');
        }
        $postal = EcommerceRefused::guard(static fn (): PostalAddress => PostalAddress::fromArray($input));
        if ($address === null) {
            if ($this->addresses->count(['customer' => $customer]) >= self::MAX_ADDRESSES) {
                throw new EcommerceRefused(sprintf('A customer has at most %d addresses.', self::MAX_ADDRESSES));
            }
            $address = EcommerceRefused::guard(static fn (): CustomerAddress => new CustomerAddress($customer, $postal, is_string($input['kind'] ?? null) ? $input['kind'] : ''));
            $this->entityManager->persist($address);
        } else {
            $address->change($postal);
        }
        if (($input['is_default'] ?? false) === true) {
            foreach ($this->addresses->findBy(['customer' => $customer, 'kind' => $address->getKind()]) as $other) {
                $other->setDefault(false);
            }
            $address->setDefault(true);
        }
        $this->entityManager->flush();

        return $address;
    }

    public function removeAddress(CustomerAddress $address): void
    {
        $this->entityManager->remove($address);
        $this->entityManager->flush();
    }

    /**
     * Everything held about the customer (right of access and portability): the record, addresses, consent history
     * and the online orders with their lines.
     *
     * @return array<string, mixed>
     */
    public function export(Customer $customer, string $actor): array
    {
        $this->auditLogger->info('Customer data exported.', ['customer_id' => $customer->getId(), 'actor' => $actor]);

        return [
            'exported_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'customer' => [
                'id' => $customer->getId(), 'name' => $customer->getName(), 'email' => $customer->getEmail(), 'phone' => $customer->getPhone(),
                'business_client' => $customer->getClient()?->getTitle(), 'has_account' => !$customer->isGuest(),
                'marketing_consent' => $customer->hasMarketingConsent(), 'created_at' => $customer->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'erased_at' => $customer->getErasedAt()?->format(\DateTimeInterface::ATOM),
            ],
            'addresses' => array_map(static fn (CustomerAddress $address): array => ['kind' => $address->getKind(), 'default' => $address->isDefault()] + $address->address()->toArray(), $this->addresses->findBy(['customer' => $customer], ['id' => 'ASC'])),
            'consent_history' => array_map(static fn (ConsentRecord $record): array => ['purpose' => $record->getPurpose(), 'granted' => $record->isGranted(), 'source' => $record->getSource(), 'recorded_at' => $record->getRecordedAt()->format(\DateTimeInterface::ATOM)], $this->consents->findBy(['customer' => $customer], ['id' => 'ASC'])),
            'orders' => array_map(static fn (OnlineOrder $order): array => [
                'channel' => $order->getChannel()->getName(), 'order_id' => $order->getExternalOrderId(), 'placed_at' => $order->getPlacedAt()->format(\DateTimeInterface::ATOM),
                'name' => $order->getCustomerName(), 'email' => $order->getCustomerEmail(), 'shipping_address' => $order->getShippingAddress(),
                'billing_address' => $order->getBillingAddressData()?->toArray(), 'currency' => $order->getCurrency(), 'total_minor' => $order->getTotalMinor(),
                'lines' => array_map(static fn (array $line): array => ['sku' => $line['sku'], 'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price_minor']], $order->getSalesOrder()->getItems()),
            ], $this->orders->findBy(['customer' => $customer], ['placedAt' => 'ASC', 'id' => 'ASC'])),
        ];
    }

    /**
     * Right to erasure: the customer, their addresses and the personal details on their orders are replaced. Orders,
     * lines, amounts, invoices and the consent history (as proof) stay. Refused while an order is still being handled.
     */
    public function erase(Customer $customer, mixed $reason, string $actor): Customer
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw EcommerceRefused::invalid('Give the reference of the erasure request (for example its ticket number) in up to 500 characters.');
        }
        if ($customer->isErased()) {
            throw new EcommerceRefused('This customer\'s data was already erased.');
        }
        $orders = $this->orders->findBy(['customer' => $customer]);
        foreach ($orders as $order) {
            if (!$order->isCancelled() && $order->getDeliveredAt() === null && in_array($order->getSalesOrder()->getStatus(), ['open', 'partially_shipped'], true)) {
                throw new EcommerceRefused(sprintf('Order %s is still being handled; finish or cancel it before erasing the customer.', $order->getExternalOrderId()));
            }
        }
        $this->entityManager->wrapInTransaction(function () use ($customer, $orders, $actor, $reason): void {
            $now = new \DateTimeImmutable();
            foreach ($this->addresses->findBy(['customer' => $customer]) as $address) {
                $this->entityManager->remove($address);
            }
            if ($customer->hasMarketingConsent()) {
                $this->entityManager->persist(new ConsentRecord($customer, false, 'erasure', $actor, $now));
            }
            $customer->erase($now, $reason);
            foreach ($orders as $order) {
                $order->anonymize();
            }
            $this->entityManager->flush();
        });
        // The reference may name the person, so it stays on the record and out of the log.
        $this->auditLogger->notice('Customer data erased.', ['customer_id' => $customer->getId(), 'orders' => count($orders), 'actor' => $actor]);

        return $customer;
    }
}
