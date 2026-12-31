<?php

namespace Noop\Moloni\On;

use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Support\Message;
use Throwable;

/**
 * Moloni ON's GraphQL endpoint. Every query names one operation, whose answer is
 * `data.{operation}`: `{errors, data}` for most, a bare value for a few.
 */
class OnConnector
{
    public const URL = 'https://api.molonion.pt/v1';

    /** Seconds; a larger configured timeout is capped to this, as the issuing job assumes short requests. */
    public const MAX_TIMEOUT = 30;

    public const CONNECT_TIMEOUT = 5;

    private const PAGE_SIZE = 50;

    private const MAX_PAGES = 200;

    /** Codes of a request refused before anything ran. */
    private const NOT_EXECUTED = ['GRAPHQL_PARSE_FAILED', 'GRAPHQL_VALIDATION_FAILED', 'BAD_USER_INPUT'];

    private const NO_ACCESS = 'NO_ACCESS_COMPANY';

    /**
     * The operation's data; null when Moloni ON has nothing (e.g. an unknown document id). Also for
     * the mutations that are safe to repeat, such as queueing a PDF.
     *
     * @param  array<string, mixed>  $variables
     */
    public function read(string $operation, string $query, array $variables = []): mixed
    {
        $node = $this->readNode($operation, $query, $variables);

        return is_array($node) && array_key_exists('errors', $node) ? ($node['data'] ?? null) : $node;
    }

    /**
     * Every row of a list, whose query takes $page and $qty and selects
     * `options { pagination { count } }`. A list that cannot be read to its announced end throws: a
     * missing row could be taken for proof that a document does not exist.
     *
     * @param  array<string, mixed>  $variables
     * @return list<array<string, mixed>>
     */
    public function readAll(string $operation, string $query, string $idField, array $variables = []): array
    {
        $rows = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $node = $this->readNode($operation, $query, [...$variables, 'page' => $page, 'qty' => self::PAGE_SIZE]);
            $data = is_array($node) ? ($node['data'] ?? null) : null;
            $count = is_array($node) ? data_get($node, 'options.pagination.count') : null;

            if (! is_array($data) || ! is_int($count)) {
                throw $this->unexpected($operation);
            }

            $before = count($rows);

            foreach ($data as $row) {
                if (! is_array($row) || ! is_int($row[$idField] ?? null)) {
                    throw $this->unexpected($operation);
                }

                /** @var array<string, mixed> $row */
                $rows[$row[$idField]] = $row;
            }

            if (count($rows) >= $count) {
                return array_values($rows);
            }

            if (count($rows) === $before) {
                throw $this->unexpected($operation);
            }
        }

        throw new MoloniException(Message::get('Moloni kept returning pages for :endpoint.', ['endpoint' => $operation]), FailureType::Transient);
    }

    /**
     * Sends a mutation once and returns the data it answered with. Data means the mutation was
     * applied, whatever `errors` says; the caller checks that it proves what it asked for.
     *
     * A refusal is only believed when Moloni ON says so in one of two ways: the request was not
     * executed, or it was and answered field errors with null data. Anything else is Unknown.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function write(string $operation, string $query, array $variables): array
    {
        $response = $this->send($operation, $query, $variables, FailureType::Unknown);
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $node = is_array($body['data'] ?? null) ? ($body['data'][$operation] ?? null) : null;
        $data = is_array($node) ? ($node['data'] ?? null) : null;

        if (is_array($data) && $data !== []) {
            /** @var array<string, mixed> $data */
            return $data;
        }

        $this->refuseUnauthorised($operation, $response);

        $requestErrors = $this->errors($body['errors'] ?? null);

        if ($response->status() === 400 && ! array_key_exists('data', $body) && $this->wasNotExecuted($requestErrors)) {
            throw new MoloniException(Message::get('Moloni rejected the request to :endpoint.', ['endpoint' => $operation]), FailureType::Validation, $requestErrors);
        }

        $errors = is_array($node) ? $this->errors($node['errors'] ?? null) : [];

        // Errors beside `data` may come from a resolver that failed after the write.
        if ($response->status() === 200 && empty($body['errors']) && is_array($node) && array_key_exists('data', $node) && $data === null && $errors !== []) {
            throw $this->refusal($operation, $errors);
        }

        throw new MoloniException(Message::get('Moloni returned an unexpected response for :endpoint.', ['endpoint' => $operation]), FailureType::Unknown);
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function readNode(string $operation, string $query, array $variables): mixed
    {
        $response = $this->send($operation, $query, $variables, FailureType::Transient);
        $this->refuseUnauthorised($operation, $response);

        $body = $response->json();

        if ($response->clientError() && ! in_array($response->status(), [408, 425, 429], true)) {
            throw new MoloniException(
                Message::get('Moloni rejected the request to :endpoint.', ['endpoint' => $operation]),
                FailureType::Validation,
                $this->errors(is_array($body) ? ($body['errors'] ?? null) : null),
            );
        }

        if ($response->status() !== 200
            || ! is_array($body)
            || ! empty($body['errors'])
            || ! is_array($body['data'] ?? null)
            || ! array_key_exists($operation, $body['data'])) {
            throw $this->unexpected($operation);
        }

        $node = $body['data'][$operation];
        $errors = is_array($node) ? $this->errors($node['errors'] ?? null) : [];

        // Also when some data came along: a partial answer must not pass for a complete one.
        if ($errors !== []) {
            throw $this->refusal($operation, $errors);
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function send(string $operation, string $query, array $variables, FailureType $uncertain): Response
    {
        $key = $this->apiKey();

        if ($key === '') {
            throw new MoloniException(
                Message::get('Moloni denied access to :endpoint.', ['endpoint' => $operation]),
                FailureType::Authentication,
                [['code' => 'missing_api_key', 'description' => 'moloni.on.api_key is not set.']],
            );
        }

        // Encoded here: inside the request, a failure would look like an answer that was lost.
        $body = json_encode(['query' => $query, 'variables' => (object) $variables]);

        if ($body === false) {
            throw new MoloniException(
                Message::get('Moloni rejected the request to :endpoint.', ['endpoint' => $operation]),
                FailureType::Validation,
                [['code' => 'invalid_text', 'description' => 'The data has text that is not valid UTF-8.']],
            );
        }

        try {
            // A followed redirect could send a write twice.
            return Http::withToken($key)
                ->timeout(self::timeout())
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->withoutRedirecting()
                ->acceptJson()
                ->withBody($body, 'application/json')
                ->post(self::URL);
        } catch (StrayRequestException) {
            throw new StrayRequestException(self::URL);
        } catch (Throwable) {
            // Whatever failed, the request may have reached Moloni. The original exception is
            // dropped on purpose: its message can carry the request, with the key.
            throw new MoloniException(Message::get('Could not complete the Moloni request to :endpoint.', ['endpoint' => $operation]), $uncertain);
        }
    }

    /**
     * Whole seconds between 1 and MAX_TIMEOUT: zero would mean "no timeout" to the HTTP client.
     */
    public static function timeout(): int
    {
        $configured = config('moloni.on.timeout') ?? config('moloni.timeout');

        return max(1, min(is_numeric($configured) ? (int) $configured : self::MAX_TIMEOUT, self::MAX_TIMEOUT));
    }

    private function apiKey(): string
    {
        $key = config('moloni.on.api_key');

        return is_string($key) ? trim($key) : '';
    }

    private function refuseUnauthorised(string $operation, Response $response): void
    {
        if (in_array($response->status(), [401, 403], true)) {
            throw new MoloniException(Message::get('Moloni denied access to :endpoint.', ['endpoint' => $operation]), FailureType::Authentication);
        }
    }

    /**
     * @param  non-empty-list<array{code: string, description: string, field?: string}>  $errors
     */
    private function refusal(string $operation, array $errors): MoloniException
    {
        return in_array(self::NO_ACCESS, array_column($errors, 'code'), true)
            ? new MoloniException(Message::get('Moloni denied access to :endpoint.', ['endpoint' => $operation]), FailureType::Authentication, $errors)
            : new MoloniException(Message::get('Moloni rejected the data sent to :endpoint.', ['endpoint' => $operation]), FailureType::Validation, $errors);
    }

    private function unexpected(string $operation): MoloniException
    {
        return new MoloniException(Message::get('Moloni returned an unexpected response for :endpoint.', ['endpoint' => $operation]), FailureType::Transient);
    }

    /**
     * @param  list<array{code: string, description: string, field?: string}>  $errors
     */
    private function wasNotExecuted(array $errors): bool
    {
        return $errors !== [] && array_diff(array_column($errors, 'code'), self::NOT_EXECUTED) === [];
    }

    /**
     * Field errors ({field, msg, code}) and request errors ({message, extensions.code}) in the
     * {code, description[, field]} shape the package stores.
     *
     * @return list<array{code: string, description: string, field?: string}>
     */
    private function errors(mixed $errors): array
    {
        $normalised = [];

        foreach (is_array($errors) ? $errors : [] as $error) {
            $error = is_array($error) ? $error : [];
            $field = $error['field'] ?? null;
            $code = $error['code'] ?? data_get($error, 'extensions.code') ?? $field;
            $description = $error['msg'] ?? $error['message'] ?? null;

            $normalised[] = [
                'code' => $this->redact(is_scalar($code) ? (string) $code : 'unknown'),
                'description' => $this->redact(is_scalar($description) ? (string) $description : 'Moloni ON gave no reason.'),
                ...(is_string($field) ? ['field' => $this->redact($field)] : []),
            ];
        }

        return $normalised;
    }

    /**
     * Without the API key, its secret (the part after the last colon) or any signed token.
     */
    private function redact(string $text): string
    {
        $key = $this->apiKey();
        $text = $key !== '' ? str_replace([$key, rawurlencode($key), (string) last(explode(':', $key))], '[redacted]', $text) : $text;

        return (string) preg_replace('/apik(?::|%3A)[^\s"\']+|eyJ[A-Za-z0-9._-]{20,}/i', '[redacted]', $text);
    }
}
