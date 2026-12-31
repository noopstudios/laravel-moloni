# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

**Run `php artisan migrate` before starting the new code or its workers**, on either platform: the code reads and writes the new column `invoice_documents.platform`. Existing documents become `classic`.

### Added

- Moloni ON (molonion.pt), with `MOLONI_PLATFORM=on` and `MOLONI_ON_API_KEY` (`moloni.on.api_key`, `moloni.on.timeout`): pro-formas, invoices, invoice-receipts, receipts, credit notes, conversion, cancellation, reconciliation, adoption, PDFs, settings and `moloni:check`, through the same public API. One platform per installation; `classic` stays the default. Not yet proven with a Portuguese company; see the README for that and for what differs (VAT rounding, limits, PDF links, payment dates).
- `invoice_documents.platform`: a document belongs to the platform it was requested on, and every operation on a document of another one is refused.
- `Noop\Moloni\Contracts\Platform`: what a Moloni platform does for the package. `catalogOptions(CatalogList $list)` gives the lists of either platform for a settings screen.
- `Moloni::referenceFor(Invoiceable $invoiceable): string`: the exact reference the package sends for an invoiceable.
- With Moloni ON, a lost document that is not found is only sent again 5 minutes after the lost request; the job waits in the queue. Nothing changes on classic.

### Changed

- `InvoiceData` and `InvoiceLine` totals follow the configured platform's VAT rounding (unchanged on classic).
- The reissue of a lost document that cannot be looked for (Moloni refuses or does not answer, or the configured company or platform changed) becomes `unknown`, no longer `failed`, on either platform: failing it let another request issue the same invoice again. Reconcile it.
- `Moloni::reissue()` refuses an unknown document whose company, document set or reference is not the one a new document would have, on either platform: the lost one was only looked for by the new ones, so the lost one could be issued twice. Reconcile it first.
- A lost document of a final consumer is only taken for one found in Moloni with that customer's own number, on either platform; on classic any final consumer's document with the same reference, series and total was taken before. Otherwise it stays `unknown`.
- `InvoiceDocument::openForVat()` only returns documents of the configured platform.
- With Moloni ON, `Moloni::pdfLink()` throws, as there are no links, and `DownloadPdfAction` serves the PDF through the application.

## 0.2.1 - 2026-12-05

No breaking changes for callers. A subclass of `SettingsCheck` that overrides `readiness()` must add the new optional parameter.

### Added

- `moloni.allow_transactions_in_tests` (default `false`): see Changed. When `true`, tests ignore every transaction around `Moloni::cancel()`. It has no effect outside tests (`app()->runningUnitTests()`). The same key in laravel-eupago defaults to `true`.
- `Noop\Moloni\Exceptions\DocumentBeingProcessed`, a `MoloniException` thrown when another request holds the document or its cancellation ("The document … is being processed; try again in a moment."). Its type stays `FailureType::Validation` and its message is unchanged, so existing checks keep working; no `FailureType` case was added, so `match` expressions over it stay exhaustive.
- `MoloniException::isTransient(): bool`: `true` for `FailureType::Transient` and for `DocumentBeingProcessed`. The issuing job's retry check uses it.
- `SettingsCheck::readiness(bool $requireDefaultProduct = false)` and `moloni:check --require-default-product`: also report a missing default product, which lines with neither a product id nor a reference need. Without the argument nothing changes.

### Changed

- In tests, `Moloni::cancel()` no longer counts the transaction that `RefreshDatabase` or `DatabaseTransactions` wraps each test in; a transaction the application opens still throws the `LogicException`. A host test that expected `LogicException` from a bare `cancel()` under one of those traits now reaches Moloni (or the fake). Outside tests, any open transaction is still refused.

## 0.2.0 - 2026-12-03

Breaking: `Moloni::creditNote()` gains a parameter, so a subclass overriding it must follow.

### Added

- `Moloni::adopt(DocumentType $type, int $documentId, ?Model $invoiceable = null)`: records an invoice, invoice-receipt, receipt or credit note that already exists in Moloni as `issued`, without issuing it. Idempotent by (`company_id`, `document_id`). It reads `documents/getOne` and rebuilds the lines in Moloni's order (for later credit notes), the Moloni customer, and the links of receipts and credit notes to documents adopted before them. Documents the package cannot credit safely (discounts, withholding, another currency, several taxes per line, unrecognised credit-note lines) are adopted without crediting, and a document Moloni showed unadopted receipts or credit notes on takes no credit notes until they are adopted. It fires no event and queues nothing.
- `Moloni::adoptKnown(KnownDocument $known, ?Model $invoiceable = null)`: the same without calling Moloni, for environments where the documents do not exist; such rows are read-only for every flow that calls Moloni.
- `InvoiceDocument::adoptionGapCents()`: what Moloni showed settled at adoption less the local links, for import reports.
- `Moloni::pdfBytes(InvoiceDocument $document)`: the signed PDF's bytes, downloaded from Moloni's fixed download address (no redirects, 25 MB cap, the signed link never in an exception).
- `Moloni::creditNote(..., ?string $reason = null)`: a reason sent as the credit note's notes; the Filament credit-note action has an optional "Reason" field.
- PostgreSQL support under `READ COMMITTED`: the suite runs on PostgreSQL (`MOLONI_TEST_DB=pgsql`) and the concurrency tests on MySQL and PostgreSQL, in CI too.

### Changed

- Concurrency tests renamed: `LockingTest`, `ReceiptConcurrencyTest`, `CreditNoteConcurrencyTest`.

## 0.1.2 - 2026-11-21

### Changed

- The "Download PDF" action now opens the PDF in a new tab through a panel route that asks Moloni for the link on click, instead of replacing the panel.

## 0.1.1 - 2026-11-18

### Fixed

- JSON translations are now loaded in `register()`, so hosts that translate before the provider boots (e.g. while registering a Filament panel) get the package strings.
- The "Issue a credit note" action is now hidden once live credit notes cover every line of the document.

## 0.1.0 - 2026-11-13

First release.

### Added

- Issuing of Moloni documents from any Eloquent model implementing `Invoiceable`: invoice, invoice-receipt, pro-forma (and its conversion into an invoice or invoice-receipt), receipt (one receipt for several invoices) and credit note (whole or by line), plus cancel, reissue, retry, reconcile and an on-demand PDF link.
- Documents are recorded first (with a frozen copy of the customer and lines) and issued by a queued job on the `database` connection. A write whose answer is lost leaves the document in `unknown` and is never repeated without reconciliation; one live invoice or invoice-receipt per invoiceable.
- `moloni:recover` (scheduled every five minutes by the package) for documents whose job was lost, and `moloni:check` for the login, the required settings and every configured Moloni id.
- Settings stored with spatie/laravel-settings (company, fiscal zone, document sets, payment methods, maturity dates, default category/unit/product, tax overrides, exemption reasons, VIES behaviour), with their migrations loaded by the package.
- Optional VIES validation behind a replaceable `TaxRule` (`DefaultTaxRule`), with a choice between charging VAT or blocking when VIES is unreachable.
- Optional Filament v5 plugin (`MoloniPlugin`): a settings page fed by cached Moloni lists, a read-only documents resource and reusable document actions, guarded by the `moloni.permissions.manage` and `moloni.permissions.full_admin` abilities. Filament is not required: without it the package installs and issues documents, and the settings are written from code and validated with `moloni:check`.
- Events `DocumentIssued`, `DocumentFailed` and `DocumentVoided`.
- `Moloni::fake()` for host application tests, with `assertIssued()`, `assertNothingIssued()`, `assertIssuedCount()` and `failNext()`.
- Opt-in sandbox suite against a Moloni test company (`vendor/bin/pest --group=sandbox`, see `.env.sandbox.example`).
- README in European Portuguese.

### Notes

#### Differences from the Moloni documentation found against the real API

The sandbox suite (`vendor/bin/pest --group=sandbox`) checks the package against a Moloni test company.

- `creditNotes/insert` accepts a credit note without `expiration_date` and without `maturity_date_id`; Moloni stores it with an empty expiration date. Credit notes no longer send either field, so they no longer need a 0-day maturity date in the settings.

#### Requirements

- PHP `^8.3`, Laravel `^13.0`, spatie/laravel-settings `^3.0`; Filament `^5.0` only for the panel (optional).
- MySQL/MariaDB. Concurrent receipts and credit notes rely on InnoDB locking; PostgreSQL under `REPEATABLE READ` or `SERIALIZABLE` host transactions is not supported for receipts (PostgreSQL under `READ COMMITTED` is supported since the next release).
- Licence: MIT.
