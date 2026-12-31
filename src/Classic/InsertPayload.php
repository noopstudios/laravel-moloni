<?php

namespace Noop\Moloni\Classic;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Noop\Moloni\Actions\RequestCreditNote;
use Noop\Moloni\Actions\RequestReceipt;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Moloni;
use Noop\Moloni\MoloniClient;
use Noop\Moloni\Resolvers\CustomerResolver;
use Noop\Moloni\Resolvers\ProductResolver;
use Noop\Moloni\Resolvers\TaxResolver;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Payload;

/**
 * Builds what classic Moloni is sent to insert a document, from the row's frozen request.
 */
class InsertPayload
{
    public function __construct(
        private readonly MoloniClient $client,
        private readonly CustomerResolver $customers,
        private readonly TaxResolver $taxes,
        private readonly ProductResolver $products,
        private readonly MoloniSettings $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(InvoiceDocument $document, CarbonImmutable $today): array
    {
        return match ($document->type) {
            DocumentType::Receipt => $this->receiptPayload($document, $today),
            DocumentType::CreditNote => $this->creditNotePayload($document, $today),
            default => $this->invoicePayload($document, $today),
        };
    }

    /**
     * Resolves the customer, products and taxes, and builds the insert payload from the frozen
     * request. Sets the customer and due date on the row (not saved: the job does).
     *
     * @return array<string, mixed>
     */
    private function invoicePayload(InvoiceDocument $document, CarbonImmutable $today): array
    {
        $frozen = $document->payload ?? throw new InvalidArgumentException("The document {$document->getKey()} has no frozen payload.");
        $invoice = InvoiceData::fromArray(Payload::requiredArray($frozen, 'invoice', 'document'));
        $payment = is_array($frozen['payment'] ?? null) ? PaymentData::fromArray($frozen['payment']) : null;
        $dueInDays = is_numeric($frozen['due_in_days'] ?? null) ? (int) $frozen['due_in_days'] : 0;

        $customer = $this->customers->resolve($invoice->customer);
        $document->customer_id = $customer->id;
        $document->customer_number = $customer->number;
        $document->due_at = Carbon::instance($today->addDays($dueInDays));

        $lines = [];
        $sentLines = [];

        foreach ($invoice->lines as $line) {
            $this->taxes->assertExemption($line);
            $productId = $this->products->resolve($line);

            if ($line->isZeroRated()) {
                $rate = 0.0;
                $lineTaxes = ['taxes' => [], 'exemption_reason' => $line->exemptionReason];
            } else {
                // Moloni never inherits the product's taxes, so every taxed line carries its tax.
                $rate = $this->taxes->rateFor($line->taxRate);
                $lineTaxes = ['taxes' => [['tax_id' => $this->taxes->taxIdFor($line->taxRate), 'value' => $rate, 'order' => 1, 'cumulative' => 0]]];
            }

            $lines[] = [
                'product_id' => $productId,
                'name' => $line->name,
                'summary' => $line->summary,
                'qty' => $line->quantity,
                'price' => $line->unitNetPrice,
                ...$lineTaxes,
            ];
            $sentLines[] = new InvoiceLine($line->name, $line->quantity, $line->unitNetPrice, $rate, $line->exemptionReason);
        }

        if ((new InvoiceData($invoice->customer, $sentLines))->totalCents() !== $document->expected_total_cents) {
            throw new MoloniException(__("The document total changes with Moloni's tax rates: line tax rates must match Moloni's rates exactly."), FailureType::Validation);
        }

        // A pro-forma's term is its validity, not a payment term.
        $maturityDateId = $document->type === DocumentType::Proforma ? null : ($this->settings->maturity_dates[$dueInDays] ?? null);
        $converts = is_array($frozen['converts'] ?? null) ? $frozen['converts'] : null;
        // A reissue whose predecessor reached Moloni converts without a new association.
        $associate = $converts !== null && ($converts['associate'] ?? true) !== false;

        if ($maturityDateId === null && $document->type === DocumentType::Invoice) {
            throw new MoloniException(__('No maturity date is configured for :days days.', ['days' => $dueInDays]), FailureType::Validation);
        }

        return [
            'company_id' => $document->company_id,
            'date' => $today->toDateString(),
            'expiration_date' => $today->addDays($dueInDays)->toDateString(),
            'document_set_id' => $document->document_set_id,
            'customer_id' => $customer->id,
            'our_reference' => $document->reference,
            ...($invoice->yourReference !== null ? ['your_reference' => $invoice->yourReference] : []),
            ...($maturityDateId !== null ? ['maturity_date_id' => $maturityDateId] : []),
            'status' => 1,
            ...($invoice->notes !== null ? ['notes' => $invoice->notes] : []),
            'products' => $lines,
            // A conversion: Moloni refuses it once the pro-forma is cancelled or fully converted,
            // and the document then fails; it is never sent without the association.
            ...($associate ? ['associated_documents' => [[
                'associated_id' => (int) Payload::required($converts, 'moloni_document_id', 'conversion'),
                'value' => round($document->expected_total_cents / 100, 2),
            ]]] : []),
            ...($document->type === DocumentType::InvoiceReceipt ? ['payments' => [$this->payment($document, $payment)]] : []),
        ];
    }

    /**
     * A receipt needs no customer, product or tax resolution: its customer and allocations were
     * fixed when it was requested. Moloni checks each allocation against the invoice's open
     * balance but not the total against the allocations, which the request already guarantees.
     *
     * @return array<string, mixed>
     */
    private function receiptPayload(InvoiceDocument $document, CarbonImmutable $today): array
    {
        $frozen = $document->payload ?? throw new InvalidArgumentException("The receipt {$document->getKey()} has no frozen payload.");
        $payment = PaymentData::fromArray(Payload::requiredArray($frozen, 'payment', 'receipt'));
        $customerId = $document->customer_id ?? throw new InvalidArgumentException("The receipt {$document->getKey()} has no Moloni customer.");

        return [
            'company_id' => $document->company_id,
            'date' => $today->toDateString(),
            'document_set_id' => $document->document_set_id,
            'customer_id' => $customerId,
            'net_value' => round($document->expected_total_cents / 100, 2),
            'associated_documents' => array_map(fn (array $allocation) => [
                'associated_id' => $allocation['moloni_document_id'],
                'value' => round($allocation['amount_cents'] / 100, 2),
            ], RequestReceipt::allocationsOf($document)),
            'payments' => [$this->payment($document, $payment)],
            'status' => 1,
        ];
    }

    /**
     * A credit note needs no customer, product or tax resolution: it credits lines of a document
     * Moloni already has. The origin is read from Moloni, each credited line is matched by its
     * position to the line Moloni stored (which must still be the one requested: same count,
     * name, quantity and price, and product when the request named it), and is sent with
     * Moloni's line id (related_id), stored price and taxes. The association claims what the
     * request fixed (at most the open balance, which Moloni refuses to exceed).
     *
     * @return array<string, mixed>
     */
    private function creditNotePayload(InvoiceDocument $document, CarbonImmutable $today): array
    {
        // No expiration_date or maturity_date_id: Moloni accepts a credit note without them (sandbox).
        $credit = RequestCreditNote::creditOf($document);
        $frozen = InvoiceData::fromArray(Payload::requiredArray($document->payload ?? [], 'invoice', 'credit note'));
        $originInvoice = InvoiceDocument::query()->find($credit['origin_document_id'])?->payload['invoice'] ?? null;
        $originLines = is_array($originInvoice) ? InvoiceData::fromArray($originInvoice)->lines : [];
        $row = $this->client->document($credit['moloni_document_id']);
        $stored = $row['products'] ?? null;
        $customerId = $row['customer_id'] ?? null;

        if (! is_array($stored) || ! array_is_list($stored) || count($stored) !== count($originLines)
            || ! is_numeric($customerId) || ($document->customer_id !== null && (int) $customerId !== $document->customer_id)) {
            throw $this->originMismatch($document);
        }

        $lines = [];

        foreach ($credit['lines'] as $position => $line) {
            $requested = $originLines[$line['index']] ?? null;
            $moloni = $stored[$line['index']] ?? null;

            if ($requested === null || ! is_array($moloni) || ! $this->sameLine($requested, $moloni)) {
                throw $this->originMismatch($document);
            }

            $lines[] = [
                'product_id' => (int) $moloni['product_id'],
                'name' => $requested->name,
                'qty' => $frozen->lines[$position]->quantity,
                'price' => (float) $moloni['price'],
                'related_id' => (int) $moloni['document_product_id'],
                ...$this->storedTaxes($document, $moloni),
            ];
        }

        $document->customer_id = (int) $customerId;

        return [
            'company_id' => $document->company_id,
            'date' => $today->toDateString(),
            'document_set_id' => $document->document_set_id,
            'customer_id' => (int) $customerId,
            'our_reference' => $document->reference,
            'status' => 1,
            // The reason given when it was requested.
            ...($frozen->notes !== null ? ['notes' => $frozen->notes] : []),
            'products' => $lines,
            'associated_documents' => [[
                'associated_id' => $credit['moloni_document_id'],
                'value' => round($credit['applied_cents'] / 100, 2),
            ]],
        ];
    }

    /**
     * Whether the line Moloni stored is the line the document requested.
     *
     * @param  array<array-key, mixed>  $moloni  A line of documents/getOne's products.
     */
    private function sameLine(InvoiceLine $requested, array $moloni): bool
    {
        $decimal = fn (mixed $value) => BigDecimal::of(is_float($value) ? var_export($value, true) : (string) $value);

        return is_numeric($moloni['document_product_id'] ?? null)
            && is_numeric($moloni['product_id'] ?? null)
            && is_numeric($moloni['qty'] ?? null)
            && is_numeric($moloni['price'] ?? null)
            && ($moloni['name'] ?? null) === $requested->name
            && ($requested->productId === null || (int) $moloni['product_id'] === $requested->productId)
            && $decimal($moloni['qty'])->isEqualTo($decimal($requested->quantity))
            && $decimal($moloni['price'])->isEqualTo($requested->unitNetPrice);
    }

    /**
     * The taxes Moloni stored on the origin's line, or its exemption when it has none.
     *
     * @param  array<array-key, mixed>  $moloni
     * @return array<string, mixed>
     */
    private function storedTaxes(InvoiceDocument $document, array $moloni): array
    {
        $taxes = $moloni['taxes'] ?? [];

        if (! is_array($taxes)) {
            throw $this->originMismatch($document);
        }

        if ($taxes === []) {
            $reason = $moloni['exemption_reason'] ?? null;

            if (! is_string($reason) || $reason === '') {
                throw $this->originMismatch($document);
            }

            return ['taxes' => [], 'exemption_reason' => $reason];
        }

        $sent = [];

        foreach ($taxes as $tax) {
            if (! is_array($tax) || ! is_numeric($tax['tax_id'] ?? null) || ! is_numeric($tax['value'] ?? null)) {
                throw $this->originMismatch($document);
            }

            $sent[] = [
                'tax_id' => (int) $tax['tax_id'],
                'value' => (float) $tax['value'],
                'order' => is_numeric($tax['order'] ?? null) ? (int) $tax['order'] : count($sent) + 1,
                'cumulative' => is_numeric($tax['cumulative'] ?? null) ? (int) $tax['cumulative'] : 0,
            ];
        }

        return ['taxes' => $sent];
    }

    private function originMismatch(InvoiceDocument $document): MoloniException
    {
        return new MoloniException(Message::get('The document credited by :reference no longer matches its lines in Moloni.', ['reference' => $document->reference]), FailureType::Validation);
    }

    /**
     * Exactly the document total: Moloni does not check the payments against it.
     *
     * @return array<string, mixed>
     */
    private function payment(InvoiceDocument $document, ?PaymentData $payment): array
    {
        if ($payment === null) {
            throw new InvalidArgumentException("The {$document->type->value} {$document->getKey()} has no frozen payment.");
        }

        $methodId = $this->settings->payment_methods[$payment->method]
            ?? throw new MoloniException(__('The payment method :method is not configured.', ['method' => $payment->method]), FailureType::Validation);

        return [
            'payment_method_id' => $methodId,
            'date' => CarbonImmutable::instance($payment->paidAt)->setTimezone(Moloni::TIMEZONE)->toDateString(),
            'value' => round($document->expected_total_cents / 100, 2),
            ...($payment->notes !== null ? ['notes' => $payment->notes] : []),
        ];
    }
}
