<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Support\FiscalDocument;
use App\Models\Client;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Support\RawJs;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\HtmlString;

class ClientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('tabs')
                    ->tabs([
                        Tab::make('Dados Cadastrais')
                            ->icon(Heroicon::BuildingOffice)
                            ->components([
                                Section::make('Identificação')
                                    ->columns(2)
                                    ->components([
                                        Select::make('tipo_pessoa')
                                            ->label('Tipo de Pessoa')
                                            ->options([
                                                'pj' => 'Pessoa Jurídica',
                                                'pf' => 'Pessoa Física',
                                                'caepf' => 'CAEPF',
                                            ])
                                            ->default('pj')
                                            ->required()
                                            ->native(false)
                                            ->live(),

                                        TextInput::make('cnpj_cpf')
                                            ->label(fn (Get $get): string => match ($get('tipo_pessoa')) {
                                                'pf' => 'CPF',
                                                'caepf' => 'CAEPF',
                                                default => 'CNPJ',
                                            })
                                            ->mask(fn (Get $get) => match ($get('tipo_pessoa')) {
                                                'pf' => '999.999.999-99',
                                                'caepf' => RawJs::make(<<<'JS'
                                                    $input.replace(/\D/g, '').length <= 11
                                                        ? '999.999.999-99'
                                                        : '99.999.999/9999-99'
                                                JS),
                                                default => '99.999.999/9999-99',
                                            })
                                            ->placeholder(fn (Get $get): string => match ($get('tipo_pessoa')) {
                                                'pf' => '000.000.000-00',
                                                'caepf' => 'Digite o CPF ou CNPJ vinculado ao CAEPF',
                                                default => '00.000.000/0000-00',
                                            })
                                            ->maxLength(fn (Get $get): int => match ($get('tipo_pessoa')) {
                                                'pf' => 14,
                                                'caepf' => 18,
                                                default => 18,
                                            })
                                            ->required()
                                            ->rule(function (Get $get): \Closure {
                                                return function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                                    $personType = $get('tipo_pessoa');

                                                    if (! FiscalDocument::isValid($value)) {
                                                        $fail('Informe um CPF ou CNPJ válido.');

                                                        return;
                                                    }

                                                    if (! FiscalDocument::isCompatibleWithPersonType($value, $personType)) {
                                                        $fail(match ($personType) {
                                                            'pf' => 'Pessoa Física deve possuir um CPF.',
                                                            'pj' => 'Pessoa Jurídica deve possuir um CNPJ.',
                                                            default => 'CAEPF deve possuir um CPF ou CNPJ válido.',
                                                        });
                                                    }
                                                };
                                            })
                                            ->unique(ignoreRecord: true),

                                        TextInput::make('razao_social')
                                            ->label(fn (Get $get): string => match ($get('tipo_pessoa')) {
                                                'pf' => 'Nome',
                                                'caepf' => 'Nome ou Razão Social',
                                                default => 'Razão Social',
                                            })
                                            ->required()
                                            ->maxLength(255)
                                            ->columnSpanFull(),

                                        TextInput::make('nome_fantasia')
                                            ->label('Nome Fantasia')
                                            ->maxLength(255)
                                            ->hidden(fn (Get $get): bool => $get('tipo_pessoa') === 'caepf'),

                                        TextInput::make('inscricao_estadual')
                                            ->label('Inscrição Estadual')
                                            ->maxLength(255)
                                            ->hidden(fn (Get $get): bool => in_array($get('tipo_pessoa'), ['pf', 'caepf'])),

                                        TextInput::make('inscricao_municipal')
                                            ->label('Inscrição Municipal')
                                            ->maxLength(255)
                                            ->hidden(fn (Get $get): bool => in_array($get('tipo_pessoa'), ['pf', 'caepf'])),

                                        Select::make('status')
                                            ->label('Status')
                                            ->options([
                                                'ativo' => 'Ativo',
                                                'inativo' => 'Inativo',
                                            ])
                                            ->default('ativo')
                                            ->required()
                                            ->native(false),
                                    ]),
                            ]),

                        Tab::make('Endereço')
                            ->icon(Heroicon::MapPin)
                            ->components([
                                Section::make('Endereço')
                                    ->columns(2)
                                    ->components([
                                        TextInput::make('cep')
                                            ->label('CEP')
                                            ->required()
                                            ->regex('/^[0-9]{5}-?[0-9]{3}$/D')
                                            ->validationMessages(['regex' => 'Informe um CEP com 8 dígitos.'])
                                            ->mask('99999-999')
                                            ->maxLength(9)
                                            ->placeholder('00000-000')
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                                self::buscarCep($state, $set);
                                            })
                                            ->suffixAction(
                                                \Filament\Actions\Action::make('buscarCep')
                                                    ->icon(Heroicon::MagnifyingGlass)
                                                    ->tooltip('Buscar CEP')
                                                    ->action(function (Get $get, Set $set): void {
                                                        self::buscarCep($get('cep'), $set);
                                                    })
                                            ),

                                        TextInput::make('endereco')
                                            ->label('Logradouro')
                                            ->required()
                                            ->maxLength(255),

                                        TextInput::make('numero')
                                            ->label('Número')
                                            ->required()
                                            ->maxLength(20),

                                        TextInput::make('complemento')
                                            ->label('Complemento')
                                            ->maxLength(255),

                                        TextInput::make('bairro')
                                            ->label('Bairro')
                                            ->required()
                                            ->maxLength(255),

                                        Select::make('uf')
                                            ->label('UF')
                                            ->options(self::ufs())
                                            ->searchable()
                                            ->native(false)
                                            ->live()
                                            ->afterStateUpdated(function (Set $set): void {
                                                $set('cidade', null);
                                                $set('municipio_ibge', null);
                                            }),

                                        Select::make('cidade')
                                            ->label('Cidade')
                                            ->options(function (Get $get, ?string $state): array {
                                                $nomes = array_keys(self::municipiosPorUf($get('uf')));
                                                $cidades = array_combine($nomes, $nomes);

                                                // Inclui o valor atual para não perder dados legados
                                                if (filled($state) && ! isset($cidades[$state])) {
                                                    $cidades[$state] = $state;
                                                }

                                                return $cidades;
                                            })
                                            ->searchable()
                                            ->native(false)
                                            ->live()
                                            ->afterStateUpdated(fn (?string $state, Get $get, Set $set) =>
                                                $set('municipio_ibge', self::codigoMunicipio($get('uf'), $state))),

                                        Select::make('iss_substituto_gurupi')
                                            ->label('Substituto tributário de ISS em Gurupi')
                                            ->boolean('Sim', 'Não', 'Não confirmado')
                                            ->helperText(fn (?Client $record) => $record?->issRetentionHint()
                                                ?? 'Confirme o enquadramento do tomador com a contabilidade.'),

                                        TextInput::make('municipio_ibge')
                                            ->label('Código IBGE do Município')
                                            ->mask('9999999')
                                            ->regex('/^[0-9]{7}$/D')
                                            ->placeholder('1709500')
                                            ->helperText('Preenchido pela cidade e UF ou pelo CEP. Se a consulta estiver indisponível, informe os sete dígitos manualmente.')
                                            ->afterStateHydrated(function (TextInput $component, Get $get, ?string $state): void {
                                                if (blank($state)) {
                                                    $component->state(self::codigoMunicipio($get('uf'), $get('cidade')));
                                                }
                                            }),
                                    ]),
                            ]),

                        Tab::make('Contato')
                            ->icon(Heroicon::Phone)
                            ->components([
                                Section::make('Informações de Contato')
                                    ->columns(2)
                                    ->components([
                                        TextInput::make('contato_nome')
                                            ->label('Nome do Contato')
                                            ->maxLength(255)
                                            ->helperText(new HtmlString('<span style="color:#dc2626;">(Responsável pelas documentações)</span>')),

                                        TextInput::make('email')
                                            ->label('E-mail')
                                            ->required()
                                            ->email()
                                            ->rule('email:rfc,dns')
                                            ->maxLength(255)
                                            ->validationMessages([
                                                'email' => 'Informe um endereço de e-mail válido.',
                                                'email:rfc,dns' => 'E-mail inválido ou domínio não encontrado.',
                                            ])
                                            ->helperText(new HtmlString('<span style="color:#dc2626;">(E-mail do responsável pelas documentações)</span>')),

                                        TextInput::make('contato_financeiro_nome')
                                            ->label('Nome do Contato (Responsável pelo Financeiro)')
                                            ->maxLength(255),

                                        TextInput::make('contato_financeiro_email')
                                            ->label('E-mail (Responsável pelo Financeiro)')
                                            ->email()
                                            ->rule('email:rfc,dns')
                                            ->maxLength(255)
                                            ->validationMessages([
                                                'email' => 'Informe um endereço de e-mail válido.',
                                                'email:rfc,dns' => 'E-mail inválido ou domínio não encontrado.',
                                            ]),
                                    ]),

                                Section::make('Telefones')
                                    ->icon(Heroicon::Phone)
                                    ->iconColor('primary')
                                    ->components([
                                        Repeater::make('telefones')
                                            ->label('')
                                            ->schema([
                                                Select::make('tipo')
                                                    ->label('Tipo')
                                                    ->options([
                                                        'celular' => '📱 Celular',
                                                        'fixo' => '📞 Fixo',
                                                        'whatsapp' => '💬 WhatsApp',
                                                        'trabalho' => '🏢 Trabalho',
                                                        'recado' => '📝 Recado',
                                                    ])
                                                    ->native(false)
                                                    ->default('celular'),

                                                TextInput::make('numero')
                                                    ->label('Número')
                                                    ->mask(RawJs::make(<<<'JS'
                                                        $input.replace(/\D/g, '').length > 10
                                                            ? '(99) 99999-9999'
                                                            : '(99) 9999-9999'
                                                    JS))
                                                    ->placeholder('(00) 00000-0000')
                                                    ->maxLength(15)
                                                    ->dehydrateStateUsing(fn (?string $state): ?string => $state ? preg_replace('/\D/', '', $state) : null)
                                                    ->formatStateUsing(function (?string $state): ?string {
                                                        if (! $state) {
                                                            return null;
                                                        }
                                                        $digits = preg_replace('/\D/', '', $state);

                                                        return match (strlen($digits)) {
                                                            11 => preg_replace('/(\d{2})(\d{5})(\d{4})/', '($1) $2-$3', $digits),
                                                            10 => preg_replace('/(\d{2})(\d{4})(\d{4})/', '($1) $2-$3', $digits),
                                                            default => $state,
                                                        };
                                                    }),
                                            ])
                                            ->columns(2)
                                            ->defaultItems(1)
                                            ->addActionLabel('Adicionar telefone')
                                            ->reorderable()
                                            ->extraAttributes([
                                                'class' => 'bg-gray-50 dark:bg-white/5 rounded-xl p-4 ring-1 ring-gray-950/5 dark:ring-white/10',
                                            ]),
                                    ]),
                            ]),

                        Tab::make('NR-1')
                            ->icon(Heroicon::ClipboardDocumentCheck)
                            ->visible(false)
                            ->components([
                                // --- Status + Progresso (topo) ---
                                Section::make('Status de Conformidade')
                                    ->icon(Heroicon::ShieldCheck)
                                    ->iconColor('primary')
                                    ->compact()
                                    ->columns(2)
                                    ->components([
                                        Select::make('nr1_status')
                                            ->label('Status NR-1')
                                            ->options([
                                                'pendente' => 'Pendente',
                                                'em_andamento' => 'Em Andamento',
                                                'regularizada' => 'Regularizada',
                                                'finalizada' => 'Finalizada',
                                            ])
                                            ->default('pendente')
                                            ->disabled()
                                            ->dehydrated()
                                            ->native(false)
                                            ->helperText('Calculado automaticamente conforme as etapas.'),

                                        Placeholder::make('nr1_progresso')
                                            ->label('Progresso')
                                            ->content(function (Get $get): HtmlString {
                                                $etapas = ['etapa1', 'etapa2', 'etapa3', 'etapa4', 'etapa5'];
                                                $checklist = $get('nr1_checklist') ?? [];
                                                $done = count(array_filter($etapas, fn ($e) => ! empty($checklist[$e])));
                                                $pct = (int) round(($done / count($etapas)) * 100);

                                                $color = match (true) {
                                                    $pct === 100 => '#22c55e',
                                                    $pct >= 60 => '#8b5cf6',
                                                    $pct > 0 => '#f59e0b',
                                                    default => '#e5e7eb',
                                                };

                                                return new HtmlString(
                                                    '<div style="margin-top: 6px;">'
                                                    .'<div style="display:flex; align-items:center; gap:10px; margin-bottom:4px;">'
                                                    .'<span style="font-size:1.25rem; font-weight:700; color:'.$color.';">'.$pct.'%</span>'
                                                    .'<span style="color:#6b7280; font-size:0.85rem;">'.$done.' de 5 etapas</span>'
                                                    .'</div>'
                                                    .'<div style="width:100%; height:8px; background:#e5e7eb; border-radius:9999px; overflow:hidden;">'
                                                    .'<div style="width:'.$pct.'%; height:100%; background:'.$color.'; border-radius:9999px; transition:width 0.4s ease;"></div>'
                                                    .'</div>'
                                                    .'</div>'
                                                );
                                            }),
                                    ]),

                                // --- Checklist de Etapas ---
                                Section::make('Checklist de Conformidade NR-1')
                                    ->description('Marque cada etapa conforme concluída. Etapas 1-3 = Em Andamento | 1-4 = Regularizada | 1-5 = Finalizada.')
                                    ->icon(Heroicon::ListBullet)
                                    ->iconColor('primary')
                                    ->columns(1)
                                    ->components([
                                        // Etapa 1
                                        Section::make('Etapa 1: Encontro')
                                            ->icon(Heroicon::UserGroup)
                                            ->iconColor(fn (Get $get): string => ! empty($get('nr1_checklist.etapa1')) ? 'success' : 'gray')
                                            ->compact()
                                            ->columns(3)
                                            ->components([
                                                Toggle::make('nr1_checklist.etapa1')
                                                    ->label(new HtmlString('<span class="inline-flex items-center gap-1"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-success-600" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 111.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>Concluída</span>'))
                                                    ->live()
                                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalcularStatus($get, $set)),

                                                Select::make('nr1_checklist.etapa1_tipo')
                                                    ->label('Modalidade')
                                                    ->options([
                                                        'presencial' => 'Presencial',
                                                        'online' => 'Online',
                                                    ])
                                                    ->native(false)
                                                    ->placeholder('Selecione'),

                                                DatePicker::make('nr1_checklist.etapa1_data')
                                                    ->label('Data')
                                                    ->native(false)
                                                    ->displayFormat('d/m/Y'),
                                            ]),

                                        // Etapa 2
                                        Section::make('Etapa 2: Avaliação dos Riscos Psicossociais')
                                            ->icon(Heroicon::MagnifyingGlass)
                                            ->iconColor(fn (Get $get): string => ! empty($get('nr1_checklist.etapa2')) ? 'success' : 'gray')
                                            ->compact()
                                            ->columns(2)
                                            ->components([
                                                Toggle::make('nr1_checklist.etapa2')
                                                    ->label(new HtmlString('<span class="inline-flex items-center gap-1"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-success-600" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 111.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>Concluída</span>'))
                                                    ->live()
                                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalcularStatus($get, $set)),

                                                DatePicker::make('nr1_checklist.etapa2_data')
                                                    ->label('Data')
                                                    ->native(false)
                                                    ->displayFormat('d/m/Y'),
                                            ]),

                                        // Etapa 3
                                        Section::make('Etapa 3: Relatório Diagnóstico (DPRS)')
                                            ->icon(Heroicon::DocumentChartBar)
                                            ->iconColor(fn (Get $get): string => ! empty($get('nr1_checklist.etapa3')) ? 'success' : 'gray')
                                            ->compact()
                                            ->columns(2)
                                            ->components([
                                                Toggle::make('nr1_checklist.etapa3')
                                                    ->label(new HtmlString('<span class="inline-flex items-center gap-1"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-success-600" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 111.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>Concluída</span>'))
                                                    ->live()
                                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalcularStatus($get, $set)),

                                                DatePicker::make('nr1_checklist.etapa3_data')
                                                    ->label('Data')
                                                    ->native(false)
                                                    ->displayFormat('d/m/Y'),
                                            ]),

                                        // Etapa 4
                                        Section::make('Etapa 4: Matriz de Risco (Segurança do Trabalho)')
                                            ->icon(Heroicon::ShieldExclamation)
                                            ->iconColor(fn (Get $get): string => ! empty($get('nr1_checklist.etapa4')) ? 'success' : 'gray')
                                            ->compact()
                                            ->columns(2)
                                            ->components([
                                                Toggle::make('nr1_checklist.etapa4')
                                                    ->label(new HtmlString('<span class="inline-flex items-center gap-1"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-success-600" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 111.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>Concluída</span>'))
                                                    ->live()
                                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalcularStatus($get, $set)),

                                                DatePicker::make('nr1_checklist.etapa4_data')
                                                    ->label('Data')
                                                    ->native(false)
                                                    ->displayFormat('d/m/Y'),
                                            ]),

                                        // Etapa 5
                                        Section::make('Etapa 5: Devolutiva')
                                            ->icon(Heroicon::ChatBubbleLeftRight)
                                            ->iconColor(fn (Get $get): string => ! empty($get('nr1_checklist.etapa5')) ? 'success' : 'gray')
                                            ->compact()
                                            ->columns(2)
                                            ->components([
                                                Toggle::make('nr1_checklist.etapa5')
                                                    ->label(new HtmlString('<span class="inline-flex items-center gap-1"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-success-600" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 111.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>Concluída</span>'))
                                                    ->live()
                                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalcularStatus($get, $set)),

                                                DatePicker::make('nr1_checklist.etapa5_data')
                                                    ->label('Data')
                                                    ->native(false)
                                                    ->displayFormat('d/m/Y'),
                                            ]),
                                    ]),

                                Section::make('Observações')
                                    ->components([
                                        Textarea::make('observacoes')
                                            ->label('Observações')
                                            ->rows(4)
                                            ->columnSpanFull(),
                                    ]),
                            ]),

                        Tab::make('Portal do Cliente')
                            ->icon(Heroicon::GlobeAlt)
                            ->components([
                                Section::make('Acesso à Documentação')
                                    ->icon(Heroicon::LockClosed)
                                    ->iconColor('primary')
                                    ->description('Gerencie o acesso aos documentos usando os botões no topo da página.')
                                    ->columns(2)
                                    ->components([
                                        Placeholder::make('portal_status_badge')
                                            ->label('Status do Acesso')
                                            ->content(fn ($record): HtmlString => self::portalStatusBadge((bool) $record?->portal_user_id)),

                                        Placeholder::make('portal_access_email')
                                            ->label('E-mail de Login')
                                            ->content(fn ($record): string => $record?->portalUser?->email ?? '—')
                                            ->visible(fn ($record): bool => (bool) $record?->portal_user_id),

                                        Placeholder::make('portal_access_created')
                                            ->label('Acesso criado em')
                                            ->content(fn ($record): string => $record?->portalUser?->created_at?->format('d/m/Y H:i') ?? '—')
                                            ->visible(fn ($record): bool => (bool) $record?->portal_user_id),

                                        TextInput::make('portal_last_generated_password')
                                            ->label('Senha gerada')
                                            ->password()
                                            ->revealable()
                                            ->disabled()
                                            ->dehydrated(false)
                                            ->visible(fn ($record): bool => (bool) $record?->portal_user_id && filled($record?->portal_last_generated_password)),

                                        Placeholder::make('portal_password_unavailable')
                                            ->label('Senha gerada')
                                            ->content(new HtmlString(
                                                '<p class="text-sm text-gray-500 dark:text-gray-400">'
                                                .'Senha não disponível para exibição. Use <strong>Resetar Senha</strong> para gerar uma nova senha visível.'
                                                .'</p>'
                                            ))
                                            ->visible(fn ($record): bool => (bool) $record?->portal_user_id && blank($record?->portal_last_generated_password)),

                                        Placeholder::make('portal_no_access_info')
                                            ->label('')
                                            ->content(new HtmlString(
                                                '<p class="text-sm text-gray-500 dark:text-gray-400">'
                                                .'Nenhum acesso de documentação configurado. Use <strong>Acesso à Documentação > Gerar Acesso</strong> no topo da página.'
                                                .'</p>'
                                            ))
                                            ->columnSpanFull()
                                            ->visible(fn ($record): bool => ! $record?->portal_user_id),
                                    ]),

                                Section::make('Acesso Financeiro')
                                    ->icon(Heroicon::Banknotes)
                                    ->iconColor('warning')
                                    ->description('Gerencie o acesso aos boletos e notas fiscais usando os botões no topo da página.')
                                    ->columns(2)
                                    ->components([
                                        Placeholder::make('portal_financeiro_status_badge')
                                            ->label('Status do Acesso')
                                            ->content(fn ($record): HtmlString => self::portalStatusBadge((bool) $record?->portal_financeiro_user_id)),

                                        Placeholder::make('portal_financeiro_access_email')
                                            ->label('E-mail de Login')
                                            ->content(fn ($record): string => $record?->portalFinanceiroUser?->email ?? '—')
                                            ->visible(fn ($record): bool => (bool) $record?->portal_financeiro_user_id),

                                        Placeholder::make('portal_financeiro_access_created')
                                            ->label('Acesso criado em')
                                            ->content(fn ($record): string => $record?->portalFinanceiroUser?->created_at?->format('d/m/Y H:i') ?? '—')
                                            ->visible(fn ($record): bool => (bool) $record?->portal_financeiro_user_id),

                                        TextInput::make('portal_financeiro_last_generated_password')
                                            ->label('Senha gerada')
                                            ->password()
                                            ->revealable()
                                            ->disabled()
                                            ->dehydrated(false)
                                            ->visible(fn ($record): bool => (bool) $record?->portal_financeiro_user_id && filled($record?->portal_financeiro_last_generated_password)),

                                        Placeholder::make('portal_financeiro_password_unavailable')
                                            ->label('Senha gerada')
                                            ->content(new HtmlString(
                                                '<p class="text-sm text-gray-500 dark:text-gray-400">'
                                                .'Senha não disponível para exibição. Use <strong>Resetar Senha</strong> para gerar uma nova senha visível.'
                                                .'</p>'
                                            ))
                                            ->visible(fn ($record): bool => (bool) $record?->portal_financeiro_user_id && blank($record?->portal_financeiro_last_generated_password)),

                                        Placeholder::make('portal_financeiro_no_access_info')
                                            ->label('')
                                            ->content(new HtmlString(
                                                '<p class="text-sm text-gray-500 dark:text-gray-400">'
                                                .'Nenhum acesso financeiro configurado. Use <strong>Acesso Financeiro > Gerar Acesso</strong> no topo da página.'
                                                .'</p>'
                                            ))
                                            ->columnSpanFull()
                                            ->visible(fn ($record): bool => ! $record?->portal_financeiro_user_id),
                                    ]),
                            ]),
                    ])
                    ->activeTab(1)
                    ->contained(false)
                    ->columnSpanFull(),
            ]);
    }

    private static function portalStatusBadge(bool $active): HtmlString
    {
        if (! $active) {
            return new HtmlString(
                '<span style="display:inline-flex;align-items:center;gap:6px;background:#f3f4f6;color:#6b7280;border:1px solid #e5e7eb;border-radius:9999px;padding:4px 12px;font-size:0.75rem;font-weight:500;">'
                .'<span style="width:7px;height:7px;border-radius:9999px;background:#9ca3af;display:inline-block;"></span>'
                .'Sem acesso</span>'
            );
        }

        return new HtmlString(
            '<span style="display:inline-flex;align-items:center;gap:6px;background:#dcfce7;color:#16a34a;border:1px solid #bbf7d0;border-radius:9999px;padding:4px 12px;font-size:0.75rem;font-weight:600;">'
            .'<span style="width:7px;height:7px;border-radius:9999px;background:#22c55e;display:inline-block;"></span>'
            .'Ativo</span>'
        );
    }

    /**
     * Recalcula o status NR-1 reativamente no formulário a cada checkbox alterado.
     * Etapas 1-3 = em_andamento | Etapas 1-4 = regularizada | Etapas 1-5 = finalizada
     */
    public static function recalcularStatus(Get $get, Set $set): void
    {
        $checklist = $get('nr1_checklist') ?? [];

        $etapa1 = ! empty($checklist['etapa1']);
        $etapa2 = ! empty($checklist['etapa2']);
        $etapa3 = ! empty($checklist['etapa3']);
        $etapa4 = ! empty($checklist['etapa4']);
        $etapa5 = ! empty($checklist['etapa5']);

        $status = match (true) {
            $etapa1 && $etapa2 && $etapa3 && $etapa4 && $etapa5 => 'finalizada',
            $etapa1 && $etapa2 && $etapa3 && $etapa4 => 'regularizada',
            $etapa1 && $etapa2 && $etapa3 => 'em_andamento',
            default => 'pendente',
        };

        $set('nr1_status', $status);
    }

    /**
     * Consulta a API ViaCEP e preenche automaticamente os campos de endereço.
     */
    public static function buscarCep(?string $cep, Set $set): void
    {
        $cep = preg_replace('/\D/', '', $cep ?? '');

        if (strlen($cep) !== 8) {
            return;
        }

        try {
            $response = Http::timeout(5)->get("https://viacep.com.br/ws/{$cep}/json/");

            if ($response->successful() && ! ($response->json('erro') ?? false)) {
                $data = $response->json();
                $set('endereco', $data['logradouro'] ?? '');
                $set('complemento', $data['complemento'] ?? '');
                $set('bairro', $data['bairro'] ?? '');
                $set('uf', $data['uf'] ?? '');
                $set('cidade', $data['localidade'] ?? '');
                $code = (string) ($data['ibge'] ?? '');
                $set('municipio_ibge', preg_match('/^[0-9]{7}$/D', $code)
                    ? $code
                    : self::codigoMunicipio($data['uf'] ?? null, $data['localidade'] ?? null));
            }
        } catch (\Throwable) {
            // Falha silenciosa — o usuário preenche manualmente
        }
    }

    /**
     * Retorna as cidades de uma UF via API IBGE.
     * Resultado em cache por 24h para não sobrecarregar a API.
     */
    private static function municipiosPorUf(?string $uf): array
    {
        if ($uf === null || ! isset(self::ufs()[$uf])) {
            return [];
        }

        return cache()->remember("ibge_municipios_codigos_{$uf}", 86400, function () use ($uf): ?array {
            try {
                $response = Http::timeout(5)
                    ->get("https://servicodados.ibge.gov.br/api/v1/localidades/estados/{$uf}/municipios");

                if ($response->successful()) {
                    $municipios = collect($response->json())->pluck('id', 'nome')->sortKeys()->all();

                    return $municipios === [] ? null : $municipios;
                }
            } catch (\Illuminate\Http\Client\ConnectionException) {
                // Permite preencher manualmente e consultar novamente depois.
            }

            return null;
        }) ?? [];
    }

    private static function codigoMunicipio(?string $uf, ?string $cidade): ?string
    {
        if (blank($cidade)) {
            return null;
        }

        $code = (string) (self::municipiosPorUf($uf)[$cidade] ?? '');

        return preg_match('/^[0-9]{7}$/D', $code) ? $code : null;
    }

    private static function ufs(): array
    {
        return [
            'AC' => 'AC', 'AL' => 'AL', 'AP' => 'AP', 'AM' => 'AM',
            'BA' => 'BA', 'CE' => 'CE', 'DF' => 'DF', 'ES' => 'ES',
            'GO' => 'GO', 'MA' => 'MA', 'MT' => 'MT', 'MS' => 'MS',
            'MG' => 'MG', 'PA' => 'PA', 'PB' => 'PB', 'PR' => 'PR',
            'PE' => 'PE', 'PI' => 'PI', 'RJ' => 'RJ', 'RN' => 'RN',
            'RS' => 'RS', 'RO' => 'RO', 'RR' => 'RR', 'SC' => 'SC',
            'SP' => 'SP', 'SE' => 'SE', 'TO' => 'TO',
        ];
    }
}
