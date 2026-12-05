<?php

namespace Noop\Moloni\Exceptions;

use Noop\Moloni\Enums\FailureType;
use RuntimeException;

class MoloniException extends RuntimeException
{
    /**
     * @param  array<array-key, mixed>  $errors
     */
    public function __construct(
        string $message,
        public readonly FailureType $type,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    /**
     * Whether the same call may succeed later unchanged, with nothing to reconcile first: Moloni
     * could not be reached (Transient), or the document was being processed by another request
     * (DocumentBeingProcessed, whose type is Validation). Never true for Unknown.
     */
    public function isTransient(): bool
    {
        return $this->type === FailureType::Transient;
    }
}
