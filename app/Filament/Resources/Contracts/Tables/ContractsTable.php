<?php

namespace App\Filament\Resources\Contracts\Tables;

use App\Filament\Resources\Nfses\Actions\EmitirNFSeAction;
use App\Filament\Resources\Contracts\Actions\RenewContractAction;
use App\Filament\Resources\Contracts\Actions\EditCurrentNr1Action;
use App\Models\Contract;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Forms\Components\DatePicker;
use Illuminate\Database\Eloquent\Builder;
use Filament\Support\Enums\Width;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class ContractsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => EmitirNFSeAction::withOriginNotes($query))
            ->defaultSort('numero', 'asc')
            ->columns([
                EmitirNFSeAction::originColumn(),
                TextColumn::make('numero')
                    ->label('Contrato')
                    ->searchable()
                    ->sortable()
                    ->alignCenter(),

                TextColumn::make('currentVersion.version_number')
                    ->label('Versão')
                    ->formatStateUsing(fn ($state): string => "v{$state}")
                    ->badge()
                    ->color('gray')
                    ->alignCenter(),

                TextColumn::make('client.razao_social')
                    ->label('Cliente')
                    ->searchable()
                    ->sortable()
                    ->limit(35)
                    ->tooltip(fn (string $state): string => $state),

                TextColumn::make('tipo_servico')
                    ->label('Serviço')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'nr1' => 'primary',
                        'palestra' => 'info',
                        'consultoria' => 'warning',
                        'treinamento' => 'success',
                        'outro' => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'nr1' => 'NR-1',
                        'palestra' => 'Palestra',
                        'consultoria' => 'Consultoria',
                        'treinamento' => 'Treinamento',
                        'outro' => 'Outro',
                    })
                    ->alignCenter(),

                TextColumn::make('valor_total')
                    ->label('Valor Total')
                    ->money('BRL')
                    ->sortable(),

                TextColumn::make('quantidade_parcelas')
                    ->label('Parcelas')
                    ->sortable()
                    ->alignCenter(),

                TextColumn::make('data_inicio')
                    ->label('Início')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('data_fim')
                    ->label('Fim')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'rascunho' => 'gray',
                        'ativo' => 'success',
                        'finalizado' => 'info',
                        'cancelado' => 'danger',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'rascunho' => 'Rascunho',
                        'ativo' => 'Ativo',
                        'finalizado' => 'Finalizado',
                        'cancelado' => 'Cancelado',
                    })
                    ->alignCenter(),

                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'rascunho' => 'Rascunho',
                        'ativo' => 'Ativo',
                        'finalizado' => 'Finalizado',
                        'cancelado' => 'Cancelado',
                    ]),

                SelectFilter::make('tipo_servico')
                    ->label('Tipo de Serviço')
                    ->options([
                        'nr1' => 'NR-1',
                        'palestra' => 'Palestra',
                        'consultoria' => 'Consultoria',
                        'treinamento' => 'Treinamento',
                        'outro' => 'Outro',
                    ]),

                SelectFilter::make('client_id')
                    ->label('Cliente')
                    ->relationship('client', 'razao_social')
                    ->searchable()
                    ->preload(),

                Filter::make('periodo_vigencia')
                    ->label('Período de vigência')
                    ->form([
                        DatePicker::make('inicio')->label('Início')->native(false)->displayFormat('d/m/Y'),
                        DatePicker::make('fim')->label('Fim')->native(false)->displayFormat('d/m/Y')->afterOrEqual('inicio'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['inicio'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('data_fim', '>=', $date))
                            ->when($data['fim'] ?? null, fn (Builder $query, $date): Builder => $query->whereDate('data_inicio', '<=', $date));
                    }),
            ])
            ->actions([
                ActionGroup::make([
                    EmitirNFSeAction::make(),
                    EmitirNFSeAction::viewAction(),
                    EditAction::make(),
                    EditCurrentNr1Action::make(),
                    RenewContractAction::make(),

                    Action::make('cancelar')
                        ->label('Cancelar Contrato')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (Contract $record): bool => in_array($record->status, ['rascunho', 'ativo']))
                        ->requiresConfirmation()
                        ->modalHeading(fn (Contract $record): string => "Cancelar Contrato {$record->numero}")
                        ->modalDescription(function (Contract $record): string {
                            $pendentes = $record->receivables()->where('status', 'pendente')->count();

                            $msg = "Você está prestes a cancelar o contrato {$record->numero}.";

                            if ($pendentes > 0) {
                                $msg .= " {$pendentes} parcela(s) pendente(s) vinculada(s) a este contrato também serão canceladas automaticamente.";
                            }

                            $msg .= ' Esta operação não pode ser desfeita.';

                            return $msg;
                        })
                        ->modalSubmitActionLabel('Sim, cancelar contrato')
                        ->modalCancelActionLabel('Voltar')
                        ->action(function (Contract $record): void {
                            $record->update(['status' => 'cancelado']);

                            Notification::make()
                                ->title('Contrato cancelado')
                                ->body("O contrato {$record->numero} foi cancelado com sucesso.")
                                ->success()
                                ->send();
                        }),

                    DeleteAction::make(),
                ])->dropdownWidth(Width::Medium),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    // RN04 - Faturamento em Lote
                    BulkAction::make('faturar')
                        ->label('Faturar (gerar parcelas)')
                        ->icon('heroicon-o-banknotes')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalDescription('Para cada contrato selecionado, garante que as parcelas (Contas a Receber) estejam geradas. Contratos cancelados são ignorados.')
                        ->action(function (Collection $records): void {
                            $contratosFaturados = 0;
                            $parcelasCriadas = 0;

                            foreach ($records as $contract) {
                                /** @var Contract $contract */
                                if ($contract->status === 'cancelado') {
                                    continue;
                                }
                                if ($contract->receivables()->count() > 0) {
                                    continue;
                                }

                                // Ativa o contrato (dispara o Observer que gera parcelas)
                                if ($contract->status !== 'ativo') {
                                    $contract->update(['status' => 'ativo']);
                                } else {
                                    // Status já era ativo mas não há parcelas — força geração
                                    app(\App\Observers\ContractObserver::class)->generateReceivables($contract);
                                }

                                $contratosFaturados++;
                                $parcelasCriadas += $contract->receivables()->count();
                            }

                            Notification::make()
                                ->title("{$contratosFaturados} contrato(s) faturado(s)")
                                ->body("{$parcelasCriadas} parcela(s) gerada(s)")
                                ->success()
                                ->send();
                        }),
                    DeleteBulkAction::make(),
                ])->dropdownWidth(Width::Medium),
            ]);
    }
}
