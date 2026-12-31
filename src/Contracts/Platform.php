<?php

namespace Noop\Moloni\Contracts;

/**
 * The Moloni platform this installation issues through (`moloni.platform`), one per installation.
 *
 * The package keeps the fiscal state (rows, locks, insert_sent_at, balances, events, recovery);
 * the platform makes the remote calls and is the only code that knows its payloads, rows, status
 * codes and ids. Resolve it from the container where it is used, never hold it in a singleton: it
 * works with the settings of the current request or job.
 */
interface Platform
{
    /** The value of invoice_documents.platform for the documents it issues. */
    public function key(): string;
}
