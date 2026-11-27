<?php

namespace App\Filament\Resources\Nfses\Pages;

use App\Filament\Resources\Nfses\Actions\EmitirNFSeAction;
use App\Filament\Resources\Nfses\NfseResource;
use App\Filament\Resources\Receivables\ReceivableResource;
use App\Models\Nfse;
use App\Models\Receivable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class InvoicePendingList extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = NfseResource::class;

    protected static ?string $title = 'Pendências de emissão';

    protected string $view = 'filament.resources.nfses.pending';

    private const STATUSES = [
        'sem_nota' => 'Sem nota',
        'em_andamento' => 'Em andamento',
        'com_erro' => 'Com erro',
        'emitida' => 'Emitida',
        'cancelada' => 'Cancelada',
    ];

    private const MONTHS = [
        1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
        5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
        9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
    ];

    public static function canAccess(array $parameters = []): bool
    {
        return NfseResource::canViewAny() && ReceivableResource::canViewAny();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('voltar')
                ->label('Voltar às NFS-e')
                ->icon('heroicon-o-arrow-left')
                ->color('info')
                ->url(NfseResource::getUrl('index')),
        ];
    }

    public function table(Table $table): Table
    {
        [$statusSql, $bindings] = $this->statusExpression();

        return $table
            ->query(fn (): Builder => EmitirNFSeAction::withOriginNotes(
                ReceivableResource::getEloquentQuery()
                    ->select('receivables.*')
                    ->selectRaw("{$statusSql} as situacao_fiscal", $bindings)
                    ->whereHas('contract')
                    ->whereNotNull('numero_parcela')
                    ->whereIn('status', ['pendente', 'pago', 'vencido'])
                    ->with('client'),
                includeContract: true,
            ))
            ->columns([
                TextColumn::make('client.razao_social')->label('Cliente / Contrato')->weight('bold')
                    ->description(fn (Receivable $record): string => 'Contrato '.$record->contract?->numero)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(
                        fn (Builder $matches): Builder => $matches
                            ->whereHas('client', fn (Builder $client) => $client->where('razao_social', 'like', "%{$search}%"))
                            ->orWhereHas('contract', fn (Builder $contract) => $contract->where('numero', 'like', "%{$search}%")),
                    )),
                TextColumn::make('data_vencimento')->label('Vencimento / Parcela')->date('d/m/Y')->sortable()->alignCenter()
                    ->description(fn (Receivable $record): Htmlable => view('filament.resources.nfses.pending-badge', [
                        'label' => 'Parcela '.$record->numero_parcela,
                        'color' => 'gray',
                    ])),
                TextColumn::make('valor')->label('Valor / Pagamento')->money('BRL')->alignCenter()
                    ->description(function (Receivable $record): Htmlable {
                        [$label, $color] = match ($record->status) {
                            'pago' => ['Pago', 'success'],
                            'vencido' => ['Vencido', 'danger'],
                            default => ['Pendente', 'warning'],
                        };

                        return view('filament.resources.nfses.pending-badge', compact('label', 'color'));
                    }),
                TextColumn::make('situacao_fiscal')->label('NFS-e')->badge()->alignCenter()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state])
                    ->color(fn (string $state): string => match ($state) {
                        'emitida' => 'success',
                        'com_erro' => 'danger',
                        'sem_nota', 'em_andamento' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                Filter::make('periodo')->label('Mês de referência')->schema([
                    Select::make('mes')->label('Mês')->options(self::MONTHS)->default(fn (): int => now()->month),
                    TextInput::make('ano')->label('Ano')->integer()->minValue(1900)->maxValue(9999)
                        ->default(fn (): int => now()->year),
                ])->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['mes'] ?? null, fn (Builder $q, $month) => $q->whereMonth('data_vencimento', (int) $month))
                    ->when($data['ano'] ?? null, fn (Builder $q, $year) => $q->whereYear('data_vencimento', (int) $year)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        $month = self::MONTHS[$data['mes'] ?? 0] ?? null;
                        if ($month !== null) {
                            $indicators[] = Indicator::make("Mês: {$month}")->removeField('mes');
                        }
                        if (filled($data['ano'] ?? null)) {
                            $indicators[] = Indicator::make('Ano: '.$data['ano'])->removeField('ano');
                        }

                        return $indicators;
                    }),
                SelectFilter::make('situacao_fiscal')->label('Situação da NFS-e')->options(self::STATUSES)
                    ->default('sem_nota')
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $status) => $q->whereRaw("{$statusSql} = ?", [...$bindings, $status]),
                    )),
                SelectFilter::make('client_id')->label('Cliente')->relationship('client', 'razao_social')->searchable(),
                SelectFilter::make('contract_id')->label('Contrato')->relationship('contract', 'numero')->searchable(),
                SelectFilter::make('status')->label('Pagamento')->options([
                    'pendente' => 'Pendente', 'pago' => 'Pago', 'vencido' => 'Vencido',
                ]),
            ])
            ->recordActions([
                EmitirNFSeAction::make(),
                EmitirNFSeAction::viewAction(),
                Action::make('abrirParcela')->label('Abrir parcela')->icon('heroicon-o-arrow-top-right-on-square')
                    ->visible(fn (Receivable $record): bool => ReceivableResource::canEdit($record))
                    ->url(fn (Receivable $record): string => ReceivableResource::getUrl('edit', ['record' => $record]))
                    ->openUrlInNewTab(),
            ])
            ->recordActionsColumnLabel(new HtmlString('<div style="text-align: center">Ações</div>'))
            ->recordUrl(fn (Receivable $record): ?string => ReceivableResource::canEdit($record)
                ? ReceivableResource::getUrl('edit', ['record' => $record])
                : null, shouldOpenInNewTab: true)
            ->defaultSort('data_vencimento')
            ->striped()
            ->emptyStateHeading('Nenhuma parcela encontrada para os filtros selecionados');
    }

    private function statusExpression(): array
    {
        $notes = Nfse::withTrashed()
            ->where('ambiente', config('asaas.environment') === 'production' ? '1' : '2')
            ->selectRaw("case
                when status = 'cancelada' then 'cancelada'
                when status = 'emitida' or asaas_status = 'PROCESSING_CANCELLATION' then 'emitida'
                when status = 'erro' then 'com_erro'
                else 'em_andamento'
            end")
            ->latest('id')
            ->limit(1);

        $direct = (clone $notes)->whereColumn('nfses.receivable_id', 'receivables.id')
            ->where(fn (Builder $query) => $query->where('provider', 'asaas')->orWhere('status', '!=', 'cancelada'));
        $integral = $notes->whereColumn('nfses.contract_id', 'receivables.contract_id')
            ->whereNull('nfses.receivable_id')
            ->where('status', '!=', 'cancelada')
            ->where(fn (Builder $query) => $query->whereNull('nfses.contract_version_id')
                ->orWhereColumn('nfses.contract_version_id', 'receivables.contract_version_id'));

        return [
            "coalesce(({$direct->toSql()}), ({$integral->toSql()}), 'sem_nota')",
            [...$direct->getBindings(), ...$integral->getBindings()],
        ];
    }
}
