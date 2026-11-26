<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nfses', function (Blueprint $table) {
            $table->string('provider')->default('geranet');
            $table->string('asaas_environment')->nullable();
            $table->string('asaas_id')->nullable();
            $table->string('asaas_customer_id')->nullable();
            $table->uuid('asaas_reference')->nullable()->unique();
            $table->string('asaas_source')->nullable()->unique();
            $table->string('asaas_status')->nullable();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('nfse_service_code_id')->nullable()->constrained();
            $table->json('asaas_request')->nullable();
            $table->text('asaas_pdf_url')->nullable();
            $table->text('asaas_xml_url')->nullable();
            $table->timestamp('asaas_checked_at')->nullable();
            $table->timestamp('asaas_cancellation_requested_at')->nullable();
            $table->unique(['asaas_environment', 'asaas_id']);
            $table->index(['provider', 'asaas_environment', 'asaas_checked_at'], 'nfses_asaas_reconciliation');
        });

        Schema::table('nfse_service_codes', function (Blueprint $table) {
            $table->json('asaas_sandbox')->nullable();
            $table->json('asaas_production')->nullable();
        });

        Schema::create('asaas_fiscal_snapshots', function (Blueprint $table) {
            $table->string('environment')->primary();
            $table->json('settings');
            $table->timestamp('synced_at');
        });

        Schema::create('asaas_customers', function (Blueprint $table) {
            $table->string('environment');
            $table->string('document', 14);
            $table->string('remote_id')->nullable();
            $table->timestamp('creation_started_at')->nullable();
            $table->primary(['environment', 'document']);
            $table->unique(['environment', 'remote_id']);
        });

        Schema::create('asaas_invoice_events', function (Blueprint $table) {
            $table->id();
            $table->string('environment');
            $table->string('event_id', 160);
            $table->string('event', 80);
            $table->string('invoice_id', 80)->nullable();
            $table->uuid('reference')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->unique(['environment', 'event_id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve os registros fiscais e desative a integração pela configuração.');
    }
};
