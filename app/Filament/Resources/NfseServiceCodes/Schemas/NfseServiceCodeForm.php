<?php

namespace App\Filament\Resources\NfseServiceCodes\Schemas;

use App\Filament\Forms\CurrencyInput;
use App\Services\Asaas\ServiceMapping;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class NfseServiceCodeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Mapeamento de Serviço')
                ->columns(2)
                ->columnSpanFull()
                ->components([
                    TextInput::make('tipo_servico')
                        ->label('Código de Atividade (Prefeitura)')
                        ->required()
                        ->maxLength(10)
                        ->placeholder('Ex: 0415, 0802, 1701')
                        ->helperText('Código de 4 dígitos conforme tabela da Prefeitura de Gurupi-TO')
                        ->columnSpanFull(),

                    TextInput::make('descricao')
                        ->label('Descrição do Serviço')
                        ->required()
                        ->maxLength(500)
                        ->columnSpanFull(),

                    TextInput::make('item_lista_servico')
                        ->label('Item LC 116/2003 (legado)')
                        ->maxLength(10)
                        ->placeholder('Ex: 4.15, 8.02, 17.01')
                        ->helperText('Código federal com ponto — derivado do código da prefeitura (0415 → 4.15)'),

                    TextInput::make('codigo_tributacao_municipio')
                        ->label('Código Tributação Municipal (cTribMun)')
                        ->maxLength(20)
                        ->placeholder('Ex: 415, 802, 701')
                        ->helperText('3 dígitos — padrão [0-9]{3} exigido pelo município'),

                    TextInput::make('codigo_tributacao_nacional')
                        ->label('Código Tributação Nacional (cTribNac)')
                        ->maxLength(6)
                        ->placeholder('Ex: 170101')
                        ->helperText('6 dígitos — obter com Geranet ou portal SPED NFS-e para cada serviço'),

                    TextInput::make('aliquota')
                        ->label('Alíquota ISS (%) no legado')
                        ->numeric()
                        ->step(0.01)
                        ->minValue(0)
                        ->maxValue(100)
                        ->suffix('%')
                        ->dehydrateStateUsing(fn ($state) => filled($state) ? str_replace(',', '.', (string) $state) : null)
                        ->helperText('Use ponto como separador decimal (ex: 2.01)'),

                    TextInput::make('codigo_cnae')
                        ->label('Código CNAE')
                        ->maxLength(10)
                        ->placeholder('Ex: 7020400'),

                    Toggle::make('ativo')
                        ->label('Ativo')
                        ->default(true),
                ]),
            self::asaas('sandbox', 'Sandbox'),
            self::asaas('production', 'Produção'),
        ]);
    }

    private static function asaas(string $environment, string $label): Section
    {
        $prefix = "asaas_{$environment}";
        $approved = fn (Get $get): bool => (bool) $get("{$prefix}.approved");
        $fields = [
            Toggle::make("{$prefix}.approved")->label('Mapeamento conferido pela contabilidade')
                ->live()->helperText('Marque para habilitar o serviço para emissão. Os campos com * são exigidos nessa etapa.'),
            TextInput::make("{$prefix}.code")->label('Código de serviço no Asaas')->maxLength(40)
                ->placeholder('Ex.: 1714 ou 01.01.01.001')->inputMode('decimal')->regex('/^[0-9]+(?:\.[0-9]+)*$/D')
                ->required($approved)->markAsRequired(),
            TextInput::make("{$prefix}.name")->label('Nome do serviço municipal no Asaas')->maxLength(255)
                ->placeholder('Ex.: Arbitragem de qualquer espécie, inclusive jurídica.'),
            CurrencyInput::make("{$prefix}.deductions")->label('Deduções (R$)')
                ->required($approved)->markAsRequired()
                ->helperText('Informe 0,00 se não houver deduções.'),
            TextInput::make("{$prefix}.taxes.federalServiceTaxCode")->label('Código de Tributação Nacional')
                ->placeholder('Ex.: 010101')->mask('999999')->inputMode('numeric')->regex('/^[0-9]{6}$/D')
                ->required($approved)->markAsRequired()
                ->helperText('Use os seis dígitos do código nacional confirmado para o serviço.'),
            TextInput::make("{$prefix}.taxes.nbsCode")->label('Código NBS')->maxLength(20)->trim()
                ->placeholder('Ex.: 1.2301.99.00')->inputMode('decimal')->regex('/^[0-9]+(?:\.[0-9]+)*$/D'),
            TextInput::make("{$prefix}.taxes.taxSituationCode")->label('Situação tributária IBS/CBS')
                ->placeholder('Ex.: 011')->mask('999')->inputMode('numeric')->regex('/^[0-9]{3}$/D'),
            TextInput::make("{$prefix}.taxes.taxClassificationCode")->label('Classificação tributária IBS/CBS')
                ->placeholder('Ex.: 011001')->mask('999999')->inputMode('numeric')->regex('/^[0-9]{6}$/D'),
            TextInput::make("{$prefix}.taxes.operationIndicatorCode")->label('Indicador de operação')
                ->placeholder('Ex.: 020101')->mask('999999')->inputMode('numeric')->regex('/^[0-9]{6}$/D'),
            TextInput::make("{$prefix}.taxes.pisCofinsTaxStatus")->label('Situação PIS/COFINS')->maxLength(80)
                ->placeholder('Ex.: STANDARD_TAXABLE_OPERATION')->regex('/^[A-Z_]+$/D')
                ->helperText('Informe a situação aplicável ao regime normal.'),
        ];
        foreach ([...ServiceMapping::RATES, 'operationPis', 'operationCofins'] as $rate) {
            $field = TextInput::make("{$prefix}.taxes.{$rate}")->label(match ($rate) {
                'operationPis' => 'PIS da operação',
                'operationCofins' => 'COFINS da operação',
                default => strtoupper($rate),
            })->numeric()->minValue(0)->maxValue(100)->suffix('%')->placeholder('Ex.: 0.00')
                ->helperText('Use ponto decimal. Informe zero quando não houver incidência ou retenção aplicável.');

            if (in_array($rate, ServiceMapping::RATES, true)) {
                $field->required($approved)->markAsRequired();
            }

            $fields[] = $field;
        }

        return Section::make("Asaas · {$label}")
            ->description('Preencha com os dados aprovados para o Portal Nacional. A retenção do ISS é definida por nota, conforme o tomador e a operação.')
            ->columns(3)->columnSpanFull()->collapsed($environment !== 'sandbox')->components($fields);
    }
}
