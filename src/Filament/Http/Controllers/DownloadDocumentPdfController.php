<?php

namespace Noop\Moloni\Filament\Http\Controllers;

use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Policies\InvoiceDocumentPolicy;

/**
 * Redirects to the document's PDF, asking Moloni for the link on each request since Moloni's
 * links expire, or shows it when the platform has no links. What the manager refuses answers 422
 * with its message.
 */
class DownloadDocumentPdfController
{
    public function __invoke(InvoiceDocument $document): RedirectResponse|Response
    {
        abort_unless(InvoiceDocumentPolicy::canManage(Filament::auth()->user()), 403);

        try {
            if (app(Platform::class)->hasPdfLinks()) {
                return redirect()->away(Moloni::pdfLink($document));
            }

            return response(Moloni::pdfBytes($document), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.Str::slug(str_replace('/', '-', $document->document_number ?? $document->reference)).'.pdf"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        } catch (MoloniException $e) {
            abort(422, $e->getMessage());
        }
    }
}
