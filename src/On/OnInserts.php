<?php

namespace Noop\Moloni\On;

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
use Noop\Moloni\On\Data\Document;
use Noop\Moloni\On\Data\DocumentInput;
use Noop\Moloni\On\Data\DocumentLine;
use Noop\Moloni\On\Data\LineInput;
use Noop\Moloni\On\Data\PaymentInput;
use Noop\Moloni\On\Data\ReceiptInput;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Payload;

/**
 * Builds what Moloni ON is sent to create a document, from the row's frozen request, and sends it.
 *
 * Everything that can be refused here is refused in for(): once send() is called, a failure that
 * is not a clear refusal leaves the document unconfirmed.
 */
class OnInserts
{
    public function __construct(
        private readonly OnClient $client,
        private readonly OnCustomers $customers,
        private readonly OnTaxes $taxes,
        private readonly OnProducts $products,
        private readonly MoloniSettings $settings,
    ) {}

    /**
     * @return array{input: DocumentInput|ReceiptInput, payment?: PaymentInput}
     */
    public function for(InvoiceDocument $document, CarbonImmutable $today): array
    {
        try {
            return match ($document->type) {
                DocumentType::Receipt => ['input' => $this->receipt($document)],
                DocumentType::CreditNote => ['input' => $this->creditNote($document)],
                DocumentType::InvoiceReceipt => ['input' => $this->invoice($document, $today), 'payment' => $this->payment($document)],
                default => ['input' => $this->invoice($document, $today)],
            };
        } catch (InvalidArgumentException $e) {
            throw new MoloniException(Message::get('The document :reference cannot be sent to Moloni: :reason', ['reference' => $document->reference, 'reason' => $e->getMessage()]), FailureType::Validation);
        }
    }

    /**
     * @param  array<string, mixed>  $prepared  As for() returned it.
     */
    public function send(DocumentType $type, array $prepared): int
    {
        $input = $prepared['input'] ?? null;
        $payment = $prepared['payment'] ?? null;

        try {
            return $this->create($type, $input, $payment);
        } catch (InvalidArgumentException $e) {
            // The client refuses what it is given before sending anything.
            throw new MoloniException($e->getMessage(), FailureType::Validation);
        }
    }

    private function create(DocumentType $type, mixed $input, mixed $payment): int
    {
        return match (true) {
            $type === DocumentType::Receipt && $input instanceof ReceiptInput => $this->client->createReceipt($input),
            $type === DocumentType::Proforma && $input instanceof DocumentInput => $this->client->createProforma($input),
            $type === DocumentType::Invoice && $input instanceof DocumentInput => $this->client->createInvoice($input),
            $type === DocumentType::InvoiceReceipt && $input instanceof DocumentInput && $payment instanceof PaymentInput => $this->client->createInvoiceReceipt($input, $payment),
            $type === DocumentType::CreditNote && $input instanceof DocumentInput => $this->client->createCreditNote($input),
            default => throw new MoloniException(Message::get('The document was not prepared to be sent to Moloni.'), FailureType::Validation),
        };
    }

    /**
     * A pro-forma, invoice or invoice-receipt. Sets the customer and due date on the row (not
     * saved: the job does).
     */
    private function invoice(InvoiceDocument $document, CarbonImmutable $today): DocumentInput
    {
        $frozen = $document->payload ?? [];
        $invoice = InvoiceData::fromArray(Payload::requiredArray($frozen, 'invoice', 'document'));
        $dueInDays = is_numeric($frozen['due_in_days'] ?? null) ? (int) $frozen['due_in_days'] : 0;

        $customer = $this->customers->resolve($invoice->customer);
        $document->customer_id = $customer->id;
        $document->customer_number = $customer->number;
        $document->due_at = Carbon::instance($today->addDays($dueInDays));

        $origins = $this->convertedLines($document, $invoice);
        $lines = [];

        foreach ($invoice->lines as $index => $line) {
            $tax = $this->taxes->for($line);
            $lines[] = new LineInput(
                productId: $this->products->resolve($line),
                name: $line->name,
                quantity: $line->quantity,
                unitNetPrice: $line->unitNetPrice,
                taxRate: $tax === null ? 0.0 : $tax->rate,
                taxId: $tax?->id,
                exemptionReason: $tax === null ? $line->exemptionReason : null,
                summary: $line->summary,
                originDocumentId: isset($origins[$index]) ? (int) data_get($frozen, 'converts.moloni_document_id') : null,
                originLineId: isset($origins[$index]) ? $origins[$index]->id : null,
            );
        }

        // A pro-forma's term is its validity, not a payment term.
        $maturityDateId = $document->type === DocumentType::Proforma ? null : ($this->settings->maturity_dates[$dueInDays] ?? null);

        if ($maturityDateId === null && $document->type === DocumentType::Invoice) {
            throw new MoloniException(Message::get('No maturity date is configured for :days days.', ['days' => $dueInDays]), FailureType::Validation);
        }

        $input = new DocumentInput(
            documentSetId: (int) $document->document_set_id,
            customerId: $customer->id,
            reference: $document->reference,
            lines: $lines,
            dueDate: $today->addDays($dueInDays)->toDateString(),
            maturityDateId: $maturityDateId,
            notes: $invoice->notes ?? '',
            yourReference: $invoice->yourReference,
        );

        if ($input->amounts()->totalCents() !== $document->expected_total_cents) {
            throw new MoloniException(Message::get("The document total changes with Moloni's tax rates: line tax rates must match Moloni's rates exactly."), FailureType::Validation);
        }

        return $input;
    }

    /**
     * The pro-forma's lines in Moloni, by position, when the document converts it: each line names
     * the one it converts. Empty for a document that converts none, or whose predecessor already
     * did (a reissue of one that reached Moloni).
     *
     * @return list<DocumentLine>
     */
    private function convertedLines(InvoiceDocument $document, InvoiceData $invoice): array
    {
        $converts = $document->payload['converts'] ?? null;

        if (! is_array($converts) || ($converts['associate'] ?? true) === false) {
            return [];
        }

        $proforma = $this->client->document(DocumentType::Proforma, (int) Payload::required($converts, 'moloni_document_id', 'conversion'));

        return $this->sameLines($invoice->lines, $proforma) ? $proforma->lines
            : throw new MoloniException(Message::get('The pro-forma converted by :reference no longer matches its lines in Moloni.', ['reference' => $document->reference]), FailureType::Validation);
    }

    /**
     * Moloni ON does not check the payment against the document. It wants it dated as the document,
     * whatever the day it was paid.
     */
    private function payment(InvoiceDocument $document, ?CarbonImmutable $paidAt = null): PaymentInput
    {
        $payment = PaymentData::fromArray(Payload::requiredArray($document->payload ?? [], 'payment', 'document'));
        $methodId = $this->settings->payment_methods[$payment->method]
            ?? throw new MoloniException(Message::get('The payment method :method is not configured.', ['method' => $payment->method]), FailureType::Validation);

        return new PaymentInput($methodId, $document->expected_total_cents, $payment->notes, $paidAt);
    }

    /**
     * A receipt needs no resolution: its customer and allocations were fixed when it was requested.
     */
    private function receipt(InvoiceDocument $document): ReceiptInput
    {
        $allocations = RequestReceipt::allocationsOf($document);

        return new ReceiptInput(
            documentSetId: (int) $document->document_set_id,
            customerId: $document->customer_id ?? throw new InvalidArgumentException("The receipt {$document->getKey()} has no Moloni customer."),
            reference: $document->reference,
            settledCents: array_column($allocations, 'amount_cents', 'moloni_document_id'),
            payment: $this->payment($document, $this->paidAt($document, array_column($allocations, 'invoice_document_id'))),
        );
    }

    /**
     * When the receipt's payment was made, no earlier than the newest invoice it settles: Moloni ON
     * refuses an older one (money paid in advance). Null, the moment of the receipt, when that is
     * not in the past.
     *
     * @param  list<int>  $invoiceIds
     */
    private function paidAt(InvoiceDocument $receipt, array $invoiceIds): ?CarbonImmutable
    {
        $paidAt = CarbonImmutable::instance(PaymentData::fromArray(Payload::requiredArray($receipt->payload ?? [], 'payment', 'receipt'))->paidAt);

        foreach (InvoiceDocument::query()->whereKey($invoiceIds)->get() as $invoice) {
            $issuedAt = CarbonImmutable::instance($invoice->issued_at ?? now());
            // An adopted invoice only has its day. The minute covers clocks that differ between workers.
            $paidAt = $paidAt->max(isset($invoice->payload['adopted']) ? $issuedAt->addDay() : $issuedAt->addMinute());
        }

        return $paidAt->isPast() ? $paidAt : null;
    }

    /**
     * A credit note credits lines of a document Moloni already has: it is read, each credited line
     * is matched by its position to the stored one (which must still be the one requested) and is
     * sent with its price and tax.
     *
     * Moloni ON takes off the origin's debt what it still owes at this moment, so the credit note
     * waits, as after a lost connection, until that is what it was requested for: otherwise what
     * the package says the invoice owes would no longer be true in Moloni.
     */
    private function creditNote(InvoiceDocument $document): DocumentInput
    {
        $credit = RequestCreditNote::creditOf($document);
        $frozen = InvoiceData::fromArray(Payload::requiredArray($document->payload ?? [], 'invoice', 'credit note'));
        $origin = InvoiceDocument::query()->find($credit['origin_document_id']);
        $originInvoice = $origin?->payload['invoice'] ?? null;

        if ($origin === null || ! is_array($originInvoice)) {
            throw $this->originMismatch($document);
        }

        $requested = InvoiceData::fromArray($originInvoice)->lines;
        $stored = $this->client->document($origin->type, $credit['moloni_document_id']);
        $customerId = $stored->header->customerId;

        if ($customerId === null || ($document->customer_id !== null && $customerId !== $document->customer_id) || ! $this->sameLines($requested, $stored)) {
            throw $this->originMismatch($document);
        }

        $lines = [];

        foreach ($credit['lines'] as $position => $line) {
            $from = $stored->lines[$line['index']] ?? throw $this->originMismatch($document);
            $tax = $from->taxes[0] ?? null;
            $lines[] = new LineInput(
                productId: $from->productId,
                name: $from->name,
                quantity: $frozen->lines[$position]->quantity,
                unitNetPrice: $from->unitNetPrice,
                taxRate: $tax === null ? 0.0 : $tax->rate,
                taxId: $tax?->taxId,
                exemptionReason: $tax === null ? $from->exemptionReason : null,
                originDocumentId: $credit['moloni_document_id'],
                originLineId: $from->id,
            );
        }

        $input = new DocumentInput(
            documentSetId: (int) $document->document_set_id,
            customerId: $customerId,
            reference: $document->reference,
            lines: $lines,
            notes: $frozen->notes ?? '',
        );

        if ($input->amounts()->totalCents() !== $document->expected_total_cents) {
            throw $this->originMismatch($document);
        }

        if (min($document->expected_total_cents, $stored->header->outstandingCents ?? 0) !== $credit['applied_cents']) {
            throw new MoloniException(Message::get('Moloni would take another amount off the debt of the document credited by :reference: receipts or credit notes on it have not reached Moloni yet, or changed since it was requested.', ['reference' => $document->reference]), FailureType::Transient);
        }

        $document->customer_id = $customerId;

        return $input;
    }

    /**
     * Whether the document in Moloni still has exactly the lines requested, without anything that
     * would make them add up to something else.
     *
     * @param  list<InvoiceLine>  $requested
     */
    private function sameLines(array $requested, Document $stored): bool
    {
        if (count($stored->lines) !== count($requested) || $stored->header->calculationsMode !== OnAmounts::CALCULATIONS_MODE || $stored->adjustments !== []) {
            return false;
        }

        foreach ($stored->lines as $index => $line) {
            $same = $line->name === $requested[$index]->name
                && $line->quantity === $requested[$index]->quantity
                && BigDecimal::of($line->unitNetPrice)->isEqualTo($requested[$index]->unitNetPrice)
                && ($requested[$index]->productId === null || $line->productId === $requested[$index]->productId)
                && $line->discount === 0.0
                && count($line->taxes) <= 1;

            if (! $same) {
                return false;
            }
        }

        return true;
    }

    private function originMismatch(InvoiceDocument $document): MoloniException
    {
        return new MoloniException(Message::get('The document credited by :reference no longer matches its lines in Moloni.', ['reference' => $document->reference]), FailureType::Validation);
    }
}
