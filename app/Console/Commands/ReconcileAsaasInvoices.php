<?php

namespace App\Console\Commands;

use App\Models\Nfse;
use App\Services\Asaas\Api;
use App\Services\Asaas\Invoices;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Services\Asaas\IntegrationException;

class ReconcileAsaasInvoices extends Command
{
    protected $signature = 'nfse:reconcile-asaas {--event= : Concilia apenas o evento indicado}';

    protected $description = 'Processa eventos fiscais do Asaas e concilia solicitações locais';

    public function handle(Invoices $invoices): int
    {
        $environment = Api::environment();
        if (! config("asaas.{$environment}.key")) {
            return self::SUCCESS;
        }

        $notes = Nfse::withTrashed()->where('provider', 'asaas')->where('asaas_environment', $environment);
        $eventId = $this->option('event');
        $events = DB::table('asaas_invoice_events')->where('environment', $environment)->whereNull('processed_at')
            ->when($eventId !== null, fn ($query) => $query->where('event_id', $eventId))
            ->orderByRaw('CASE WHEN checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('checked_at')->orderBy('id')->limit(30)->get();

        foreach ($events as $event) {
            DB::table('asaas_invoice_events')->where('id', $event->id)->update(['checked_at' => now()]);
            $note = (clone $notes)->where(function ($query) use ($event) {
                $query->where('asaas_id', $event->invoice_id);
                if ($event->reference !== null) {
                    $query->orWhere('asaas_reference', $event->reference);
                }
            })->first();

            try {
                if (($note && $invoices->refresh($note, $event->invoice_id))
                    || (! $note && now()->subDay()->gt($event->received_at))) {
                    DB::table('asaas_invoice_events')->where('id', $event->id)->update(['processed_at' => now()]);
                }
            } catch (IntegrationException $exception) {
                $this->warn("Evento fiscal {$event->id} pendente de conciliação.");
                if ($exception->getCode() === 429) {
                    return self::FAILURE;
                }
            }
        }

        if ($eventId !== null) {
            return self::SUCCESS;
        }

        foreach ((clone $notes)->withoutTrashed()->where('asaas_status', 'QUEUED')->oldest()->limit(10)->get() as $note) {
            $invoices->submit($note);
        }

        $retryCutoff = now()->subMinutes(Invoices::AUTHORIZATION_RETRY_MINUTES);
        foreach ($notes->where(function ($query) use ($retryCutoff) {
            $query->where(function ($regular) {
                $regular->where(function ($statuses) {
                    $statuses->whereIn('asaas_status', ['SUBMITTING', 'SCHEDULED', 'SYNCHRONIZED', 'PROCESSING_CANCELLATION'])
                        ->orWhere(fn ($status) => $status->where('asaas_status', 'AUTHORIZED')->whereNotNull('asaas_cancellation_requested_at'));
                })->where(fn ($checked) => $checked->whereNull('asaas_checked_at')
                    ->orWhere('asaas_checked_at', '<', now()->subMinutes(15)));
            })->orWhere(function ($retry) use ($retryCutoff) {
                $retry->where(function ($status) use ($retryCutoff) {
                    $status->where(fn ($scheduled) => $scheduled->where('asaas_status', 'SCHEDULED')
                        ->where('asaas_request->effectiveDate', '>=', today()->toDateString())
                        ->where('asaas_request->authorizationStartedAt', '<=', $retryCutoff->toIso8601String())
                        ->whereNull('asaas_request->authorizationRetriedAt')
                        ->whereNull('asaas_request->manualAuthorizationStartedAt'))
                        ->orWhere(fn ($error) => $error->where('asaas_status', 'ERROR')
                            ->whereBetween('asaas_request->manualAuthorizationStartedAt', [
                                now()->subMinutes(15)->toIso8601String(), $retryCutoff->toIso8601String(),
                            ]));
                })->where(fn ($checked) => $checked->whereNull('asaas_checked_at')
                    ->orWhere('asaas_checked_at', '<=', $retryCutoff));
            });
        })
            ->oldest('asaas_checked_at')->limit(20)->get() as $note) {
            try {
                $invoices->refresh($note);
            } catch (IntegrationException $exception) {
                $this->warn("NFSe local {$note->id} pendente de conciliação.");
                if ($exception->getCode() === 429) {
                    return self::FAILURE;
                }
            }
        }

        return self::SUCCESS;
    }
}
