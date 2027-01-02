# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## 0.3.2 - 2027-01-02

Adds what an application needs to keep its own catalogue of products linked to classic Moloni. There is no migration and no breaking change. Update from 0.3.1 with `composer update noopstudios/laravel-moloni` and restart the workers (`php artisan queue:restart`).

### Added

- `Catalog\MoloniProducts`, for classic Moloni: `find()` reads a product by its id and checks that it is that product and of the configured company, `findByReference()` and `search()` look for products, and `createService()` creates a service in the category given. They return a `Data\CatalogProduct`. With Moloni ON configured they are refused (`Validation`).
- `MoloniCatalog::productCategoryTree()`: every product category, with its `path`. `productCategories()` still lists the top level only.

### Changed

- The settings screen offers subcategories too as the default category, and the readiness check (`moloni:check`) accepts one on classic Moloni.

## 0.3.1 - 2026-12-31

Fixes how lost documents are recovered, on both platforms. Update from 0.3.0 with `composer update noopstudios/laravel-moloni` and restart the workers (`php artisan queue:restart`). There is no migration and no breaking change: no public method, data class, enum case, event, setting or configuration key was removed or changed in an incompatible way. From 0.2, follow [Upgrading from 0.2](#upgrading-from-02) below.

In doubt, the package now leaves a document `unknown` in cases where it adopted one before, and `Moloni::reissue()` refuses one more case; both are described below.

### Fixed

- A document found in Moloni is not adopted while another invoiceable has a lost document, or one still being issued, with the same reference, document set and Moloni customer, that could be its owner. The request becomes `unknown`; once the other one is resolved, `Moloni::reconcile()` settles it. Customers without a tax number, name, address or email share Moloni's generic final consumer, so one order could take the invoice of another, which was then issued again. This only affects projects whose references repeat (`#ABC` and `#abc` are two references). A lost document stops counting once a refusal by Moloni, or looking for it, proves it is not there.
- Whether a document found in Moloni is already recorded, or may be of another request, is read from the primary database: with read replicas, one still behind could hide what another worker had just written.
- A lost credit note is only adopted when the one found in Moloni credits exactly the expected document. One of another invoice of the same customer, with the same reference, document set and total, could be taken for it.
- A document found in Moloni records the Moloni customer it was issued to, also when the request expected another customer with the same tax number. An invoice found by a request that did not know its customer yet, such as a reissue, was left without one: receipts on it were refused ("has no Moloni customer"), and still are on documents an earlier version recovered without it.
- The reissue of a lost document for the same customer keeps the Moloni customer of the lost one to look for it. For a final consumer without a creation date it could stay `unknown` around New Year, as the year is part of the customer number.
- `Moloni::reissue()` refuses (`Validation`) an `unknown` document whose Moloni id is already saved, which could be issued twice. `Moloni::reconcile()` it first: that only reads it from Moloni, and it becomes `issued`.
- A document that was never sent and cannot be looked for (Moloni refuses or does not answer, or the configured company or platform changed) becomes `failed`, no longer `unknown`, when the superseded lost document with its reference is of another invoiceable. With Moloni ON it no longer waits for that one either.

## 0.3.0 - 2026-12-31

Adds Moloni ON. An installation on classic Moloni that uses the package through its public API needs no code change: update, migrate and restart the workers.

### Upgrading from 0.2

1. **Before updating**, still on 0.2, let the queue empty and reconcile every document in `unknown` (`Moloni::reconcile()`) with the company and document sets they were requested with; check in Moloni any that stays `unknown`, and do not reissue it. Never change the company or a document set and then reissue an `unknown` document: 0.2 accepts it, but only looks for the lost document in the new place, and a reissue left in the queue that way can issue the invoice a second time after the update.
2. Require the new version, which `^0.2` does not allow: `composer require noopstudios/laravel-moloni:^0.3 -W`. A project with laravel-commerce must update it at the same time, to a version that allows `^0.3`.
3. Run `php artisan migrate` **before** the new code serves requests or its workers start. It adds `invoice_documents.platform` (`classic` for every existing document) and widens the unique index with it. 0.2 also works on the migrated table, so going back to 0.2 does not need the migration rolled back, but it is only safe while there is no Moloni ON document: 0.2 ignores the platform, and could download or cancel the classic document that has the same id.
4. Rebuild the configuration cache if you use it (`php artisan config:cache`) and restart the workers (`php artisan queue:restart`). The new code can run jobs that 0.2 left in the queue, but see step 1.
5. Run `php artisan moloni:check`.

There is nothing to change in `.env`, in the settings or in a published `config/moloni.php`: the new keys have defaults and only matter for Moloni ON.

If the new code runs before the migration, it issues nothing: requesting a document throws a `QueryException`, and a queued job does not send its document.

### Breaking changes

No public method, data class, enum case, event, setting or configuration key was removed or renamed. These cases behave differently on classic too; check the ones that apply to your project:

| If your project… | Then |
|---|---|
| takes a `failed` reissue to mean that nothing was issued | The reissue of a lost document that cannot be looked for is now `unknown`, not `failed`. Handle it as any other `unknown` document: `Moloni::reconcile()`. |
| reissues an `unknown` document after its company, document set or `invoiceReference()` changed | `Moloni::reissue()` now throws a `MoloniException` (`Validation`). Reconcile the lost document first, with the settings it was requested with. |
| shares a document set with another application, or repeats references | A lost document of a final consumer is only recognised by that customer's own number, and otherwise stays `unknown`. Another customer's document could be taken for it before. Customers without any data share Moloni's generic customer, so this does not tell them apart: one of these documents issued by another application, with the same reference and total, can still be taken for the lost one. |
| builds `Moloni`, `SettingsCheck`, `AdoptDocument` or `ReconcileDocument` with `new`, or extends one with its own constructor | Their constructors changed. Resolve them from the container. |
| calls `InvoiceLine::lineTaxCents()` or `InvoiceData::totalCents()` without a booted Laravel application (a plain PHPUnit test, a script) | They now ask the container for the configured platform and throw a `BindingResolutionException` without it. Boot the application, e.g. with Laravel's `TestCase`. |
| calls or overrides `IssueDocument::handle()` | Its parameters changed. Let the container call it: `app()->call([$job, 'handle'])`, or dispatch the job. |
| extends `DownloadDocumentPdfController` | `__invoke()` now returns `RedirectResponse` or `Response`. On classic it still redirects. |

### Added

- Moloni ON (molonion.pt), with `MOLONI_PLATFORM=on` and `MOLONI_ON_API_KEY` (`moloni.on.api_key`, `moloni.on.timeout`): pro-formas, invoices, invoice-receipts, receipts, credit notes, conversion, cancellation, reconciliation, adoption, PDFs, settings and `moloni:check`, through the same public API. One platform per installation; `classic` stays the default. Not yet proven with a Portuguese company; see the README for that and for what differs (VAT rounding, limits, PDF links, payment dates).
- `invoice_documents.platform`: a document belongs to the platform it was requested on, and every operation on a document of another one is refused.
- `Noop\Moloni\Contracts\Platform`: what a Moloni platform does for the package. `catalogOptions(CatalogList $list)` gives the lists of either platform for a settings screen.
- `Moloni::referenceFor(Invoiceable $invoiceable): string`: the exact reference the package sends for an invoiceable.
- With Moloni ON, a lost document that is not found is only sent again 5 minutes after the lost request; the job waits in the queue. Classic does not wait, as before.

### Changed

On either platform:

- The reissue of a lost document that cannot be looked for (Moloni refuses or does not answer, or the configured company or platform changed) becomes `unknown`, no longer `failed`: failing it let another request issue the same invoice again.
- `Moloni::reissue()` refuses an unknown document whose company, document set or reference is not the one a new document would have: only the new ones were looked for, so the lost one could be issued twice.
- `InvoiceDocument::openForVat()` only returns documents of the configured platform.

Only with Moloni ON:

- `InvoiceData` and `InvoiceLine` totals follow its VAT rounding, which can differ by a cent. On classic they are the same as in 0.2, but they now need a booted application on either platform.
- `Moloni::pdfLink()` throws, as there are no links, and `DownloadPdfAction` serves the PDF through the application.

### Fixed

- Recovering a lost document of a final consumer could take another final consumer's document with the same reference, document set and total. It must now have that customer's own number. Customers without any data share one number, so this did not cover them: 0.3.1 does, between documents of the same installation.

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
