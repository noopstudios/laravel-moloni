<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\On\OnConnector;
use Noop\Moloni\Tests\Fixtures\On\FakeOn;

const ON_WRITE = 'mutation($companyId: Int!) { invoiceCreate(companyId: $companyId) { errors { field msg code } data { documentId } } }';
const ON_READ = 'query($companyId: Int!) { document(companyId: $companyId) { errors { field msg code } data { documentId } } }';
const ON_LIST = 'query($page: Int!, $qty: Int!) { documents(options: {pagination: {page: $page, qty: $qty}}) { errors { field msg code } data { documentId } options { pagination { count } } } }';

/**
 * @return array<string, mixed>
 */
function onWrite(): array
{
    return (new OnConnector)->write('invoiceCreate', ON_WRITE, ['companyId' => 9]);
}

function onRead(): mixed
{
    return (new OnConnector)->read('document', ON_READ, ['companyId' => 9]);
}

/**
 * @return array<string, ?string>
 */
function onFieldError(?string $code = null): array
{
    return ['field' => 'date', 'msg' => 'Refused', 'code' => $code];
}

it('posts the query and its variables with the API key as a bearer token', function () {
    FakeOn::answers(['document' => FakeOn::node(['documentId' => 7])]);

    expect(onRead())->toBe(['documentId' => 7]);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.molonion.pt/v1'
        && $request->hasHeader('Authorization', 'Bearer '.FakeOn::KEY)
        && FakeOn::body($request) === ['query' => ON_READ, 'variables' => ['companyId' => 9]]);
});

it('takes a write that answers with data as applied, whatever the errors and status say', function (Closure $response) {
    FakeOn::answers(['invoiceCreate' => $response]);

    expect(onWrite())->toBe(['documentId' => 7]);
    Http::assertSentCount(1);
})->with([
    'plain' => [fn () => FakeOn::node(['documentId' => 7])],
    'with field errors' => [fn () => FakeOn::node(['documentId' => 7], [onFieldError()])],
    'with request errors' => [fn () => Http::response(['errors' => [['message' => 'x']], 'data' => ['invoiceCreate' => FakeOn::node(['documentId' => 7])]])],
    'on a server error' => [fn () => Http::response(['data' => ['invoiceCreate' => FakeOn::node(['documentId' => 7])]], 500)],
]);

it('is unknown, and sent once, when a write may have been applied', function (Closure $response) {
    FakeOn::answers(['invoiceCreate' => $response]);

    expect(catchMoloniException(onWrite(...))->type)->toBe(FailureType::Unknown);
    expect(Http::recorded())->toHaveCount(1);
})->with([
    'server error' => [fn () => Http::response('', 500)],
    'gateway timeout with field errors' => [fn () => Http::response(['data' => ['invoiceCreate' => FakeOn::node(null, [onFieldError()])]], 504)],
    'unreadable body' => [fn () => Http::response('<html>')],
    'empty body' => [fn () => Http::response('')],
    'null data without errors' => [fn () => FakeOn::node(null)],
    'empty data' => [fn () => FakeOn::node([], [onFieldError()])],
    'field errors without a data key' => [fn () => ['errors' => [onFieldError()]]],
    'resolver failure after the write' => [fn () => Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'INTERNAL_SERVER_ERROR']]], 'data' => null])],
    'validation code on a 200' => [fn () => Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'BAD_USER_INPUT']]], 'data' => null])],
    'request errors beside field errors' => [fn () => Http::response(['errors' => [['message' => 'x']], 'data' => ['invoiceCreate' => FakeOn::node(null, [onFieldError()])]])],
    'bad request with an unexplained cause' => [fn () => Http::response(['errors' => [['message' => 'x']]], 400)],
    'bad request with a mixed cause' => [fn () => Http::response(['errors' => [['extensions' => ['code' => 'BAD_USER_INPUT']], ['extensions' => ['code' => 'INTERNAL_SERVER_ERROR']]]], 400)],
    'bad request after execution started' => [fn () => Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'BAD_USER_INPUT']]], 'data' => null], 400)],
    'too many requests' => [fn () => Http::response('', 429)],
    'redirect' => [fn () => Http::response('', 307, ['Location' => 'https://api.molonion.pt/v2'])],
]);

it('is unknown when the connection fails during a write and transient during a read', function () {
    $fail = fn () => throw new ConnectionException('Failed with '.FakeOn::KEY);
    FakeOn::answers(['invoiceCreate' => $fail, 'document' => $fail]);

    $write = catchMoloniException(onWrite(...));
    $read = catchMoloniException(onRead(...));

    expect($write->type)->toBe(FailureType::Unknown)
        ->and($read->type)->toBe(FailureType::Transient)
        ->and($write->getMessage().$read->getMessage())->not->toContain('fake-secret')
        ->and($write->getPrevious())->toBeNull();
});

it('is a validation failure when a write was refused', function (Closure $response, array $errors) {
    FakeOn::answers(['invoiceCreate' => $response]);

    $e = catchMoloniException(onWrite(...));

    expect($e->type)->toBe(FailureType::Validation)->and($e->errors)->toBe($errors);
})->with([
    'field errors' => [fn () => FakeOn::node(null, [onFieldError()]), [['code' => 'date', 'description' => 'Refused', 'field' => 'date']]],
    'malformed request' => [
        fn () => Http::response(['errors' => [['message' => 'Bad', 'extensions' => ['code' => 'GRAPHQL_VALIDATION_FAILED']]]], 400),
        [['code' => 'GRAPHQL_VALIDATION_FAILED', 'description' => 'Bad']],
    ],
]);

it('is an authentication failure when the key or the company is refused', function (Closure $response) {
    FakeOn::answers(['invoiceCreate' => $response, 'document' => $response]);

    expect(catchMoloniException(onWrite(...))->type)->toBe(FailureType::Authentication)
        ->and(catchMoloniException(onRead(...))->type)->toBe(FailureType::Authentication);
})->with([
    '401' => [fn () => Http::response(['status' => 401, 'error' => 'x'], 401)],
    '403' => [fn () => Http::response('', 403)],
    'company' => [fn () => FakeOn::node(null, [onFieldError('NO_ACCESS_COMPANY')])],
]);

it('sends nothing without an API key', function () {
    FakeOn::answers([]);
    config(['moloni.on.api_key' => ' ']);

    expect(catchMoloniException(onWrite(...))->type)->toBe(FailureType::Authentication);
    Http::assertNothingSent();
});

it('never takes a failed read for an empty one', function (Closure $response, FailureType $type) {
    FakeOn::answers(['document' => $response]);

    expect(catchMoloniException(onRead(...))->type)->toBe($type);
})->with([
    'server error' => [fn () => Http::response('', 502), FailureType::Transient],
    'too many requests' => [fn () => Http::response('', 429), FailureType::Transient],
    'unreadable' => [fn () => Http::response('<html>'), FailureType::Transient],
    'operation missing' => [fn () => Http::response(['data' => []]), FailureType::Transient],
    'request errors' => [fn () => Http::response(['errors' => [['message' => 'x']], 'data' => ['document' => FakeOn::node(null)]]), FailureType::Transient],
    'partial data' => [fn () => FakeOn::node(['documentId' => 7], [onFieldError()]), FailureType::Validation],
    'bad request' => [fn () => Http::response(['errors' => [['message' => 'x']]], 400), FailureType::Validation],
]);

it('reads nothing as null and a bare value as it is', function () {
    FakeOn::answers(['document' => FakeOn::node(null)]);
    expect(onRead())->toBeNull();

    FakeOn::answers(['invoiceGetPDF' => true]);
    expect((new OnConnector)->read('invoiceGetPDF', 'mutation { invoiceGetPDF }'))->toBeTrue();
});

it('reads every page of a list', function () {
    $rows = array_map(fn (int $id) => ['documentId' => $id], range(1, 120));
    FakeOn::answers(['documents' => FakeOn::pages($rows)]);

    expect((new OnConnector)->readAll('documents', ON_LIST, 'documentId'))->toBe($rows)
        ->and(array_column(FakeOn::sent('documents'), 'page'))->toBe([1, 2, 3]);
});

it('goes on after a short page while rows are missing', function () {
    FakeOn::answers(['documents' => fn (array $variables) => [
        'errors' => [], 'data' => [['documentId' => $variables['page']]], 'options' => ['pagination' => ['count' => 2]],
    ]]);

    expect((new OnConnector)->readAll('documents', ON_LIST, 'documentId'))->toHaveCount(2);
});

it('refuses a list it cannot read to the end', function (array $node) {
    FakeOn::answers(['documents' => fn () => $node]);

    expect(catchMoloniException(fn () => (new OnConnector)->readAll('documents', ON_LIST, 'documentId'))->type)->toBe(FailureType::Transient);
})->with([
    'null data' => [['errors' => [], 'data' => null, 'options' => ['pagination' => ['count' => 0]]]],
    'no count' => [['errors' => [], 'data' => []]],
    'fewer rows than announced' => [['errors' => [], 'data' => [], 'options' => ['pagination' => ['count' => 3]]]],
    'the same page again' => [['errors' => [], 'data' => [['documentId' => 1]], 'options' => ['pagination' => ['count' => 3]]]],
    'a row without an id' => [['errors' => [], 'data' => [['documentId' => null]], 'options' => ['pagination' => ['count' => 1]]]],
]);

it('keeps the key and signed tokens out of the errors', function () {
    FakeOn::answers(['invoiceCreate' => FakeOn::node(null, [[
        'field' => 'x '.FakeOn::KEY, 'msg' => 'Key '.rawurlencode(FakeOn::KEY).' token eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig', 'code' => 'apik:77:fake',
    ]])]);

    $e = catchMoloniException(onWrite(...));

    expect((string) json_encode($e->errors).$e->getMessage())->not->toContain('fake', 'eyJ');
});

it('keeps the timeout between one second and its cap', function (mixed $configured, int $seconds) {
    config(['moloni.on.timeout' => $configured, 'moloni.timeout' => 12]);

    expect(OnConnector::timeout())->toBe($seconds);
})->with([[null, 12], [0, 1], [90, 30], ['x', 30], [20, 20]]);

it('refuses text it cannot encode, instead of taking it for a lost request', function () {
    FakeOn::answers([]);
    $call = fn (string $method) => catchMoloniException(fn () => (new OnConnector)->{$method}('invoiceCreate', ON_WRITE, ['name' => "Caf\xE9"]));

    expect($call('write')->type)->toBe(FailureType::Validation)
        ->and($call('read')->type)->toBe(FailureType::Validation);
    Http::assertNothingSent();
});

it('keeps the secret of the key out of the errors when it comes alone', function () {
    FakeOn::answers(['invoiceCreate' => FakeOn::node(null, [['field' => 'x', 'msg' => 'Bad fake-secret', 'code' => null]])]);

    expect(catchMoloniException(onWrite(...))->errors[0]['description'])->toBe('Bad [redacted]');
});
