<?php

namespace App\Filament\Resources\Nfses\Actions;

use App\Filament\Forms\CurrencyInput;
use App\Jobs\EmitirNFSeJob;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Nfse;
use App\Models\NfseServiceCode;
use App\Models\Receivable;
use App\Services\Asaas\Api;
use App\Services\Asaas\IntegrationException;
use App\Services\Asaas\Invoices;
use App\Services\Asaas\ServiceMapping;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class EmitirNFSeAction
{
    private const PENDING_MAPPING = ' · configuração fiscal pendente';

    public static function make(bool $standalone = false): Action
    {
        $details = [
            self::serviceField()->columnSpan($standalone ? 'full' : 1)
                ->live()
                ->afterStateUpdated(function ($state, Set $set): void {
                    $service = $state ? NfseServiceCode::find($state) : null;
                    if ($service) {
                        $set('discriminacao', $service->descricao);
                    }
                }),
            Textarea::make('discriminacao')->label('Descrição do serviço')->required()->maxLength(2000)->rows(2)
                ->default(fn (Contract|Receivable|null $record = null) => $record?->descricao),
            Textarea::make('observations')->label('Observações na nota')->maxLength(2000)->rows(2),
        ];

        if ($standalone) {
            array_unshift($details,
                Select::make('client_id')->label('Cliente')->required()->searchable()->native(false)->live()
                    ->options(fn (): array => Client::orderBy('razao_social')->pluck('razao_social', 'id')->all())
                    ->optionsLimit(fn (Select $component): int => max(1, count($component->getOptions())))
                    ->afterStateUpdated(fn (Set $set) => $set('retain_iss', null)),
                CurrencyInput::make('valor', '0.01', shiftCents: true)->label('Valor (R$)')->required(),
            );
        } else {
            array_unshift($details, TextInput::make('valor_origem')->label('Valor (R$)')
                ->default(fn (Contract|Receivable|null $record = null) => $record
                    ? number_format((float) ($record instanceof Contract ? $record->valor_total : $record->valor), 2, ',', '.') : null)
                ->disabled()->dehydrated(false));
        }

        $issuance = [
            Select::make('retain_iss')->label('ISS retido pelo tomador nesta nota')
                ->boolean('Sim', 'Não', 'Selecione Sim ou Não')->required()
                ->helperText(function (Get $get, Contract|Receivable|null $record = null): string {
                    $client = $record?->client ?? Client::find($get('client_id'));

                    return ($client ? $client->issRetentionHint().' ' : '').'Confirme se a retenção se aplica a esta operação.';
                }),
            DatePicker::make('competencia')->label('Competência')->required()->default(now()),
            ...self::timingFields(),
        ];

        foreach ([...$details, ...$issuance] as $field) {
            $label = $field->getLabel();
            $field->validationAttribute($label)->label(new HtmlString('<strong>'.e($label).'</strong>'));
        }

        $fields = [
            Section::make('Dados da nota')
                ->icon('heroicon-o-document-text')->iconColor('primary')->compact()
                ->extraAttributes(['class' => 'nfse-modal-section'])
                ->columns(['md' => 2])->columnSpanFull()->schema($details),
            Section::make('Emissão e tributação')
                ->icon('heroicon-o-calendar-days')->iconColor('info')->compact()
                ->extraAttributes(['class' => 'nfse-modal-section'])
                ->columns(['md' => 2])->columnSpanFull()->schema($issuance),
        ];
        if ($standalone) {
            $fields[] = Hidden::make('request_id')->default(fn () => (string) Str::uuid())->required()->rules(['uuid']);
        }

        return Action::make('emitirNfse')
            ->label('Emitir NFS-e')
            ->icon('heroicon-o-document-check')
            ->visible(fn (Contract|Receivable|null $record = null) => Gate::allows('create', Nfse::class) && self::available($record)
                && ($standalone || ($record && ! self::linkedNote($record))))
            ->modalHeading('Emitir Nota Fiscal de Serviço Eletrônica')
            ->modalIcon('heroicon-o-document-check')
            ->modalIconColor(fn () => Api::environment() === 'sandbox' ? 'warning' : 'primary')
            ->modalWidth('5xl')
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Emitir NFS-e')
            ->modalDescription(function (Contract|Receivable|null $record = null): HtmlString {
                $environment = Api::environment() === 'sandbox' ? 'Asaas Sandbox' : 'Asaas Produção';
                $description = "{$environment} · Portal Nacional";

                $origin = match (true) {
                    $record === null => 'Nota avulsa',
                    $record instanceof Contract => "Contrato {$record->numero} (integral)",
                    $record->contract !== null => "Parcela {$record->numero_parcela} do contrato {$record->contract->numero}",
                    default => "Conta a receber #{$record->id}",
                };

                return new HtmlString(e($description).'<br><strong>Origem da nota:</strong> '.e($origin));
            })
            ->schema($fields)
            ->action(function (array $data, Contract|Receivable|null $record = null) use ($standalone): void {
                Gate::authorize('create', Nfse::class);
                abort_unless(self::available($record) && ($standalone || $record), 403);

                if (! $standalone && self::linkedNote($record->fresh())) {
                    Notification::make()->title('Já existe NFS-e vinculada')->body('Consulte a nota existente no menu da linha.')->warning()->send();

                    return;
                }

                $client = $standalone ? Client::findOrFail($data['client_id']) : $record->client;
                $service = NfseServiceCode::findOrFail($data['nfse_service_code_id']);
                $data['valor'] = $record instanceof Contract ? $record->valor_total : ($record?->valor ?? $data['valor']);

                try {
                    if (! $client) {
                        throw new IntegrationException('Cliente não encontrado.');
                    }
                    $invoice = app(Invoices::class)->queue($client, $service, $data, auth()->id(), $record, $data['request_id'] ?? '');
                } catch (QueryException $exception) {
                    report($exception);
                    Notification::make()->title('Falha ao registrar a solicitação de NFS-e')->danger()->send();

                    return;
                } catch (IntegrationException $exception) {
                    Notification::make()->title('Confira os dados da NFS-e')->body($exception->getMessage())->danger()->send();

                    return;
                }

                if ($invoice->asaas_status === 'QUEUED') {
                    EmitirNFSeJob::dispatch($invoice)->afterCommit();
                }

                $new = $invoice->wasRecentlyCreated;
                $invoice->refresh();
                if ($invoice->status === 'erro' || filled($invoice->ultimo_erro)) {
                    Notification::make()->title('Emissão requer atenção')->body($invoice->ultimo_erro)->warning()->send();

                    return;
                }

                Notification::make()->title($invoice->asaas_status === 'AUTHORIZED'
                    ? 'NFS-e emitida' : ($new ? 'Solicitação registrada' : 'Solicitação já registrada'))
                    ->body("Registro local #{$invoice->id}")->success()->send();
            });
    }

    public static function withOriginNotes(Builder $query, bool $includeContract = false): Builder
    {
        $relations = ['nfses' => self::originNotesScope(...)];
        if ($includeContract) {
            $relations['contract.nfses'] = self::originNotesScope(...);
        } else {
            $relations['receivables'] = self::activeReceivablesScope(...);
        }

        return $query->with($relations);
    }

    public static function originColumn(): TextColumn
    {
        return TextColumn::make('nfse_origem')->label('NFS-e')->badge()
            ->state(function (Contract|Receivable $record): ?string {
                $note = self::linkedNote($record);

                if (! $note || ! Gate::allows('view', $note)) {
                    return null;
                }

                if ($record instanceof Contract && $note->receivable_id) {
                    [$issued, $total] = self::installmentProgress($record);
                    if ($total > 0) {
                        return $issued > 0 ? "Emitida {$issued}/{$total}" : "0/{$total} emitidas";
                    }
                }

                return self::noteStatus($note);
            })
            ->color(function (?string $state): string {
                if (preg_match('/^Emitida ([0-9]+)\/([0-9]+)$/D', $state ?? '', $matches)) {
                    return $matches[1] === $matches[2] ? 'success' : 'warning';
                }

                return match ($state) {
                    'Emitida' => 'success',
                    'Agendada', 'Processando', 'Em processamento fiscal', 'Envio em confirmação', 'Aguardando envio' => 'info',
                    'Falha antes do envio', 'Falha na emissão', 'Erro na emissão' => 'danger',
                    default => 'gray',
                };
            })->placeholder('—');
    }

    public static function viewAction(): Action
    {
        return Action::make('verNfseOrigem')->label('Ver NFS-e')->icon('heroicon-o-document-text')
            ->visible(function (Contract|Receivable $record): bool {
                $note = self::linkedNote($record);

                return $note && Gate::allows('view', $note);
            })
            ->modalHeading('NFS-e vinculada')
            ->modalDescription(function (Contract|Receivable $record): HtmlString {
                $note = self::linkedNote($record);
                abort_unless($note, 404);
                Gate::authorize('view', $note);

                $numero = $note->numero
                    ? new HtmlString('<span style="font-family: system-ui, sans-serif">Nº</span> '.e($note->numero))
                    : "Registro #{$note->id}";
                $origin = $note->receivable_id ? 'Conta a receber #'.$note->receivable_id : 'Contrato integral';

                $details = [];
                $invoiceLabel = 'Nota vinculada';
                if ($record instanceof Contract && $note->receivable_id) {
                    [$issued, $total] = self::installmentProgress($record);
                    if ($total > 0) {
                        $details['Parcelas com NFS-e emitida'] = "{$issued} de {$total}";
                    }
                    $invoiceLabel = 'Última nota vinculada';
                }

                $details += [
                    $invoiceLabel => $numero,
                    'Situação' => self::noteStatus($note),
                    'Origem' => $origin,
                ];
                if ($note->ultimo_erro) {
                    $details['Último erro'] = $note->ultimo_erro;
                }

                return new HtmlString(collect($details)->map(
                    fn (string|HtmlString $value, string $label): string => '<div><strong>'.e($label).':</strong> '.e($value).'</div>',
                )->implode(''));
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar');
    }

    private static function activeReceivablesScope($query): void
    {
        $query->where('status', '!=', 'cancelado')->select(['id', 'contract_id', 'contract_version_id']);
    }

    private static function installmentProgress(Contract $contract): array
    {
        $contract->loadMissing(['receivables' => self::activeReceivablesScope(...)]);
        $installments = $contract->receivables
            ->filter(fn (Receivable $receivable) => $receivable->contract_version_id === $contract->current_version_id)
            ->modelKeys();

        $issued = $contract->nfses
            ->filter(fn (Nfse $note) => $note->status === 'emitida' || $note->asaas_status === 'PROCESSING_CANCELLATION')
            ->pluck('receivable_id')
            ->filter(fn ($id) => in_array($id, $installments, true))
            ->unique()->count();

        return [$issued, count($installments)];
    }

    private static function originNotesScope($query): void
    {
        $query->withTrashed()->where('ambiente', config('asaas.environment') === 'production' ? '1' : '2')->latest('id')
            ->select(['id', 'contract_id', 'contract_version_id', 'receivable_id', 'provider', 'status', 'asaas_status', 'numero', 'ultimo_erro']);
    }

    private static function linkedNote(Contract|Receivable|null $record): ?Nfse
    {
        if (! $record) {
            return null;
        }

        $record->loadMissing(['nfses' => self::originNotesScope(...)]);
        if ($record instanceof Receivable) {
            $direct = $record->nfses->first(fn (Nfse $note) => $note->provider === 'asaas' || $note->status !== 'cancelada');
            if ($direct || ! $record->contract_id) {
                return $direct;
            }

            $record->loadMissing(['contract.nfses' => self::originNotesScope(...)]);

            return $record->contract?->nfses->first(fn (Nfse $note) =>
                $note->receivable_id === null && $note->status !== 'cancelada'
                    && ($note->contract_version_id === null || $note->contract_version_id === $record->contract_version_id));
        }

        $current = $record->nfses->filter(fn (Nfse $note) =>
            $note->contract_version_id === null || $note->contract_version_id === $record->current_version_id);

        return $current->first(fn (Nfse $note) => $note->receivable_id === null
            && ($note->provider === 'asaas' || $note->status !== 'cancelada'))
            ?? $current->first(fn (Nfse $note) => $note->receivable_id !== null && $note->status !== 'cancelada');
    }

    private static function noteStatus(Nfse $note): string
    {
        return Invoices::STATUSES[$note->asaas_status][1] ?? match ($note->status) {
            'emitida' => 'Emitida',
            'processando' => 'Processando',
            'cancelada' => 'Cancelada',
            'erro' => 'Falha na emissão',
            default => 'Pendente',
        };
    }

    private static function serviceField(): Select
    {
        return Select::make('nfse_service_code_id')->label('Serviço fiscal')->required()->searchable()
                ->options(function (): array {
                    $column = 'asaas_'.Api::environment();

                    return NfseServiceCode::where('ativo', true)->whereNotNull($column)->orderBy('descricao')->get()
                        ->mapWithKeys(function (NfseServiceCode $service) use ($column): array {
                            $suffix = ServiceMapping::isReady($service->{$column}) ? '' : self::PENDING_MAPPING;

                            return [$service->id => "{$service->tipo_servico} — {$service->descricao}{$suffix}"];
                        })->all();
                })
                ->disableOptionWhen(fn (string $label): bool => str_ends_with($label, self::PENDING_MAPPING))
                ->helperText(function (Select $component, ?string $state): ?string {
                    if (blank($state)) {
                        return null;
                    }

                    $option = $component->getOptions()[$state] ?? null;

                    return $option !== null && $component->isOptionDisabled($state, $option)
                        ? 'O serviço selecionado tem configuração fiscal pendente para este ambiente.'
                        : null;
                });
    }

    private static function timingFields(): array
    {
        return [
            Select::make('issuance_mode')->label('Quando emitir')
                ->options(['now' => 'Agora', 'scheduled' => 'Agendar'])
                ->default('now')->required()->live()
                ->visible(fn () => Api::environment() === 'sandbox')
                ->helperText('Agora solicita o processamento imediato ao Asaas Sandbox.'),
            DatePicker::make('effective_date')->label('Data programada de emissão')->required()->default(now())->minDate(today())
                ->hidden(fn (Get $get) => Api::environment() === 'sandbox' && $get('issuance_mode') === 'now'),
        ];
    }

    private static function available(Contract|Receivable|null $record): bool
    {
        return match (true) {
            $record instanceof Contract => in_array($record->status, ['ativo', 'finalizado'], true),
            $record instanceof Receivable => in_array($record->status, ['pendente', 'pago', 'vencido'], true),
            default => true,
        };
    }
}
