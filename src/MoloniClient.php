<?php

namespace Noop\Moloni;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Http\MoloniConnector;
use Noop\Moloni\Support\Message;
use Throwable;

/**
 * Moloni's document endpoints.
 */
class MoloniClient
{
    /** Moloni's pro-forma endpoint (undocumented, document type 13), settled in the sandbox over `estimates`. */
    public const PROFORMA_ENDPOINT = 'proFormaInvoices';

    /** Moloni's document_type_id of a credit note. */
    public const CREDIT_NOTE_TYPE_ID = 3;

    /** Where Moloni serves a document's PDF; only the signed `h` of its PDF link is taken from Moloni. */
    public const PDF_DOWNLOAD_URL = 'https://www.moloni.pt/downloads/index.php';

    /** The only host a PDF link from Moloni may point to. */
    private const PDF_LINK_HOST = 'www.moloni.pt';

    /**
     * Bytes; a larger PDF is refused. A Content-Length above it is refused before the body is
     * read; without one, the body is still read whole before its size is checked.
     */
    public const MAX_PDF_BYTES = 25 * 1024 * 1024;

    public function __construct(private readonly MoloniConnector $connector) {}

    /**
     * Inserts a document and returns its Moloni id. A confirmation without a usable id is Unknown:
     * the document may exist.
     *
     * @param  array<string, mixed>  $payload
     */
    public function insert(DocumentType $type, array $payload): int
    {
        $result = $this->connector->write($this->endpoint($type).'/insert', $payload);
        $documentId = $result['document_id'] ?? null;

        if (! is_numeric($documentId) || (int) $documentId <= 0) {
            throw new MoloniException(Message::get('Moloni confirmed the :type without returning its id.', ['type' => $type->getLabel()]), FailureType::Unknown);
        }

        return (int) $documentId;
    }

    /**
     * A document of any type, from documents/getOne. Moloni answers an unknown id with some other
     * document or an empty list, so the returned id is checked.
     *
     * @return array<string, mixed>
     */
    public function document(int $documentId): array
    {
        $row = $this->connector->read('documents/getOne', ['document_id' => $documentId]);

        if (! is_numeric($row['document_id'] ?? null) || (int) $row['document_id'] !== $documentId) {
            throw new MoloniException(Message::get('Moloni has no document :id.', ['id' => $documentId]), FailureType::Validation);
        }

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * Documents of the type whose our_reference is exactly the reference, from the type's own
     * getAll (an exact, non-unique filter: every page is read and the match is checked again).
     * Rows whose reference is another string, or whose status is known and not 1 (drafts,
     * cancelled documents), are left out; a row missing either is kept, so callers fail closed.
     *
     * @return list<array<string, mixed>>
     */
    public function findByReference(DocumentType $type, string $reference): array
    {
        // The our_reference filter is only confirmed on documents/getAll for credit notes, which
        // lists every type: other types are left out here, a row without a type is kept.
        $rows = $type === DocumentType::CreditNote
            ? $this->connector->readAll('documents/getAll', ['our_reference' => $reference])
            : $this->connector->readAll($this->endpoint($type).'/getAll', ['our_reference' => $reference]);

        /** @var list<array<string, mixed>> */
        return array_values(array_filter($rows, fn (mixed $row) => is_array($row)
            && (! is_string($row['our_reference'] ?? null) || $row['our_reference'] === $reference)
            && (! is_numeric($row['status'] ?? null) || (int) $row['status'] === 1)
            && ($type !== DocumentType::CreditNote || ! is_numeric($row['document_type_id'] ?? null) || (int) $row['document_type_id'] === self::CREDIT_NOTE_TYPE_ID)));
    }

    /**
     * Cancels a document (Moloni status 2), with the reason as its observation. Moloni refuses it
     * (Validation) while another document depends on it.
     */
    public function cancel(int $documentId, string $reason): void
    {
        $this->connector->write('documents/documentCancel', ['document_id' => $documentId, 'observation' => $reason]);
    }

    /**
     * A fresh download link (Moloni signs it for a limited time). Never store it.
     */
    public function pdfLink(int $documentId): string
    {
        $result = $this->connector->read('documents/getPDFLink', ['document_id' => $documentId]);
        $url = $result['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new MoloniException(Message::get('Moloni has no PDF for the document :id; it may be a draft or not exist.', ['id' => $documentId]), FailureType::Validation);
        }

        return $url;
    }

    /**
     * The bytes of the document's PDF, as Moloni signs it. The link getPDFLink returns opens an HTML
     * download page, which links to the PDF itself on PDF_DOWNLOAD_URL with the same signed `h`
     * (sandbox). Only `h` is taken from the link, after the link is checked to be Moloni's: the
     * request never goes to a host the response names, carries no access token and follows no
     * redirect.
     *
     * `h` is a bearer token valid for 90 days, so no exception thrown here carries the URL, the
     * token or the response: the HTTP client's exceptions are dropped. The HTTP client's own events
     * (RequestSending, ResponseReceived) and whatever records them (Telescope, Pulse, Nightwatch)
     * still see the full URL.
     *
     * Only a 200 whose body starts with "%PDF-" (and whose Content-Type, when sent, names a PDF) is
     * accepted. Another 200, a redirect, a 5xx, a 408/425/429 or a failed connection is Transient;
     * any other 4xx, a link that is not Moloni's, or a PDF above MAX_PDF_BYTES is Validation.
     */
    public function pdf(int $documentId): string
    {
        $query = [
            'action' => 'getDownload',
            'h' => $this->pdfToken($this->pdfLink($documentId), $documentId),
            'd' => $documentId,
            'e' => '',
            'i' => 1,
        ];

        try {
            $response = Http::timeout(MoloniConnector::seconds(config('moloni.timeout'), MoloniConnector::MAX_TIMEOUT))
                ->connectTimeout(MoloniConnector::seconds(config('moloni.connect_timeout'), MoloniConnector::MAX_CONNECT_TIMEOUT))
                ->withoutRedirecting()
                ->get(self::PDF_DOWNLOAD_URL, $query);
        } catch (StrayRequestException) {
            // Laravel's message embeds the full URL, whose query string carries the signed token.
            throw new StrayRequestException(self::PDF_DOWNLOAD_URL);
        } catch (Throwable) {
            // Dropped on purpose: its message can contain the URL with the token.
            throw new MoloniException(Message::get('Could not download the PDF of the document :id from Moloni.', ['id' => $documentId]), FailureType::Transient);
        }

        if ($response->clientError() && ! in_array($response->status(), [408, 425, 429], true)) {
            throw new MoloniException(Message::get('Moloni refused the PDF of the document :id.', ['id' => $documentId]), FailureType::Validation);
        }

        $tooLarge = fn () => new MoloniException(Message::get('The PDF of the document :id is larger than the package accepts.', ['id' => $documentId]), FailureType::Validation);
        $length = $response->header('Content-Length');

        if (is_numeric($length) && (int) $length > self::MAX_PDF_BYTES) {
            throw $tooLarge();
        }

        $body = $response->body();

        if (strlen($body) > self::MAX_PDF_BYTES) {
            throw $tooLarge();
        }

        $type = strtolower($response->header('Content-Type'));

        // The body is never quoted: the HTML download page links to the PDF with the token.
        if ($response->status() !== 200 || ! str_starts_with($body, '%PDF-') || ($type !== '' && ! str_contains($type, 'pdf'))) {
            throw new MoloniException(Message::get('Moloni did not return the PDF of the document :id.', ['id' => $documentId]), FailureType::Transient);
        }

        return $body;
    }

    /**
     * The signed `h` of a PDF link, when the link is Moloni's own: https on PDF_LINK_HOST, without
     * credentials or a port.
     */
    private function pdfToken(string $url, int $documentId): string
    {
        $parts = parse_url($url);
        $query = [];

        if (is_array($parts)) {
            parse_str($parts['query'] ?? '', $query);
        }

        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== self::PDF_LINK_HOST
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! is_string($query['h'] ?? null)
            || preg_match('/\A[A-Za-z0-9._-]+\z/', $query['h']) !== 1) {
            throw new MoloniException(Message::get('Moloni returned an unexpected PDF link for the document :id.', ['id' => $documentId]), FailureType::Validation);
        }

        return $query['h'];
    }

    /**
     * "{series}/{number}" (e.g. "GR/8") from a document row, or just the number without a series
     * name; null without a number.
     *
     * @param  array<string, mixed>  $row
     */
    public static function documentNumber(array $row): ?string
    {
        $number = $row['number'] ?? null;

        if (! is_scalar($number) || (string) $number === '') {
            return null;
        }

        $series = $row['document_set_name'] ?? null;

        return is_string($series) && $series !== '' ? "{$series}/{$number}" : (string) $number;
    }

    /**
     * A Moloni amount in euros as cents, rounded half up; null when it is not a number.
     */
    public static function cents(mixed $amount): ?int
    {
        if (! is_numeric($amount)) {
            return null;
        }

        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    private function endpoint(DocumentType $type): string
    {
        return match ($type) {
            DocumentType::Proforma => self::PROFORMA_ENDPOINT,
            DocumentType::Invoice => 'invoices',
            DocumentType::InvoiceReceipt => 'invoiceReceipts',
            DocumentType::Receipt => 'receipts',
            DocumentType::CreditNote => 'creditNotes',
        };
    }
}
