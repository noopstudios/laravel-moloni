<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every existing document was issued through classic Moloni. A company and document id only
     * identify a document within its platform. The new unique index exists before the old one is
     * dropped: MySQL cannot roll a schema change back, and the table must never be without one.
     */
    public function up(): void
    {
        Schema::table('invoice_documents', function (Blueprint $table) {
            $table->string('platform', 20)->default('classic');
        });

        Schema::table('invoice_documents', function (Blueprint $table) {
            $table->unique(['platform', 'company_id', 'document_id']);
        });

        Schema::table('invoice_documents', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_documents', function (Blueprint $table) {
            $table->unique(['company_id', 'document_id']);
        });

        Schema::table('invoice_documents', function (Blueprint $table) {
            $table->dropUnique(['platform', 'company_id', 'document_id']);
        });

        Schema::table('invoice_documents', function (Blueprint $table) {
            $table->dropColumn('platform');
        });
    }
};
