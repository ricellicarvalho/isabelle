<?php

namespace App\Filament\Resources\Nfses\Tables;

use App\Filament\Resources\Nfses\Actions\CancelarNFSeAction;
use App\Jobs\EmitirNFSeJob;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Nfse;
use App\Services\Asaas\IntegrationException;
use App\Services\Asaas\Invoices;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\ColumnManagerLayout;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class NfsesTable
{
    private const STATUSES = [
        'pendente' => 'Pendente',
        'processando' => 'Processando',
        'emitida' => 'Emitida',
        'cancelada' => 'Cancelada',
        'erro' => 'Erro',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['client', 'receivable.client', 'contract.client', 'contractVersion.client']))
            ->poll('5s')
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->columnManagerLayout(ColumnManagerLayout::Modal)
            ->recordAction(fn (Nfse $record) => Gate::allows('view', $record) ? 'verDetalhesNfse' : null)
            ->columns([
                TextColumn::make('numero')
                    ->label('NFS-e')->weight('bold')
                    ->description(fn (Nfse $record) => strtoupper($record->provider))
                    ->placeholder('Pendente')->searchable()->sortable(),

                TextColumn::make('cliente_servico')
                    ->label('Cliente / Serviço')
                    ->state(self::clientName(...))
                    ->limit(40)
                    ->description(fn (Nfse $record) => Str::limit($record->discriminacao ?? '', 40))
                    ->tooltip(fn (Nfse $record) => self::tooltipDetails([
                        'Cliente' => self::clientName($record),
                        'Serviço' => $record->discriminacao ?: '—',
                    ]))
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->where(fn (Builder $matches) => $matches
                            ->where('discriminacao', 'like', "%{$search}%")
                            ->orWhereHas('client', fn ($client) => $client->where('razao_social', 'like', "%{$search}%"))
                            ->orWhereHas('receivable.client', fn ($client) => $client->where('razao_social', 'like', "%{$search}%"))
                            ->orWhereHas('contract.client', fn ($client) => $client->where('razao_social', 'like', "%{$search}%")))),

                TextColumn::make('valor')->label('Valor')->money('BRL')->alignEnd()->sortable()
                    ->description(fn (Nfse $record) => 'ISS '.self::rate($record)),

                TextColumn::make('competencia')->label('Competência')->alignCenter()->date('m/Y')->sortable(),

                TextColumn::make('status')->label('Status')->alignCenter()->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'emitida' => 'success',
                        'cancelada' => 'gray',
                        'erro' => 'danger',
                        default => 'warning',
                    })
                    ->formatStateUsing(fn (Nfse $record) => self::statusLabel($record))
                    ->tooltip(fn (Nfse $record) => $record->ultimo_erro),

                IconColumn::make('ambiente')->label('Ambiente')->alignCenter()
                    ->icon(fn (string $state): ?string => match ($state) {
                        '1' => 'heroicon-o-shield-check',
                        '2' => 'heroicon-o-beaker',
                        default => null,
                    })
                    ->color(fn (string $state): string => $state === '1' ? 'success' : 'warning')
                    ->tooltip(fn (Nfse $record): ?string => match ($record->ambiente) {
                        '1' => 'Produção',
                        '2' => 'Sandbox / Homologação',
                        default => null,
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('contract.numero')->label('Contrato')->placeholder('—')->alignCenter()
                    ->tooltip(function (Nfse $record): ?HtmlString {
                        $contract = $record->contractVersion ?? $record->contract;

                        return $contract ? self::tooltipDetails([
                            'Contrato' => $contract->numero,
                            'Cliente' => $contract->client?->razao_social ?? self::clientName($record),
                            'Valor total' => 'R$ '.number_format((float) $contract->valor_total, 2, ',', '.'),
                            'Parcelas' => (string) $contract->quantidade_parcelas,
                        ]) : null;
                    })
                    ->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('provider')->label('Provedor')->alignCenter()->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('aliquota')->label('ISS %')->formatStateUsing(fn (Nfse $record) => self::rate($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ultimo_erro')->label('Último erro')->limit(40)->placeholder('—')
                    ->tooltip(fn (Nfse $record) => $record->ultimo_erro)->color('danger')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('asaas_status')->label('Situação no Asaas')->alignCenter()
                    ->formatStateUsing(fn (string $state) => Invoices::STATUSES[$state][1] ?? $state)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Criado em')->dateTime('d/m/Y H:i')->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('ambiente')->label('Ambiente')->options(['2' => 'Sandbox / Homologação', '1' => 'Produção']),
                SelectFilter::make('status')->label('Status')->options(self::STATUSES),
                Filter::make('competencia')->label('Competência')->schema([
                    Select::make('mes')->label('Mês')->options([
                        1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
                        5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
                        9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
                    ]),
                    TextInput::make('ano')->label('Ano')->integer()->minValue(1900)->maxValue(9999)
                        ->default(fn () => now()->year)->placeholder('AAAA'),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when(filled($data['mes'] ?? null), fn (Builder $q) => $q->whereMonth('competencia', (int) $data['mes']))
                    ->when(filled($data['ano'] ?? null), fn (Builder $q) => $q->whereYear('competencia', (int) $data['ano'])))
                    ->indicateUsing(function (array $data): ?string {
                        $month = $data['mes'] ?? null;
                        $year = $data['ano'] ?? null;

                        return $month || $year ? 'Competência: '.($month ? sprintf('%02d', $month) : '').($month && $year ? '/' : '').$year : null;
                    }),
                SelectFilter::make('cliente')->label('Cliente')->searchable()
                    ->options(fn () => Client::withTrashed()->orderBy('razao_social')->pluck('razao_social', 'id')->all())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $id) => $q->where(fn (Builder $matches) => $matches
                            ->where('client_id', $id)
                            ->orWhereHas('receivable', fn ($source) => $source->where('client_id', $id))
                            ->orWhereHas('contract', fn ($source) => $source->where('client_id', $id))),
                    )),
                SelectFilter::make('contrato')->label('Contrato')->searchable()
                    ->options(fn () => Contract::withTrashed()->orderBy('numero')->pluck('numero', 'id')->all())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $id) => $q->where(fn (Builder $matches) => $matches
                            ->where('contract_id', $id)
                            ->orWhereHas('receivable', fn ($source) => $source->where('contract_id', $id))),
                    )),
            ], layout: FiltersLayout::Modal)
            ->recordActions([
                Action::make('downloadPdf')
                    ->label('Baixar PDF')->iconButton()->icon('heroicon-o-document-arrow-down')->color('danger')
                    ->tooltip(fn (Nfse $record) => self::hasPdf($record) ? 'Baixar PDF' : 'PDF indisponível')
                    ->visible(fn (Nfse $record) => Gate::allows('view', $record))
                    ->disabled(fn (Nfse $record) => ! self::hasPdf($record))
                    ->url(fn (Nfse $record) => self::hasPdf($record) ? self::documentUrl($record, 'pdf') : null)
                    ->openUrlInNewTab(),

                ActionGroup::make([
                    Action::make('verDetalhesNfse')
                        ->label('Ver detalhes da NFS-e')->icon('heroicon-o-eye')
                        ->authorize(fn (Nfse $record) => Gate::allows('view', $record))
                        ->slideOver()->modalHeading('Detalhes da NFS-e')
                        ->modalContent(fn (Nfse $record) => self::details($record))
                        ->modalSubmitAction(false)->modalCancelActionLabel('Fechar'),

                    Action::make('downloadXml')->label('Baixar XML')->icon('heroicon-o-code-bracket')
                        ->visible(fn (Nfse $record) => self::hasXml($record) && Gate::allows('view', $record))
                        ->url(fn (Nfse $record) => self::documentUrl($record, 'xml'))->openUrlInNewTab(),

                    Action::make('abrirPainelAsaas')->label('Consultar no Asaas')->icon('heroicon-o-arrow-top-right-on-square')
                        ->visible(fn (Nfse $record) => $record->provider === 'asaas' && filled($record->asaas_id) && Gate::allows('view', $record))
                        ->url(fn (Nfse $record) => $record->ambiente === '2' ? 'https://sandbox.asaas.com/' : 'https://www.asaas.com/login')
                        ->openUrlInNewTab(),

                    Action::make('consultarAsaas')
                        ->label('Atualizar situação da nota')->icon('heroicon-o-arrow-path')
                        ->visible(fn (Nfse $record) => $record->provider === 'asaas' && filled($record->asaas_customer_id)
                            && Gate::allows('update', $record))
                        ->action(function (Nfse $record): void {
                            Gate::authorize('update', $record);
                            try {
                                $updated = app(Invoices::class)->refresh($record);
                                Notification::make()->title($updated ? 'Situação consultada' : 'Resultado ainda indisponível')->send();
                            } catch (IntegrationException $exception) {
                                Notification::make()->title('Falha ao consultar')->body($exception->getMessage())->danger()->send();
                            }
                        }),

                    Action::make('tentarNovamente')
                        ->label('Tentar emissão novamente')
                        ->visible(fn (Nfse $record) => Gate::allows('create', Nfse::class) && Gate::allows('update', $record)
                            && app(Invoices::class)->canRetryLocalError($record))
                        ->modalDescription('O Isabelle usará o cadastro atualizado do tomador, o mapeamento atual do serviço e a referência original.')
                        ->schema([DatePicker::make('effective_date')->label('Data programada de emissão')->required()->default(today())->minDate(today())])
                        ->action(function (Nfse $record, array $data): void {
                            Gate::authorize('create', Nfse::class);
                            Gate::authorize('update', $record);

                            try {
                                app(Invoices::class)->retryLocalError($record, $data['effective_date']);
                            } catch (IntegrationException $exception) {
                                Notification::make()->title('Confira os dados da nota')->body($exception->getMessage())->danger()->send();

                                return;
                            }

                            EmitirNFSeJob::dispatch($record->refresh())->afterCommit();
                            $record->refresh();

                            if ($record->status === 'erro' || filled($record->ultimo_erro)) {
                                Notification::make()->title('Emissão requer atenção')->body($record->ultimo_erro)->warning()->send();

                                return;
                            }

                            Notification::make()->title('Solicitação registrada para processamento')->send();
                        }),

                    Action::make('tentarNovamenteAsaas')
                        ->label('Tentar emissão novamente')
                        ->icon('heroicon-o-arrow-path')
                        ->visible(fn (Nfse $record) => Gate::allows('create', Nfse::class) && Gate::allows('update', $record)
                            && app(Invoices::class)->canRetryFiscalError($record))
                        ->requiresConfirmation()
                        ->modalDescription('Confirme após corrigir a causa da rejeição no Asaas. O Isabelle consultará a situação atual e usará a mesma nota.')
                        ->action(function (Nfse $record): void {
                            Gate::authorize('create', Nfse::class);
                            Gate::authorize('update', $record);

                            try {
                                $requested = app(Invoices::class)->retryFiscalError($record);
                                $record->refresh();
                                if ($record->asaas_status === 'ERROR') {
                                    Notification::make()->title('A emissão requer atenção')
                                        ->body($record->ultimo_erro)->warning()->send();

                                    return;
                                }

                                Notification::make()->title($requested ? 'Solicitação encaminhada ao Asaas' : 'Situação atualizada')->send();
                            } catch (IntegrationException $exception) {
                                Notification::make()->title('Reenvio sem confirmação')->body($exception->getMessage())->warning()->send();
                            }
                        }),

                    ActionGroup::make([CancelarNFSeAction::make()])->dropdown(false),
                ])->iconButton()->icon('heroicon-m-ellipsis-vertical')->tooltip('Mais ações')
                    ->dropdownWidth(Width::Small)->extraDropdownAttributes(['class' => 'nfse-row-actions']),
            ]);
    }

    private static function tooltipDetails(array $fields): HtmlString
    {
        return new HtmlString(collect($fields)->map(
            fn ($value, string $label) => '<div><strong>'.e($label).':</strong> '.e($value).'</div>',
        )->implode(''));
    }

    private static function statusLabel(Nfse $record): string
    {
        return Invoices::STATUSES[$record->asaas_status][1] ?? self::STATUSES[$record->status] ?? $record->status;
    }

    private static function clientName(Nfse $record): string
    {
        return $record->client?->razao_social ?? $record->receivable?->client?->razao_social
            ?? $record->contract?->client?->razao_social ?? '—';
    }

    private static function rate(Nfse $record): string
    {
        return number_format((float) $record->aliquota, 2, ',', '.').'%';
    }

    private static function hasPdf(Nfse $record): bool
    {
        return filled($record->pdf) || filled($record->asaas_pdf_url);
    }

    private static function hasXml(Nfse $record): bool
    {
        return filled($record->xml) || filled($record->asaas_xml_url);
    }

    private static function documentUrl(Nfse $record, string $format): string
    {
        return URL::signedRoute('nfse.'.$format, ['nfse' => $record->id], now()->addMinutes(30));
    }

    private static function details(Nfse $record): \Illuminate\Contracts\View\View
    {
        Gate::authorize('view', $record);
        $history = $record->logs()->latest()->limit(20)->get(['acao', 'situacao', 'mensagem', 'created_at']);
        $events = $record->provider === 'asaas' && filled($record->asaas_id)
            ? DB::table('asaas_invoice_events')->where('environment', $record->asaas_environment)
                ->where('invoice_id', $record->asaas_id)->latest('received_at')->limit(20)
                ->get(['event', 'received_at', 'processed_at'])
            : collect();

        $authorizedEvent = $events->firstWhere('event', 'INVOICE_AUTHORIZED');
        $receivedAt = $authorizedEvent ? Carbon::parse($authorizedEvent->received_at) : null;
        $issuedAt = $record->data_emissao;
        $issuedLabel = $issuedAt?->format('d/m/Y');
        if ($issuedAt && $issuedAt->format('H:i:s') !== '00:00:00') {
            $issuedLabel = $issuedAt->format('d/m/Y H:i');
        } elseif ($issuedAt && $receivedAt?->isSameDay($issuedAt)) {
            $issuedLabel = $receivedAt->format('d/m/Y H:i');
        }

        $eventLabels = [
            'INVOICE_CREATED' => 'Solicitação criada',
            'INVOICE_UPDATED' => 'Dados da nota atualizados',
            'INVOICE_SYNCHRONIZED' => 'Enviada para processamento fiscal',
            'INVOICE_AUTHORIZED' => 'Emissão autorizada',
            'INVOICE_PROCESSING_CANCELLATION' => 'Cancelamento em processamento',
            'INVOICE_CANCELED' => 'Nota cancelada',
            'INVOICE_CANCELLATION_DENIED' => 'Cancelamento negado',
            'INVOICE_ERROR' => 'Falha na emissão',
        ];

        return view('filament.resources.nfses.details', [
            'note' => $record,
            'fields' => [
                'Número' => $record->numero,
                'Situação' => self::statusLabel($record),
                'Cliente' => self::clientName($record),
                'Contrato' => $record->contract?->numero,
                'Conta a receber' => $record->receivable_id,
                'Valor' => 'R$ '.number_format((float) $record->valor, 2, ',', '.'),
                'Alíquota de ISS' => self::rate($record),
                'ISS retido' => $record->iss_retido === '1' ? 'Sim' : 'Não',
                'Competência' => $record->competencia?->format('m/Y'),
                'Data de emissão' => $issuedLabel,
                'Autorização recebida em' => $receivedAt && (! $issuedAt || ! $receivedAt->isSameDay($issuedAt))
                    ? $receivedAt->format('d/m/Y H:i') : null,
                'Ambiente' => $record->ambiente === '2' ? 'Sandbox / Homologação' : 'Produção',
                'Provedor' => strtoupper($record->provider),
                'Identificador no Asaas' => $record->asaas_id,
                'Código de verificação' => $record->codigo_verificacao,
                'Chave do documento' => $record->chave_dfe,
                'Criada em' => $record->created_at?->format('d/m/Y H:i'),
            ],
            'pdfUrl' => self::hasPdf($record) ? self::documentUrl($record, 'pdf') : null,
            'xmlUrl' => self::hasXml($record) ? self::documentUrl($record, 'xml') : null,
            'history' => $history,
            'events' => $events,
            'eventLabels' => $eventLabels,
        ]);
    }
}
