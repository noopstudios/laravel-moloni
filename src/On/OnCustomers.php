<?php

namespace Noop\Moloni\On;

use Carbon\CarbonInterface;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\ResolvedCustomer;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\On\Data\Customer;
use Noop\Moloni\On\Data\CustomerInput;
use Noop\Moloni\Support\CustomerNumber;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Vat;

/**
 * Finds or creates the Moloni ON customer of a document: by VAT number, else by the customer number
 * built from the application's key, keeping the name and address up to date.
 *
 * Moloni ON stores a final consumer without a VAT number, so those are only ever found by number.
 */
class OnCustomers
{
    /**
     * The customer of documents without any billing data. Moloni ON has no agreed number for one,
     * as classic has 9999, so the package creates its own.
     */
    private const GENERIC_NUMBER = 'CONSUMIDOR-FINAL';

    private const GENERIC_NAME = 'Consumidor final';

    private const UNKNOWN = 'Desconhecido';

    public function __construct(private readonly OnClient $client, private readonly OnCatalog $catalog) {}

    public function resolve(CustomerData $customer): ResolvedCustomer
    {
        $vat = Vat::isFinalConsumer($customer->vat) ? null : Vat::normalize($customer->vat);

        if (self::isGeneric($customer)) {
            return $this->resolved($this->find(null, self::GENERIC_NUMBER))
                ?? $this->create(new CustomerInput(self::GENERIC_NUMBER, self::GENERIC_NAME, $this->catalog->countryId('PT'), $this->catalog->languageIdFor('PT')));
        }

        $number = self::numberOf($customer);
        $found = $this->find($vat, $number);

        if ($found === null) {
            $country = $customer->country ?? 'PT';

            return $this->create(new CustomerInput(
                number: $number,
                name: self::text($customer->name) ?? self::UNKNOWN,
                countryId: $this->catalog->countryId($country),
                languageId: $this->catalog->languageIdFor($country),
                vat: $vat,
                email: self::text($customer->email),
                address: self::text($customer->address),
                zipCode: self::text($customer->postalCode),
                city: self::text($customer->city),
            ));
        }

        if ($this->mayUpdate($found, $number)) {
            $this->update($found, $customer);
        }

        return new ResolvedCustomer($found->id, $found->number);
    }

    /**
     * The number the package gives this customer in Moloni ON.
     */
    public static function numberOf(CustomerData $customer, ?CarbonInterface $sentAt = null): string
    {
        return self::isGeneric($customer) ? self::GENERIC_NUMBER : CustomerNumber::for($customer, $sentAt);
    }

    private static function isGeneric(CustomerData $customer): bool
    {
        return Vat::isFinalConsumer($customer->vat)
            && self::text($customer->name) === null
            && self::text($customer->address) === null
            && self::text($customer->email) === null;
    }

    /**
     * The customer with the VAT number, else the one with our number, which must then have that VAT
     * number too (none, for a final consumer): documents would otherwise carry another one's. Moloni
     * ON ignores the case of a number, but keys that differ in it are two customers of the application.
     */
    private function find(?string $vat, string $number): ?Customer
    {
        if ($vat !== null) {
            $sameVat = $this->client->customersByVat($vat);

            // Moloni ON takes the prefixed form as another number, so a customer may have been created with it.
            if (preg_match('/\A\d{9}\z/', $vat) === 1) {
                $sameVat = [...$sameVat, ...$this->client->customersByVat('PT'.$vat)];
            }

            $found = $this->pick($sameVat, $number);

            if ($found !== null) {
                return $found;
            }
        }

        $found = $this->pick($this->client->customersByNumber($number), $number);

        if ($found !== null && (! self::hasNumber($found, $number) || ($vat === null ? ! Vat::isFinalConsumer($found->vat) : Vat::normalize($found->vat) !== $vat))) {
            throw new MoloniException(Message::get('The customer number :number already belongs to a customer with a different tax number in Moloni. Change that customer\'s number in Moloni or use another customer key.', ['number' => $number]), FailureType::Validation);
        }

        return $found;
    }

    /**
     * The match with our number, else the oldest customer.
     *
     * @param  list<Customer>  $matches
     */
    private function pick(array $matches, string $number): ?Customer
    {
        usort($matches, fn (Customer $a, Customer $b) => [! self::hasNumber($a, $number), $a->id] <=> [! self::hasNumber($b, $number), $b->id]);

        return $matches[0] ?? null;
    }

    private static function hasNumber(Customer $customer, string $number): bool
    {
        return $customer->number === $number;
    }

    /**
     * See CustomerResolver::mayUpdate().
     */
    private function mayUpdate(Customer $found, string $number): bool
    {
        return match (config('moloni.customer_updates')) {
            'own' => self::hasNumber($found, $number),
            'all' => true,
            default => throw new MoloniException(Message::get('moloni.customer_updates must be "own" or "all".'), FailureType::Validation),
        };
    }

    /**
     * An empty value never blanks what Moloni has, and the VAT number is never sent. The country is
     * only compared when it is known. A refused update leaves the customer as stored.
     */
    private function update(Customer $found, CustomerData $customer): void
    {
        $current = [$found->name, $found->countryId, $found->email, $found->address, $found->zipCode, $found->city];
        $wanted = [
            self::text($customer->name) ?? $found->name,
            $this->knownCountryId($customer->country) ?? $found->countryId,
            self::text($customer->email) ?? $found->email,
            self::text($customer->address) ?? $found->address,
            self::text($customer->postalCode) ?? $found->zipCode,
            self::text($customer->city) ?? $found->city,
        ];

        if ($wanted === $current) {
            return;
        }

        [$name, $countryId, $email, $address, $zipCode, $city] = $wanted;

        try {
            $this->client->updateCustomer($found->id, new CustomerInput(
                number: $found->number,
                name: $name ?? self::UNKNOWN,
                countryId: $countryId,
                languageId: $found->languageId ?? $this->catalog->languageIdFor($customer->country ?? 'PT'),
                email: $email,
                address: $address,
                zipCode: $zipCode,
                city: $city,
            ));
        } catch (MoloniException $e) {
            if ($e->type !== FailureType::Validation) {
                throw $e;
            }
        }
    }

    private function knownCountryId(?string $iso): ?int
    {
        if ($iso === null) {
            return null;
        }

        try {
            return $this->catalog->countryId($iso);
        } catch (MoloniException $e) {
            if ($e->type !== FailureType::Validation) {
                throw $e;
            }

            return null;
        }
    }

    private function create(CustomerInput $input): ResolvedCustomer
    {
        try {
            return new ResolvedCustomer($this->client->createCustomer($input), $input->number);
        } catch (MoloniException $e) {
            // Lost response, or refused because another job created it meanwhile: look once, never
            // insert again blindly.
            return $this->findAgain($input) ?? throw $e;
        }
    }

    private function findAgain(CustomerInput $input): ?ResolvedCustomer
    {
        try {
            return $this->resolved($this->find($input->vat, $input->number));
        } catch (MoloniException) {
            return null;
        }
    }

    private function resolved(?Customer $customer): ?ResolvedCustomer
    {
        return $customer === null ? null : new ResolvedCustomer($customer->id, $customer->number);
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
