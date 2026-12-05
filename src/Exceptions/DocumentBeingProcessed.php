<?php

namespace Noop\Moloni\Exceptions;

use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Support\Message;

/**
 * A refusal because another request holds the document: its issuing job, a retry, a reissue, a
 * reconciliation or its cancellation. Nothing was sent to Moloni and nothing changed, so the same
 * call may succeed in a moment. Its type stays Validation, as before this class existed, so code
 * that compares the type keeps working; tell it apart with instanceof or isTransient().
 */
final class DocumentBeingProcessed extends MoloniException
{
    /**
     * @param  string  $reference  The document's number or package reference, as shown in the message.
     */
    public function __construct(string $reference)
    {
        parent::__construct(Message::get('The document :reference is being processed; try again in a moment.', ['reference' => $reference]), FailureType::Validation);
    }

    public function isTransient(): bool
    {
        return true;
    }
}
