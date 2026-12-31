<?php

namespace Noop\Moloni\Tests\Fixtures;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\On\OnAmounts;
use Noop\Moloni\On\OnDocumentType;
use Noop\Moloni\On\OnPlatform;
use Noop\Moloni\Tests\Fixtures\On\FakeOn;

/**
 * A Moloni company in memory, answering as either platform does, with the rules a money mistake
 * would break: what each document settles, what is refused, and answers that get lost.
 *
 * @phpstan-type LedgerLine array{id: int, product: int, name: string, qty: float, price: float, rate: float, tax: int|null, exemption: string|null, fromDocument: int|null, fromLine: int|null}
 * @phpstan-type LedgerDocument array{id: int, type: DocumentType, set: int, number: int, date: string, due: string|null, reference: string, customer: int, total: int, cancelled: bool, lines: list<LedgerLine>, settles: array<int, array{value: int, applied: int}>}
 */
final class FakeLedger
{
    public const COMPANY = 5;

    private const TAX = 82;

    private const SETS = ['proforma' => 40, 'invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43, 'credit_note' => 44];

    /** @var array<int, LedgerDocument> */
    public array $documents = [];

    /** @var array<int, array{id: int, number: string, name: string, vat: string|null}> */
    public array $customers = [];

    /** How many inserts were asked for, whatever became of them. */
    public int $inserts = 0;

    /** While set, looking documents up by their reference is answered with this HTTP status. */
    public ?int $lookupStatus = null;

    private ?string $nextLost = null;

    /** What the next insert is refused for. */
    private ?string $nextRefused = null;

    /** @var list<Closure> */
    private array $late = [];

    private function __construct(private readonly bool $on) {}

    /**
     * Configures the package for the platform and answers for it.
     */
    public static function open(string $platform): self
    {
        $ledger = new self($platform === OnPlatform::KEY);
        useIssueSettings(['document_sets' => self::SETS]);
        config(['moloni.platform' => $platform]);

        if ($ledger->on) {
            FakeOn::answers($ledger->onAnswers());
        } else {
            Http::preventStrayRequests();
            Http::fake(['*/grant/*' => moloniGrant(), 'api.moloni.pt/*' => fn (Request $request) => $ledger->classic($request)]);
        }

        return $ledger;
    }

    /**
     * Answers some Moloni ON operations as given (see FakeOn::answers()).
     *
     * @param  array<string, mixed>  $answers
     */
    public function onAnswer(array $answers): void
    {
        FakeOn::answers([...$this->onAnswers(), ...$answers]);
    }

    /** The next insert is applied, and its answer lost. */
    public function loseNextAnswer(): void
    {
        $this->nextLost = 'answer';
    }

    /** The next insert never arrives. */
    public function loseNextRequest(): void
    {
        $this->nextLost = 'request';
    }

    /** The answer to the next insert is lost, and it is applied only when land() is called. */
    public function delayNextInsert(): void
    {
        $this->nextLost = 'late';
    }

    public function land(): void
    {
        foreach ($this->late as $insert) {
            $insert();
        }

        $this->late = [];
    }

    /** Another document reached Moloni first: the next insert is refused for its date. */
    public function refuseNextDate(): void
    {
        $this->nextRefused = 'date';
    }

    /** The next insert is refused for good. */
    public function refuseNext(): void
    {
        $this->nextRefused = 'value';
    }

    /**
     * The documents still valid in Moloni, of a type.
     *
     * @return list<LedgerDocument>
     */
    public function valid(DocumentType $type): array
    {
        return array_values(array_filter($this->documents, fn (array $document) => $document['type'] === $type && ! $document['cancelled']));
    }

    /**
     * What the document still owes in Moloni, in cents.
     */
    public function owed(?int $id): int
    {
        $document = $this->documents[(int) $id];

        if ($document['type'] === DocumentType::InvoiceReceipt) {
            return 0;
        }

        return $document['total'] - array_sum(array_map(fn (array $other) => $other['settles'][$document['id']]['applied'], $this->dependants($document['id'])));
    }

    /**
     * A document issued outside the package.
     *
     * @param  array<int, int|array{value: int, applied: int}>  $settles  Id => cents.
     * @param  list<LedgerLine>  $lines
     */
    public function add(DocumentType $type, string $reference, int $total, int $customer, array $settles = [], array $lines = [], ?string $due = null): int
    {
        $id = 7001 + count($this->documents);
        $this->documents[$id] = [
            'id' => $id,
            'type' => $type,
            'set' => self::SETS[$type->value],
            'number' => count($this->documents) + 1,
            'date' => now()->toIso8601ZuluString('millisecond'),
            'due' => $due,
            'reference' => $reference,
            'customer' => $customer,
            'total' => $total,
            'cancelled' => false,
            'lines' => $lines,
            'settles' => array_map(fn (int|array $settled) => is_int($settled) ? ['value' => $settled, 'applied' => $settled] : $settled, $settles),
        ];

        return $id;
    }

    /**
     * The documents acting on this one.
     *
     * @return array<int, LedgerDocument>
     */
    private function dependants(int $id): array
    {
        return array_filter($this->documents, fn (array $document) => ! $document['cancelled'] && isset($document['settles'][$id]));
    }

    /**
     * Inserts as the platform does. Returns the id, or what it is refused for.
     *
     * @param  array<int, int>  $relations  Id => cents.
     * @param  list<array<string, mixed>>  $sent  The lines, as the platform receives them.
     */
    private function insert(DocumentType $type, int $set, string $reference, int $customer, array $relations, array $sent, ?int $total, ?string $due): int|string
    {
        if (! isset($this->customers[$customer])) {
            return 'customer';
        }

        if ($set !== self::SETS[$type->value]) {
            return 'series';
        }

        $settles = [];

        foreach ($relations as $id => $cents) {
            $open = $this->owed($id);
            // Moloni ON works out what a credit note takes off the debt; classic is told.
            $applied = $this->on && $type === DocumentType::CreditNote ? min($cents, $open) : $cents;

            if ($this->documents[$id]['cancelled'] || $applied > $open || ($this->on && $type === DocumentType::CreditNote && $cents === 0)) {
                return 'value';
            }

            $settles[$id] = ['value' => $cents, 'applied' => $applied];
        }

        $lines = [];

        foreach ($sent as $index => $line) {
            $taxes = $line['taxes'];
            $lines[] = [
                'id' => (7001 + count($this->documents)) * 10 + $index,
                'product' => (int) ($line['productId'] ?? $line['product_id']),
                'name' => $line['name'],
                'qty' => (float) $line['qty'],
                'price' => (float) $line['price'],
                'rate' => $taxes === [] ? 0.0 : 23.0,
                'tax' => $taxes === [] ? null : (int) ($taxes[0]['taxId'] ?? $taxes[0]['tax_id']),
                'exemption' => $line['exemptionReason'] ?? $line['exemption_reason'] ?? null,
                'fromDocument' => $line['relatedDocumentId'] ?? null,
                'fromLine' => $line['relatedDocumentProductId'] ?? $line['related_id'] ?? null,
            ];
        }

        return $this->add($type, $reference, $total ?? $this->total($lines), $customer, $settles, $lines, $due);
    }

    /**
     * @param  list<LedgerLine>  $lines
     */
    private function total(array $lines): int
    {
        return array_sum(array_map(function (array $line) {
            $price = (string) $line['price'];

            if ($this->on) {
                return OnAmounts::line($line['qty'], $price, $line['rate'])->totalCents();
            }

            $invoiced = new InvoiceLine($line['name'], $line['qty'], $price, $line['rate']);

            return $invoiced->lineNetCents() + $invoiced->lineTaxCents();
        }, $lines));
    }

    /**
     * Runs an insert, or loses it.
     *
     * @param  Closure(): (int|string)  $insert
     * @param  Closure(int|string): mixed  $answer
     */
    private function receive(Closure $insert, Closure $answer): mixed
    {
        $this->inserts++;
        [$lost, $this->nextLost] = [$this->nextLost, null];

        if ($lost === null) {
            [$refused, $this->nextRefused] = [$this->nextRefused, null];

            return $answer($refused ?? $insert());
        }

        if ($lost === 'answer') {
            $insert();
        } elseif ($lost === 'late') {
            $this->late[] = $insert;
        }

        return Http::response('Bad gateway', 502);
    }

    private function cancel(int $id): bool
    {
        if ($this->documents[$id]['cancelled'] || $this->dependants($id) !== []) {
            return false;
        }

        $this->documents[$id]['cancelled'] = true;

        return true;
    }

    /**
     * @return array{id: int, number: string, name: string, vat: string|null}
     */
    private function addCustomer(string $number, string $name, ?string $vat): array
    {
        $id = 301 + count($this->customers);

        return $this->customers[$id] = ['id' => $id, 'number' => $number, 'name' => $name, 'vat' => $vat];
    }

    /**
     * @param  array<array<string, mixed>>  $relations
     * @return array<int, int> Id => cents.
     */
    private static function cents(array $relations, string $idField): array
    {
        $cents = [];

        foreach ($relations as $relation) {
            $cents[(int) $relation[$idField]] = (int) round($relation['value'] * 100);
        }

        return $cents;
    }

    // Classic

    private function classic(Request $request): PromiseInterface
    {
        preg_match('~/v1/([A-Za-z]+/[A-Za-z]+)/~', $request->url(), $match);
        [$resource, $action] = explode('/', $match[1] ?? '/');
        $type = match ($resource) {
            'proFormaInvoices' => DocumentType::Proforma,
            'invoices' => DocumentType::Invoice,
            'invoiceReceipts' => DocumentType::InvoiceReceipt,
            'receipts' => DocumentType::Receipt,
            'creditNotes' => DocumentType::CreditNote,
            default => null,
        };

        $answer = match (true) {
            $type !== null && $action === 'insert' => $this->receive(
                fn () => $this->insert(
                    $type,
                    (int) $request['document_set_id'],
                    (string) ($request->data()['our_reference'] ?? ''),
                    (int) $request['customer_id'],
                    self::cents($request->data()['associated_documents'] ?? [], 'associated_id'),
                    array_values($request->data()['products'] ?? []),
                    $type === DocumentType::Receipt ? (int) round((float) $request['net_value'] * 100) : null,
                    $request->data()['expiration_date'] ?? null,
                ),
                fn (int|string $result) => is_int($result) ? ['valid' => 1, 'document_id' => $result] : ['valid' => 0, 'message' => [['code' => "1 {$result}", 'description' => "Refused: {$result}."]]],
            ),
            $action === 'getAll' && $this->lookupStatus !== null => Http::response('', $this->lookupStatus),
            $action === 'getAll' && ($type !== null || $resource === 'documents') => array_values(array_map($this->classicRow(...), array_filter(
                $this->documents,
                fn (array $document) => ($type === null || $document['type'] === $type) && $document['reference'] === ($request['our_reference'] ?? null),
            ))),
            "{$resource}/{$action}" === 'documents/getOne' => isset($this->documents[(int) $request['document_id']]) ? $this->classicRow($this->documents[(int) $request['document_id']]) : [],
            "{$resource}/{$action}" === 'documents/documentCancel' => $this->cancel((int) $request['document_id'])
                ? ['valid' => 1] : ['valid' => 0, 'message' => [['code' => '1 document', 'description' => 'Refused.']]],
            $resource === 'customers' && $action === 'insert' => ['valid' => 1, 'customer_id' => $this->addCustomer((string) $request['number'], (string) $request['name'], (string) $request['vat'])['id']],
            $action === 'getByVat' => $this->classicCustomers('vat', (string) $request['vat']),
            $action === 'getByNumber' => $this->classicCustomers('number', (string) $request['number']),
            $resource === 'taxes' => [['tax_id' => self::TAX, 'type' => 1, 'saft_type' => 1, 'value' => 23, 'fiscal_zone' => 'PT', 'active_by_default' => 1]],
            $resource === 'taxExemptions' => [['code' => 'M07', 'at_code' => 'M07', 'name' => 'Isento']],
            $resource === 'countries' => [['country_id' => 1, 'iso_3166_1' => 'PT']],
            $resource === 'languages' => [['language_id' => 1, 'code' => 'PT']],
            default => Http::response("Unexpected {$request->url()}", 404),
        };

        return $answer instanceof PromiseInterface ? $answer : Http::response($answer);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function classicCustomers(string $field, string $value): array
    {
        return array_values(array_map(
            fn (array $customer) => ['customer_id' => $customer['id'], 'number' => $customer['number'], 'name' => $customer['name'], 'vat' => $customer['vat']],
            array_filter($this->customers, fn (array $customer) => $customer[$field] === $value),
        ));
    }

    /**
     * @param  LedgerDocument  $document
     * @return array<string, mixed>
     */
    private function classicRow(array $document): array
    {
        $status = fn (array $document) => $document['cancelled'] ? 2 : 1;
        $customer = $this->customers[$document['customer']];

        return [
            'document_id' => $document['id'],
            'document_type_id' => OnDocumentType::id($document['type']),
            'document_set_id' => $document['set'],
            'document_set_name' => 'S',
            'number' => $document['number'],
            'date' => substr($document['date'], 0, 10).'T00:00:00+0000',
            'expiration_date' => $document['due'],
            'status' => $status($document),
            'our_reference' => $document['reference'],
            'customer_id' => $document['customer'],
            'entity_vat' => $customer['vat'],
            'entity_number' => $customer['number'],
            'entity_name' => $customer['name'],
            'net_value' => $document['total'] / 100,
            'reconciled_value' => ($document['total'] - $this->owed($document['id'])) / 100,
            'products' => array_map(fn (array $line) => [
                'document_product_id' => $line['id'],
                'product_id' => $line['product'],
                'name' => $line['name'],
                'qty' => $line['qty'],
                'price' => $line['price'],
                'discount' => 0,
                'exemption_reason' => $line['exemption'] ?? '',
                'related_id' => $line['fromLine'],
                'taxes' => $line['tax'] === null ? [] : [['tax_id' => $line['tax'], 'value' => $line['rate'], 'order' => 1, 'cumulative' => 0]],
            ], $document['lines']),
            'associated_documents' => array_map(fn (int $id, array $relation) => ['associated_id' => $id, 'value' => $relation['value'] / 100], array_keys($document['settles']), $document['settles']),
            'reverse_associated_documents' => array_values(array_map(fn (array $other) => [
                'document_id' => $other['id'],
                'value' => $other['settles'][$document['id']]['value'] / 100,
                'reverse_associated_document' => [
                    'document_id' => $other['id'],
                    'document_type_id' => OnDocumentType::id($other['type']),
                    'document_set_id' => $other['set'],
                    'status' => $status($other),
                    'net_value' => $other['total'] / 100,
                ],
            ], array_filter($this->documents, fn (array $other) => isset($other['settles'][$document['id']])))),
        ];
    }

    // Moloni ON

    /**
     * @return array<string, mixed>
     */
    private function onAnswers(): array
    {
        $answers = [
            'documents' => fn (array $variables) => $this->lookupStatus !== null ? Http::response('', $this->lookupStatus) : FakeOn::pages(array_values(array_map($this->onRow(...), array_filter(
                $this->documents,
                fn (array $document) => mb_strtolower($document['reference']) === mb_strtolower($variables['reference']),
            ))))($variables),
            'customers' => fn (array $variables) => FakeOn::pages(array_values(array_map(
                fn (array $customer) => ['customerId' => $customer['id'], 'number' => $customer['number'], 'name' => $customer['name'], 'vat' => $customer['vat'], 'countryId' => 1, 'languageId' => 1],
                array_filter($this->customers, fn (array $customer) => mb_strtolower($variables['value']) === mb_strtolower($customer['number']) || $variables['value'] === $customer['vat']),
            )))($variables),
            'customerCreate' => fn (array $variables) => FakeOn::node(['customerId' => $this->addCustomer($variables['data']['number'], $variables['data']['name'], $variables['data']['vat'] ?? null)['id']]),
            'countries' => FakeOn::pages([['countryId' => 1, 'iso3166_1' => 'PT', 'title' => 'Portugal', 'languageId' => 1]]),
            'languages' => FakeOn::pages([['languageId' => 1, 'iso3166' => 'PT', 'name' => 'Português']]),
            'taxes' => FakeOn::pages([['taxId' => self::TAX, 'name' => 'IVA', 'value' => 23, 'fiscalZone' => 'pt', 'type' => 1, 'isDefault' => true]]),
            'fiscalZoneTaxSettings' => ['exemption' => ['reasons' => [['code' => 'M07', 'name' => 'Isento']]]],
        ];

        foreach (DocumentType::cases() as $type) {
            $operation = OnDocumentType::operation($type);
            $answers["{$operation}Create"] = fn (array $variables) => $this->receive(
                fn () => $this->insert(
                    $type,
                    $variables['data']['documentSetId'],
                    $variables['data']['ourReference'],
                    $variables['data']['customerId'],
                    self::cents($variables['data']['relatedWith'] ?? [], 'relatedDocumentId'),
                    $variables['data']['products'] ?? [],
                    isset($variables['data']['totalValue']) ? (int) round($variables['data']['totalValue'] * 100) : null,
                    $variables['data']['expirationDate'] ?? null,
                ),
                fn (int|string $result) => is_int($result) ? FakeOn::node(['documentId' => $result]) : FakeOn::node(null, [['field' => $result, 'msg' => "Refused: {$result}.", 'code' => null]]),
            );
            $answers[$operation] = function (array $variables) use ($type) {
                $document = $this->documents[$variables['documentId']] ?? null;

                return FakeOn::node($document === null || $document['type'] !== $type ? null : $this->onRow($document));
            };
            $answers["{$operation}Nullify"] = fn (array $variables) => $this->cancel($variables['documentId'])
                ? FakeOn::node(['documentId' => $variables['documentId'], 'nullified' => true])
                : FakeOn::node(null, [['field' => 'status', 'msg' => 'Refused.', 'code' => null]]);
        }

        return $answers;
    }

    /**
     * @param  LedgerDocument  $document
     * @return array<string, mixed>
     */
    private function onRow(array $document): array
    {
        $owed = $this->owed($document['id']);
        $customer = $this->customers[$document['customer']];
        $relation = fn (string $side, array $other, array $relation) => [
            'value' => $relation['value'] / 100,
            'appliedValue' => $relation['applied'] / 100,
            $side => ['documentId' => $other['id'], 'documentTypeId' => OnDocumentType::id($other['type']), 'status' => 1, 'nullified' => $other['cancelled']],
        ];

        return [
            'documentId' => $document['id'],
            'documentTypeId' => OnDocumentType::id($document['type']),
            'documentSetId' => $document['set'],
            'documentSetName' => 'S',
            'number' => $document['number'],
            'date' => $document['date'],
            'expirationDate' => $document['due'],
            'status' => 1,
            'nullified' => $document['cancelled'],
            'ourReference' => $document['reference'],
            'customerId' => $document['customer'],
            'entityVat' => $customer['vat'],
            'entityNumber' => $customer['number'],
            'entityName' => $customer['name'],
            'documentCalculationsMode' => 1,
            'totalValue' => $document['total'] / 100,
            'grossValue' => 0,
            'taxesValue' => 0,
            'reconciledValue' => ($document['total'] - $owed) / 100,
            'remainingReconciledValue' => $owed / 100,
            'products' => array_map(fn (array $line) => [
                'documentProductId' => $line['id'],
                'productId' => $line['product'],
                'name' => $line['name'],
                'summary' => null,
                'qty' => $line['qty'],
                'price' => $line['price'],
                'discount' => 0,
                'exemptionReason' => $line['exemption'],
                'relatedDocumentId' => $line['fromDocument'],
                'relatedDocumentProductId' => $line['fromLine'],
                'taxes' => $line['tax'] === null ? [] : [['taxId' => $line['tax'], 'value' => $line['rate']]],
            ], $document['lines']),
            'relatedWith' => array_map(fn (int $id, array $settled) => $relation('relatedDocument', $this->documents[$id], $settled), array_keys($document['settles']), $document['settles']),
            'relatedIn' => array_values(array_map(
                fn (array $other) => $relation('mainDocument', $other, $other['settles'][$document['id']]),
                array_filter($this->documents, fn (array $other) => isset($other['settles'][$document['id']])),
            )),
        ];
    }

    /**
     * Both platforms, as a dataset.
     *
     * @return array<string, array{string}>
     */
    public static function platforms(): array
    {
        return ['classic' => [ClassicPlatform::KEY], 'on' => [OnPlatform::KEY]];
    }
}
