<?php

namespace App\Filament\Resources\Nfses\Actions;

use App\Models\Nfse;
use App\Services\Asaas\Invoices;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use App\Services\Asaas\IntegrationException;

class CancelarNFSeAction
{
    public static function make(): Action
    {
        return Action::make('cancelarNfse')
            ->label('Solicitar cancelamento')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (Nfse $record) => $record->isEmitida() && $record->provider === 'asaas' && $record->asaas_status === 'AUTHORIZED'
                && $record->asaas_cancellation_requested_at === null && Gate::allows('update', $record))
            ->requiresConfirmation()
            ->modalHeading('Solicitar cancelamento da NFS-e')
            ->modalDescription('Se o Asaas confirmar o cancelamento, a ação não poderá ser desfeita.')
            ->modalSubmitActionLabel('Solicitar cancelamento')
            ->schema([Textarea::make('motivo')->label('Motivo')->required()->minLength(10)->maxLength(500)])
            ->action(function (array $data, Nfse $record): void {
                Gate::authorize('update', $record);
                try {
                    app(Invoices::class)->cancel($record, $data['motivo']);
                    Notification::make()->title('Solicitação encaminhada ao Asaas')->success()->send();
                } catch (IntegrationException $exception) {
                    Notification::make()->title('Cancelamento sem confirmação')->body($exception->getMessage())->warning()->send();
                }
            });
    }
}
