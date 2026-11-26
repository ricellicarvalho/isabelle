<?php

use App\Http\Controllers\AsaasInvoiceWebhook;
use Illuminate\Support\Facades\Route;

Route::post('webhooks/asaas/invoices', AsaasInvoiceWebhook::class)->name('asaas.invoices.webhook');
