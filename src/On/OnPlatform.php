<?php

namespace Noop\Moloni\On;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\AdoptableDocument;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Data\RemoteDocument;
use Noop\Moloni\Enums\CatalogList;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\On\Data\DocumentRelation;
use Noop\Moloni\On\Data\ExemptionReason;
use Noop\Moloni\On\Data\Tax;
use Noop\Moloni\Support\Message;

/**
 * Moloni ON (molonion.pt). It holds nothing: what it works with is resolved on each call.
 */
class OnPlatform implements Platform
{
    public const KEY = 'on';

    /** What Moloni ON cuts in silence: a line name, and the customer's own reference. */
    private const MAX_TEXT_LENGTH = 250;

    private const MAX_PRODUCT_REFERENCE_LENGTH = 50;

    private const MAX_QUANTITY_DECIMALS = 3;

    /** Ten times the longest request timeout: an insert that timed out here may still be running there. */
    private const ABSENCE_PROVEN_AFTER_SECONDS = 300;

    public function key(): string
    {
        return self::KEY;
    }

    public function lineTaxCents(BigDecimal $base, BigDecimal $tax): int
    {
        $cents = fn (BigDecimal $amount) => $amount->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt();

        return $cents($base->plus($tax)) - $cents($base);
    }

    public function assertRequestable(string $reference, InvoiceData $invoice): void
    {
        $this->assertLength($reference, OnClient::MAX_REFERENCE_LENGTH);
        $this->assertLength((string) $invoice->yourReference, self::MAX_TEXT_LENGTH);

        foreach ($invoice->lines as $line) {
            $this->assertLength($line->name, self::MAX_TEXT_LENGTH);
            $this->assertLength($line->productId === null ? trim((string) $line->reference) : '', self::MAX_PRODUCT_REFERENCE_LENGTH);

            if (round($line->quantity, self::MAX_QUANTITY_DECIMALS) !== $line->quantity) {
                throw new MoloniException(Message::get('Moloni ON accepts at most :max decimals in a quantity, and ":line" has :quantity.', [
                    'max' => self::MAX_QUANTITY_DECIMALS,
                    'line' => $line->name,
                    'quantity' => var_export($line->quantity, true),
                ]), FailureType::Validation);
            }
        }
    }

    public function prepare(InvoiceDocument $document, CarbonImmutable $today): array
    {
        return app(OnInserts::class)->for($document, $today);
    }

    /**
     * Two documents of a type sent at the same moment can reach Moloni ON in the other order: the
     * later one is then refused for its date, with nothing issued, and passes when sent again. Only
     * a refusal of nothing but the date is that one.
     */
    public function insert(DocumentType $type, array $prepared): int
    {
        try {
            return app(OnInserts::class)->send($type, $prepared);
        } catch (MoloniException $e) {
            if ($e->type === FailureType::Validation && array_unique(array_map(fn (mixed $error) => $error['field'] ?? null, $e->errors)) === ['date']) {
                throw new MoloniException($e->getMessage(), FailureType::Transient, $e->errors);
            }

            throw $e;
        }
    }

    public function reconcile(InvoiceDocument $document, Closure $recordedElsewhere): Reconciliation
    {
        return app(OnReconciler::class)->reconcile($document, $recordedElsewhere);
    }

    public function absenceProvenAfterSeconds(): int
    {
        return self::ABSENCE_PROVEN_AFTER_SECONDS;
    }

    public function document(DocumentType $type, int $documentId): RemoteDocument
    {
        $client = app(OnClient::class);
        $applied = null;

        if ($type === DocumentType::CreditNote) {
            $document = $client->document($type, $documentId);
            $header = $document->header;
            $applied = array_sum(array_map(fn (DocumentRelation $origin) => $origin->appliedCents, $document->origins));
        } else {
            $header = $client->header($type, $documentId);
        }

        return new RemoteDocument(number: $header->label(), totalCents: $header->totalCents, cancelled: $header->isNullified, appliedCents: $applied);
    }

    public function adoptable(DocumentType $type, int $documentId, int $companyId): AdoptableDocument
    {
        return app(OnAdoption::class)->read($type, $documentId);
    }

    public function cancel(DocumentType $type, int $documentId, string $reason): void
    {
        app(OnClient::class)->nullify($type, $documentId, $reason);
    }

    public function hasPdfLinks(): bool
    {
        return false;
    }

    public function pdfLink(DocumentType $type, int $documentId): string
    {
        throw self::noPdfLinks();
    }

    public static function noPdfLinks(): MoloniException
    {
        return new MoloniException(Message::get('Moloni ON gives no links to PDFs: use the bytes of the PDF instead (Moloni::pdfBytes()).'), FailureType::Validation);
    }

    public function pdfBytes(DocumentType $type, int $documentId): string
    {
        return app(OnClient::class)->pdf($type, $documentId);
    }

    public function settingsProblems(): array
    {
        return app(OnSettingsProblems::class)->problems();
    }

    public function listNeedsCompany(CatalogList $list): bool
    {
        return $list !== CatalogList::Companies;
    }

    public function catalogOptions(CatalogList $list): array
    {
        $catalog = app(OnCatalog::class);

        return match ($list) {
            CatalogList::Companies => array_column($catalog->companies(), 'name', 'id'),
            // A series serves some document types only: moloni:check says when the one chosen does not serve its type.
            CatalogList::DocumentSets => array_replace(...array_map(fn (DocumentType $type) => array_column($catalog->documentSets($type), 'name', 'id'), DocumentType::cases())),
            CatalogList::PaymentMethods => array_column($catalog->paymentMethods(), 'name', 'id'),
            CatalogList::MaturityDates => array_column($catalog->maturityDates(), 'name', 'id'),
            CatalogList::Taxes => array_column(array_map(fn (Tax $tax) => ['id' => $tax->id, 'label' => "{$tax->name} — {$tax->fiscalZone} ({$tax->rate}%)"], $catalog->taxes()), 'label', 'id'),
            CatalogList::TaxExemptions => array_column(array_map(fn (ExemptionReason $reason) => ['code' => $reason->code, 'label' => "{$reason->code} — {$reason->name}"], $catalog->exemptionReasons()), 'label', 'code'),
            CatalogList::MeasurementUnits => array_column($catalog->measurementUnits(), 'name', 'id'),
            CatalogList::ProductCategories => array_column($catalog->productCategories(), 'name', 'id'),
        };
    }

    public function flushCatalog(): void
    {
        app(OnCatalog::class)->flush();
    }

    private function assertLength(string $text, int $max): void
    {
        if (mb_strlen($text) > $max) {
            throw new MoloniException(Message::get('The text ":text" is too long for Moloni ON: it has :length characters, and at most :max are accepted.', ['text' => Str::limit($text, 40), 'length' => mb_strlen($text), 'max' => $max]), FailureType::Validation);
        }
    }
}
