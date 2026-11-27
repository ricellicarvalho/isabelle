<?php

namespace App\Filament\Resources\Nfses\Pages;

use App\Filament\Resources\Nfses\Actions\EmitirNFSeAction;
use App\Filament\Resources\Nfses\NfseResource;
use App\Services\Asaas\Api;
use App\Services\Asaas\Fiscal;
use App\Services\Asaas\IntegrationException;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\View\View as BladeView;

class ListNfses extends ListRecords
{
    protected static string $resource = NfseResource::class;

    public function getBreadcrumbs(): array
    {
        $resource = static::getResource();
        $group = $resource::getNavigationGroup();

        return [
            is_string($group) ? $group : $group?->name,
            $resource::getUrl('index') => $resource::getBreadcrumb(),
            'Listar',
        ];
    }

    public function getTabs(): array
    {
        $query = static::getResource()::getEloquentQuery();
        $tabs = ['todas' => Tab::make('Todas')->badge(fn () => (clone $query)->count())];

        foreach (['emitida' => 'Emitidas', 'erro' => 'Com erro', 'cancelada' => 'Canceladas'] as $status => $label) {
            $tab = Tab::make($label)
                ->badge(fn () => (clone $query)->where('status', $status)->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status));
            if ($status === 'erro') {
                $tab->badgeColor('danger');
            }
            $tabs[$status] = $tab;
        }

        return $tabs;
    }

    public function content(Schema $schema): Schema
    {
        $content = parent::content($schema);

        return $content->components([
            View::make('filament.resources.nfses.sandbox-notice')
                ->visible(fn () => config('asaas.environment') === 'sandbox'),
            ...$content->getComponents(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testarAsaas')
                ->label('Testar conexão com o Asaas')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->visible(fn (): bool => $this->canTestAsaas())
                ->modalHeading('Conexão com o Asaas')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Fechar')
                ->modalContent(function (Fiscal $fiscal): BladeView {
                    abort_unless($this->canTestAsaas(), 403);

                    $environment = config('asaas.environment');
                    $settings = [];
                    $error = null;
                    $portalConfirmedLocally = null;
                    try {
                        $environment = Api::environment();
                        $portalConfirmedLocally = $fiscal->nationalPortalConfirmed();
                        $settings = $fiscal->read();
                    } catch (IntegrationException $exception) {
                        $error = $exception->getMessage();
                    }

                    return view('filament.resources.nfses.asaas-connection', [
                        'environment' => $environment,
                        'settings' => $settings,
                        'error' => $error,
                        'portalConfirmedLocally' => $portalConfirmedLocally,
                    ]);
                }),
            Action::make('pendenciasDeEmissao')
                ->label('Pendências de emissão')
                ->icon('heroicon-o-document-magnifying-glass')
                ->color('info')
                ->visible(fn (): bool => InvoicePendingList::canAccess())
                ->url(fn (): string => NfseResource::getUrl('pending')),
            EmitirNFSeAction::make(standalone: true),
        ];
    }

    private function canTestAsaas(): bool
    {
        return auth()->user()?->hasAnyRole(['super_admin', 'administrador']) ?? false;
    }
}
