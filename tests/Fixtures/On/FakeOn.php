<?php

namespace Noop\Moloni\Tests\Fixtures\On;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\On\OnClient;
use Noop\Moloni\On\OnConnector;

/**
 * Moloni ON answers for tests, keyed by the operation a query names.
 */
final class FakeOn
{
    public const KEY = 'apik:77:fake-secret';

    public const COMPANY = 9;

    /** @var array<string, mixed> The latest answers. */
    private static array $operations = [];

    /** The HTTP client already answering: Http::fake() keeps every fake and runs them all, so a second one would repeat each write. */
    private static ?Factory $answering = null;

    /**
     * @param  array<string, mixed>  $operations  Operation => what `data.{operation}` holds, a full
     *                                            response, or a closure taking the request's variables
     *                                            and returning either.
     */
    public static function answers(array $operations): void
    {
        self::$operations = $operations;
        config(['moloni.on.api_key' => self::KEY]);
        Http::preventStrayRequests();
        $http = app(Factory::class);

        if (self::$answering === $http) {
            return;
        }

        self::$answering = $http;
        Http::fake([OnConnector::URL => function (Request $request) {
            $operation = self::operation($request);
            $answer = self::$operations[$operation] ?? null;
            $answer = $answer instanceof Closure ? $answer(self::body($request)['variables']) : $answer;

            return $answer instanceof PromiseInterface ? $answer : Http::response(['data' => [$operation => $answer]]);
        }]);
    }

    public static function client(): OnClient
    {
        return new OnClient(new OnConnector, fn () => self::COMPANY);
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @return array<string, mixed>
     */
    public static function node(mixed $data, array $errors = []): array
    {
        return ['errors' => $errors, 'data' => $data];
    }

    /**
     * A page of a list, as the requested page and page size cut it.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function pages(array $rows): Closure
    {
        return fn (array $variables) => [
            'errors' => [],
            'data' => array_slice($rows, ($variables['page'] - 1) * $variables['qty'], $variables['qty']),
            'options' => ['pagination' => ['count' => count($rows)]],
        ];
    }

    /**
     * The variables of every request sent for an operation.
     *
     * @return list<array<string, mixed>>
     */
    public static function sent(string $operation): array
    {
        return array_values(Http::recorded(fn (Request $request) => $request->url() === OnConnector::URL && self::operation($request) === $operation)
            ->map(fn (array $pair) => self::body($pair[0])['variables'])
            ->all());
    }

    /**
     * @return array{query: string, variables: array<string, mixed>}
     */
    public static function body(Request $request): array
    {
        return json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function operation(Request $request): string
    {
        preg_match('/\{\s*(\w+)/', self::body($request)['query'], $match);

        return $match[1] ?? '';
    }
}
