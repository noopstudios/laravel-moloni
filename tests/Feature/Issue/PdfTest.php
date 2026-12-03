<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\MoloniClient;

beforeEach(function () {
    Http::preventStrayRequests();
    useIssueSettings();
});

const PDF_TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJkIjo3MDAxfQ.sig-n_1';

function pdfDocument(): InvoiceDocument
{
    return InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 5, 'document_id' => 7001]);
}

/**
 * Moloni's PDF link for the document, and the download answered by $download.
 */
function fakePdf(mixed $download, string $link = 'https://www.moloni.pt/downloads/?h='.PDF_TOKEN): void
{
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/getPDFLink/*' => ['url' => $link],
        ...($download !== null ? [MoloniClient::PDF_DOWNLOAD_URL.'*' => $download] : []),
    ]);
}

/**
 * @return list<Request>
 */
function pdfDownloads(): array
{
    return array_values(Http::recorded(fn (Request $request) => ! str_starts_with($request->url(), (string) config('moloni.base_url')))
        ->map(fn (array $pair) => $pair[0])
        ->all());
}

function expectNoPdfToken(Throwable $e): void
{
    $haystack = $e instanceof MoloniException ? json_encode($e->errors) : '';
    for ($current = $e; $current !== null; $current = $current->getPrevious()) {
        $haystack .= $current->getMessage();
    }

    expect($haystack)->not->toContain(PDF_TOKEN)
        ->and($haystack)->not->toContain('downloads/?h=');
}

it('downloads the PDF from Moloni with only the token of its link', function () {
    fakePdf(Http::response('%PDF-1.7 bytes', 200, ['Content-Type' => 'application/pdf']));

    expect(Moloni::pdfBytes(pdfDocument()))->toBe('%PDF-1.7 bytes');

    $downloads = pdfDownloads();
    expect($downloads)->toHaveCount(1)
        ->and(strtok($downloads[0]->url(), '?'))->toBe('https://www.moloni.pt/downloads/index.php')
        ->and($downloads[0]->method())->toBe('GET')
        ->and(grantQuery($downloads[0]))->toBe(['action' => 'getDownload', 'h' => PDF_TOKEN, 'd' => '7001', 'e' => '', 'i' => '1'])
        ->and($downloads[0]->hasHeader('Authorization'))->toBeFalse();
});

it('refuses a PDF link that is not Moloni\'s without following it', function (string $link) {
    fakePdf(Http::response('%PDF-1.7', 200), $link);

    $e = catchMoloniException(fn () => Moloni::pdfBytes(pdfDocument()));

    expect($e->type)->toBe(FailureType::Validation)
        ->and(pdfDownloads())->toBe([]);
    expectNoPdfToken($e);
})->with([
    'another host' => 'https://evil.test/downloads/?h='.PDF_TOKEN,
    'a lookalike host' => 'https://www.moloni.pt.evil.test/downloads/?h='.PDF_TOKEN,
    'plain http' => 'http://www.moloni.pt/downloads/?h='.PDF_TOKEN,
    'a port' => 'https://www.moloni.pt:8443/downloads/?h='.PDF_TOKEN,
    'credentials' => 'https://user:pass@www.moloni.pt/downloads/?h='.PDF_TOKEN,
    'no token' => 'https://www.moloni.pt/downloads/',
    'a token with other characters' => 'https://www.moloni.pt/downloads/?h=abc%26d%3D1',
    'a token with a newline' => 'https://www.moloni.pt/downloads/?h=abc%0A',
]);

it('never returns what is not the PDF, nor leaks the token in the failure', function (Closure $download, FailureType $type) {
    fakePdf($download());

    $e = catchMoloniException(fn () => Moloni::pdfBytes(pdfDocument()));

    expect($e->type)->toBe($type);
    expectNoPdfToken($e);
})->with([
    'the HTML download page' => [fn () => Http::response('<a href="index.php?action=getDownload&h='.PDF_TOKEN.'">PDF</a>', 200, ['Content-Type' => 'text/html']), FailureType::Transient],
    'a PDF body sent as HTML' => [fn () => Http::response('%PDF-1.7', 200, ['Content-Type' => 'text/html']), FailureType::Transient],
    'a redirect' => [fn () => Http::response('', 302, ['Location' => 'https://www.moloni.pt/downloads/?h='.PDF_TOKEN]), FailureType::Transient],
    'a server error' => [fn () => Http::response('error '.PDF_TOKEN, 503), FailureType::Transient],
    'a failed connection' => [fn () => fn () => throw new ConnectionException('cURL error 28: timed out for '.MoloniClient::PDF_DOWNLOAD_URL.'?action=getDownload&h='.PDF_TOKEN), FailureType::Transient],
    'a refusal' => [fn () => Http::response('forbidden '.PDF_TOKEN, 403), FailureType::Validation],
    'a PDF above the limit' => [fn () => Http::response('%PDF-1.7', 200, ['Content-Length' => (string) (MoloniClient::MAX_PDF_BYTES + 1)]), FailureType::Validation],
    'a PDF above the limit without a Content-Length' => [fn () => Http::response(str_pad('%PDF-1.7', MoloniClient::MAX_PDF_BYTES + 1), 200, ['Content-Type' => 'application/pdf']), FailureType::Validation],
]);

it('keeps the token out of an unfaked download in tests', function () {
    fakePdf(null);

    $e = catchStrayRequest(fn () => Moloni::pdfBytes(pdfDocument()));

    expect($e->getMessage())->toContain('['.MoloniClient::PDF_DOWNLOAD_URL.']');
    expectNoPdfToken($e);
});

it('asks for the PDF only of an issued document of the configured company', function () {
    Http::fake();
    $other = InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 6, 'document_id' => 7002]);

    expect(catchMoloniException(fn () => Moloni::pdfBytes($other))->type)->toBe(FailureType::Validation);
    Http::assertNothingSent();
});
