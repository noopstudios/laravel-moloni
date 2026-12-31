<?php

namespace Noop\Moloni\On\Data;

/**
 * One Moloni ON document in full.
 */
final readonly class Document
{
    /**
     * @param  int|null  $netCents  Null on a receipt, as $taxCents.
     * @param  list<DocumentLine>  $lines  Empty on a receipt.
     * @param  list<DocumentRelation>  $origins  The documents this one settles, credits or converts.
     * @param  list<DocumentRelation>  $dependants  The documents that settle, credit or convert this one.
     */
    public function __construct(
        public DocumentHeader $header,
        public ?int $netCents,
        public ?int $taxCents,
        public array $lines,
        public array $origins,
        public array $dependants,
    ) {}
}
