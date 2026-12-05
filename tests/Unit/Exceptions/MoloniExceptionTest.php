<?php

use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\DocumentBeingProcessed;
use Noop\Moloni\Exceptions\MoloniException;

it('is transient only when Moloni could not be reached', function (FailureType $type, bool $transient) {
    expect((new MoloniException('Failed.', $type))->isTransient())->toBe($transient);
})->with([
    'validation' => [FailureType::Validation, false],
    'authentication' => [FailureType::Authentication, false],
    'transient' => [FailureType::Transient, true],
    'unknown' => [FailureType::Unknown, false],
]);

it('keeps a document being processed a Validation, with its message, but transient', function () {
    $e = new DocumentBeingProcessed('FT A/12');

    expect($e)->toBeInstanceOf(MoloniException::class)
        ->and($e->type)->toBe(FailureType::Validation)
        ->and($e->errors)->toBe([])
        ->and($e->isTransient())->toBeTrue()
        ->and($e->getMessage())->toBe('The document FT A/12 is being processed; try again in a moment.');
});

it('says a document is being processed in Portuguese', function () {
    app()->setLocale('pt');

    expect((new DocumentBeingProcessed('FT A/12'))->getMessage())
        ->toBe('O documento FT A/12 está a ser processado; tente novamente daqui a pouco.');
});
