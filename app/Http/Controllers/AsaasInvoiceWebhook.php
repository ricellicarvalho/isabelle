<?php

namespace App\Http\Controllers;

use App\Services\Asaas\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\Asaas\IntegrationException;
use Symfony\Component\HttpFoundation\Response;

class AsaasInvoiceWebhook
{
    public const EVENTS = [
        'INVOICE_CREATED', 'INVOICE_UPDATED', 'INVOICE_SYNCHRONIZED', 'INVOICE_AUTHORIZED',
        'INVOICE_PROCESSING_CANCELLATION', 'INVOICE_CANCELED', 'INVOICE_CANCELLATION_DENIED', 'INVOICE_ERROR',
    ];

    public function __invoke(Request $request): Response
    {
        try {
            $environment = Api::environment();
        } catch (IntegrationException) {
            abort(404);
        }
        $token = config("asaas.{$environment}.webhook_token");
        abort_unless(is_string($token) && strlen($token) >= 32
            && hash_equals($token, (string) $request->header('asaas-access-token')), 401);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 128 * 1024, 413);

        $event = $request->input('event');
        $eventId = $request->input('id');
        abort_unless(is_string($eventId) && $eventId !== '' && strlen($eventId) <= 160
            && is_string($event) && preg_match('/^[A-Z_]{1,80}$/D', $event), 422);

        $supported = in_array($event, self::EVENTS, true);
        $invoiceId = $request->input('invoice.id');
        abort_if($supported && (! is_string($invoiceId) || ! preg_match('/^inv_[A-Za-z0-9]{1,70}$/D', $invoiceId)), 422);
        $reference = $request->input('invoice.externalReference');

        $inserted = DB::table('asaas_invoice_events')->insertOrIgnore([
            'environment' => $environment,
            'event_id' => $eventId,
            'event' => $event,
            'invoice_id' => $supported ? $invoiceId : null,
            'reference' => is_string($reference) && Str::isUuid($reference) ? $reference : null,
            'received_at' => now(),
            'processed_at' => $supported ? null : now(),
        ]);

        if ($supported && $inserted > 0) {
            app()->terminating(fn () => Artisan::call('nfse:reconcile-asaas', ['--event' => $eventId]));
        }

        return response('', 200);
    }
}
