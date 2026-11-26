<?php

namespace App\Filament\Resources\NfseServiceCodes\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class NfseServiceCodesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tipo_servico')
                    ->label('Código')
                    ->badge()
                    ->color('primary')
                    ->searchable(),

                TextColumn::make('descricao')
                    ->label('Descrição')
                    ->limit(60)
                    ->searchable()
                    ->tooltip(fn (string $state): string => $state),

                TextColumn::make('item_lista_servico')
                    ->label('LC 116/2003')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('codigo_tributacao_nacional')
                    ->label('cTribNac')
                    ->badge()
                    ->color(fn ($state) => blank($state) ? 'danger' : 'success')
                    ->placeholder('⚠ não configurado'),

                TextColumn::make('codigo_tributacao_municipio')
                    ->label('cTribMun')
                    ->placeholder('—'),

                TextColumn::make('aliquota')
                    ->label('ISS % no legado')
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2, ',', '.') . '%'),

                TextColumn::make('asaas_mapping')
                    ->label('Mapeamento Asaas')
                    ->state(function (\App\Models\NfseServiceCode $record): string {
                        $mapping = $record->{'asaas_'.\App\Services\Asaas\Api::environment()} ?? [];
                        try {
                            \App\Services\Asaas\ServiceMapping::validate($mapping);

                            return 'Conferido localmente';
                        } catch (\App\Services\Asaas\IntegrationException) {
                            return 'Mapeamento pendente';
                        }
                    }),

                IconColumn::make('ativo')
                    ->label('Ativo')
                    ->boolean(),
            ])
            ->actions([
                EditAction::make(),
                \Filament\Actions\Action::make('validarCodigoAsaas')
                    ->label('Validar código para o Asaas')
                    ->visible(fn (\App\Models\NfseServiceCode $record) => \Illuminate\Support\Facades\Gate::allows('update', $record))
                    ->action(function (\App\Models\NfseServiceCode $record): void {
                        \Illuminate\Support\Facades\Gate::authorize('update', $record);
                        $mapping = $record->{'asaas_'.\App\Services\Asaas\Api::environment()} ?? [];
                        $code = data_get($mapping, 'taxes.federalServiceTaxCode') ?? $record->codigo_tributacao_nacional;
                        try {
                            $found = app(\App\Services\Asaas\Catalog::class)->federalServiceExists((string) $code);
                            \Filament\Notifications\Notification::make()
                                ->title($found ? 'Código encontrado no catálogo nacional' : 'Código ausente no catálogo nacional')
                                ->body('A consulta ao catálogo confirma a existência do código. A equivalência fiscal e o código municipal exigem conferência.')
                                ->send();
                        } catch (\App\Services\Asaas\IntegrationException $exception) {
                            \Filament\Notifications\Notification::make()->title('Consulta indisponível')
                                ->body($exception->getMessage())->danger()->send();
                        }
                    }),
            ]);
    }
}
