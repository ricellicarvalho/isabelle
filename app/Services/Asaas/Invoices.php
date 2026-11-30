<?php

namespace App\Services\Asaas;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Nfse;
use App\Models\NfseServiceCode;
use App\Models\Receivable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Invoices
{
    public const AUTHORIZATION_RETRY_MINUTES = 3;

    public const STATUSES = [
        'SCHEDULED' => ['pendente', 'Agendada'],
        'SYNCHRONIZED' => ['processando', 'Em processamento fiscal'],
        'AUTHORIZED' => ['emitida', 'Emitida'],
        'PROCESSING_CANCELLATION' => ['processando', 'Cancelamento em processamento'],
        'CANCELED' => ['cancelada', 'Cancelada'],
        'CANCELLATION_DENIED' => ['emitida', 'Cancelamento negado'],
        'ERROR' => ['erro', 'Erro na emissão'],
        'SUBMITTING' => ['processando', 'Envio em confirmação'],
        'QUEUED' => ['pendente', 'Aguardando envio'],
        'LOCAL_ERROR' => ['erro', 'Falha antes do envio'],
    ];

    public function __construct(private Api $api, private Customers $customers, private Fiscal $fiscal) {}

    public function queue(Client $client, NfseServiceCode $service, array $data, int $user, Contract|Receivable|null $source, string $requestId): Nfse
    {
        return DB::transaction(function () use ($client, $service, $data, $user, $source, $requestId): Nfse {
            $contractId = $source instanceof Contract ? $source->id : $source?->contract_id;
            if ($contractId) {
                Contract::withTrashed()->lockForUpdate()->findOrFail($contractId);
            }

            return $this->queueForSource($client, $service, $data, $user, $source, $requestId);
        });
    }

    private function queueForSource(Client $client, NfseServiceCode $service, array $data, int $user, Contract|Receivable|null $source, string $requestId): Nfse
    {
        $environment = Api::environment();
        if (! $this->fiscal->nationalPortalConfirmed()) {
            throw new IntegrationException('Confirme o Portal Nacional na configuração do Asaas.');
        }

        $document = Customers::validate($client);
        $mapping = ServiceMapping::validate($service->{"asaas_{$environment}"} ?? []);
        $retainIss = $data['retain_iss'] ?? null;
        if (! in_array($retainIss, [0, 1, '0', '1', false, true], true)) {
            throw new IntegrationException('Informe se o tomador deve reter o ISS nesta nota.');
        }

        $mapping['taxes']['retainIss'] = (bool) $retainIss;

        if (! $service->ativo || $data['valor'] < 0.01 || $mapping['deductions'] > $data['valor']) {
            throw new IntegrationException('Confira o serviço, o valor e as deduções.');
        }

        $contract = $source instanceof Contract ? $source : $source?->contract;
        $receivable = $source instanceof Receivable ? $source : null;
        $versionId = $receivable ? $receivable->contract_version_id : $contract?->current_version_id;
        $this->checkOverlappingOrigin($source, $contract, $versionId, $environment);

        $sourceKey = match (true) {
            $receivable !== null => "receivable:{$receivable->id}",
            $contract !== null => "contract:{$contract->id}:{$contract->current_version_id}",
            default => "request:{$requestId}",
        };

        $issueNow = ($data['issuance_mode'] ?? null) === 'now';
        $request = [
            'issueNow' => $issueNow,
            'mapping' => $mapping,
            'retainIssConfirmed' => true,
            'municipalServiceName' => $mapping['name'] ?? $service->descricao,
            'effectiveDate' => $issueNow ? $this->immediateEffectiveDate($environment) : $data['effective_date'],
            'observations' => $data['observations'] ?? '',
            'documentHash' => hash('sha256', $document),
        ];
        $sourceNotes = Nfse::withTrashed();
        if ($contract) {
            $sourceNotes->lockForUpdate();
        }
        $note = $sourceNotes->firstOrCreate(
            ['asaas_source' => "{$environment}:{$sourceKey}"],
            [
                'provider' => 'asaas',
                'asaas_environment' => $environment,
                'asaas_reference' => (string) Str::uuid(),
                'asaas_status' => 'QUEUED',
                'client_id' => $client->id,
                'contract_id' => $contract?->id,
                'contract_version_id' => $versionId,
                'receivable_id' => $receivable?->id,
                'nfse_service_code_id' => $service->id,
                'numero_rps' => 0,
                'serie_rps' => '',
                'status' => 'pendente',
                'ambiente' => $environment === 'sandbox' ? '2' : '1',
                'valor' => $data['valor'],
                'aliquota' => $mapping['taxes']['iss'],
                'iss_retido' => $mapping['taxes']['retainIss'] ? '1' : '2',
                'item_lista_servico' => $service->item_lista_servico ?? '',
                'discriminacao' => $data['discriminacao'],
                'competencia' => $data['competencia'],
                'created_by' => $user,
                'asaas_request' => $request,
            ]
        );
        if (! $note->trashed() && $note->asaas_status === 'LOCAL_ERROR') {
            $updated = Nfse::whereKey($note->id)->where('asaas_status', 'LOCAL_ERROR')->update([
                'status' => 'pendente',
                'asaas_status' => 'QUEUED',
                'ultimo_erro' => null,
                'client_id' => $client->id,
                'nfse_service_code_id' => $service->id,
                'valor' => $data['valor'],
                'aliquota' => $mapping['taxes']['iss'],
                'iss_retido' => $mapping['taxes']['retainIss'] ? '1' : '2',
                'item_lista_servico' => $service->item_lista_servico ?? '',
                'discriminacao' => $data['discriminacao'],
                'competencia' => $data['competencia'],
                'asaas_request' => json_encode($request, JSON_THROW_ON_ERROR),
            ]);
            if ($updated) {
                return $note->fresh();
            }
        }

        return $note;
    }

    private function checkOverlappingOrigin(Contract|Receivable|null $source, ?Contract $contract, ?int $versionId, string $environment): void
    {
        if (! $source) {
            return;
        }

        $existing = Nfse::withTrashed()->where('ambiente', $environment === 'sandbox' ? '2' : '1')
            ->where('status', '!=', 'cancelada');
        $sameContract = fn ($query) => $query->where('contract_id', $contract?->id)
            ->where(fn ($query) => $query->where('contract_version_id', $versionId)->orWhereNull('contract_version_id'));

        if ($contract) {
            $overlapping = $sameContract(clone $existing);
            $source instanceof Contract ? $overlapping->whereNotNull('receivable_id') : $overlapping->whereNull('receivable_id');
            if ($overlapping->lockForUpdate()->first(['id'])) {
                throw new IntegrationException('Já existe NFS-e para o contrato integral ou para uma parcela dessa vigência. Confira a cobertura antes de emitir.');
            }
        }

        $legacy = $existing->where('provider', 'geranet');
        $source instanceof Receivable ? $legacy->where('receivable_id', $source->id) : $sameContract($legacy)->whereNull('receivable_id');
        if ($legacy->lockForUpdate()->first(['id'])) {
            throw new IntegrationException('Já existe NFS-e do Geranet para esta origem no mesmo ambiente.');
        }
    }

    public function canRetryLocalError(Nfse $note): bool
    {
        return $this->isCurrent($note) && $note->asaas_status === 'LOCAL_ERROR'
            && $note->asaas_id === null && $note->asaas_customer_id === null
            && ($note->asaas_request['retainIssConfirmed'] ?? null) === true;
    }

    public function retryLocalError(Nfse $note, string $effectiveDate): void
    {
        if (! $this->canRetryLocalError($note) || ! $this->fiscal->nationalPortalConfirmed()) {
            throw new IntegrationException('A solicitação não pode ser reenviada neste ambiente.');
        }

        $request = $note->asaas_request;
        $client = Client::find($note->client_id);
        if (! $client || hash('sha256', Customers::validate($client)) !== $request['documentHash']) {
            throw new IntegrationException('O documento do tomador mudou. Confira a solicitação original.');
        }

        $service = NfseServiceCode::where('ativo', true)->find($note->nfse_service_code_id);
        if (! $service) {
            throw new IntegrationException('O serviço fiscal desta nota está indisponível.');
        }
        $mapping = ServiceMapping::validate($service->{'asaas_'.$note->asaas_environment} ?? []);
        if ($mapping['deductions'] > $note->valor) {
            throw new IntegrationException('Confira as deduções e o valor da nota.');
        }

        $mapping['taxes']['retainIss'] = $note->iss_retido === '1';
        $request['mapping'] = $mapping;
        $request['municipalServiceName'] = $mapping['name'] ?? $service->descricao;
        $request['effectiveDate'] = ($request['issueNow'] ?? false)
            ? $this->immediateEffectiveDate($note->asaas_environment)
            : $effectiveDate;

        $updated = Nfse::whereKey($note->id)->where('asaas_status', 'LOCAL_ERROR')
            ->whereNull('asaas_id')->whereNull('asaas_customer_id')->update([
                'asaas_status' => 'QUEUED',
                'status' => 'pendente',
                'ultimo_erro' => null,
                'aliquota' => $mapping['taxes']['iss'],
                'item_lista_servico' => $service->item_lista_servico ?? '',
                'asaas_request' => json_encode($request, JSON_THROW_ON_ERROR),
            ]);

        if (! $updated) {
            throw new IntegrationException('Esta solicitação já mudou de situação. Atualize a lista de NFS-e.');
        }
    }

    public function submit(Nfse $note): void
    {
        if (! $this->isCurrent($note) || $note->asaas_status !== 'QUEUED') {
            return;
        }

        try {
            $fiscal = $this->fiscal->forEmission();
            $request = $note->asaas_request;
            if (($request['retainIssConfirmed'] ?? null) !== true) {
                throw new IntegrationException('Confirme a retenção do ISS e solicite novamente a emissão desta nota.');
            }
            $client = Client::find($note->client_id);
            if (! $client || hash('sha256', Customers::document($client)) !== $request['documentHash']) {
                throw new IntegrationException('O documento do cliente mudou após a solicitação.');
            }
            $mapping = ServiceMapping::validate($request['mapping']);
            $taxes = ServiceMapping::taxes($mapping, $fiscal['simplesNacional']);
            $customer = $this->customers->resolve($client);
        } catch (IntegrationException $exception) {
            if ($exception->getCode() === 429 || $exception->getCode() >= 500) {
                return;
            }

            Nfse::whereKey($note->id)->where('asaas_status', 'QUEUED')->update([
                'asaas_status' => 'LOCAL_ERROR',
                'status' => 'erro',
                'ultimo_erro' => $exception->getMessage(),
            ]);

            return;
        }

        $claimed = Nfse::whereKey($note->id)->where('asaas_status', 'QUEUED')->update([
            'status' => 'processando',
            'asaas_status' => 'SUBMITTING',
            'asaas_customer_id' => $customer,
        ]);
        if (! $claimed) {
            return;
        }

        try {
            $remote = $this->api->post('invoices', [
                'customer' => $customer,
                'externalReference' => $note->asaas_reference,
                'serviceDescription' => $note->discriminacao,
                'observations' => $request['observations'] ?? '',
                'municipalServiceCode' => $mapping['code'],
                'municipalServiceName' => $request['municipalServiceName'],
                'effectiveDate' => $request['effectiveDate'],
                'value' => (float) $note->valor,
                'deductions' => (float) $mapping['deductions'],
                'taxes' => $taxes,
            ]);

            $this->apply($note->fresh(), $remote);
            $this->requestImmediateIssuance($note->fresh());
        } catch (IntegrationException $exception) {
            Nfse::whereKey($note->id)->where('asaas_status', 'SUBMITTING')->update([
                'ultimo_erro' => 'Envio sem confirmação. Conciliação pendente. '.$exception->getMessage(),
            ]);
        }
    }

    public function refresh(Nfse $note, ?string $hint = null): bool
    {
        if (! $this->isCurrent($note) || ! $note->asaas_customer_id) {
            return false;
        }

        $note->update(['asaas_checked_at' => now()]);
        $id = $note->asaas_id ?? $hint;
        if ($id) {
            $remote = $this->api->get('invoices/'.rawurlencode($id));
            if (($remote['id'] ?? null) !== $id) {
                return false;
            }
        } else {
            $list = $this->api->get('invoices', ['externalReference' => $note->asaas_reference, 'limit' => 2]);
            if (count($list['data'] ?? []) !== 1 || ($list['hasMore'] ?? false)) {
                return false;
            }
            $remote = $list['data'][0];
        }

        $applied = $this->apply($note, $remote);
        if (($remote['status'] ?? null) === 'SCHEDULED') {
            $this->requestImmediateIssuance($note->fresh(), allowRetry: true);
        }

        return $applied;
    }

    private function immediateEffectiveDate(string $environment): string
    {
        return $environment === 'sandbox' ? today()->addDay()->toDateString() : today()->toDateString();
    }

    private function requestImmediateIssuance(Nfse $note, bool $allowRetry = false): void
    {
        if (! $this->isCurrent($note) || $note->trashed()
            || $note->asaas_status !== 'SCHEDULED' || ! $note->asaas_id
            || ($note->asaas_request['issueNow'] ?? null) !== true
            || ($note->asaas_request['effectiveDate'] ?? '') < today()->toDateString()) {
            return;
        }

        $query = Nfse::whereKey($note->id)->where('asaas_status', 'SCHEDULED')
            ->whereNull('asaas_request->manualAuthorizationStartedAt');
        $startedAt = $note->asaas_request['authorizationStartedAt'] ?? null;
        if ($startedAt === null) {
            $claimed = $query->whereNull('asaas_request->authorizationStartedAt')
                ->update(['asaas_request->authorizationStartedAt' => now()->toIso8601String()]);
        } elseif ($allowRetry && Carbon::parse($startedAt)->lte(now()->subMinutes(self::AUTHORIZATION_RETRY_MINUTES))) {
            $claimed = $query->whereNull('asaas_request->authorizationRetriedAt')
                ->update(['asaas_request->authorizationRetriedAt' => now()->toIso8601String()]);
        } else {
            return;
        }

        if ($claimed) {
            $this->authorizeExisting($note, 'SCHEDULED');
        }
    }

    public function canRetryFiscalError(Nfse $note): bool
    {
        return $this->isCurrent($note) && ! $note->trashed() && $note->asaas_status === 'ERROR'
            && filled($note->asaas_id) && filled($note->asaas_customer_id);
    }

    public function retryFiscalError(Nfse $note): bool
    {
        if (! $this->canRetryFiscalError($note)) {
            throw new IntegrationException('A nota não está disponível para reenvio neste ambiente.');
        }

        $remote = $this->api->get('invoices/'.rawurlencode($note->asaas_id));
        $this->apply($note, $remote);
        if ($remote['status'] !== 'ERROR') {
            return false;
        }

        $this->fiscal->forEmission();
        $claimed = Nfse::whereKey($note->id)->where('asaas_status', 'ERROR')
            ->where(fn ($query) => $query->whereNull('asaas_request->manualAuthorizationStartedAt')
                ->orWhere('asaas_request->manualAuthorizationStartedAt', '<=', now()->subMinutes(self::AUTHORIZATION_RETRY_MINUTES)->toIso8601String()))
            ->update(['asaas_request->manualAuthorizationStartedAt' => now()->toIso8601String()]);
        if (! $claimed) {
            throw new IntegrationException('A situação da nota mudou ou já houve uma tentativa recente. Consulte a situação antes de tentar novamente.');
        }

        $this->authorizeExisting($note, 'ERROR');

        return true;
    }

    private function authorizeExisting(Nfse $note, string $expectedStatus): void
    {
        try {
            $path = 'invoices/'.rawurlencode($note->asaas_id);
            $result = $this->api->post($path.'/authorize');
            if (($result['id'] ?? null) === $note->asaas_id && ($result['status'] ?? 'SCHEDULED') !== 'SCHEDULED') {
                $this->apply($note->fresh(), $result);
            } else {
                $this->apply($note->fresh(), $this->api->get($path));
            }
        } catch (IntegrationException $exception) {
            Nfse::whereKey($note->id)->where('asaas_status', $expectedStatus)->update([
                'ultimo_erro' => 'Antecipação sem confirmação. A nota será consultada automaticamente. '.$exception->getMessage(),
            ]);
            if ($expectedStatus === 'ERROR') {
                throw $exception;
            }
        }
    }

    public function cancel(Nfse $note, string $reason): void
    {
        if (! $this->isCurrent($note) || ! $note->asaas_id || ! $this->fiscal->forEmission()['supportsCancellation']) {
            throw new IntegrationException('Cancelamento indisponível para esta nota.');
        }

        $claimed = Nfse::whereKey($note->id)->where('asaas_status', 'AUTHORIZED')
            ->whereNull('asaas_cancellation_requested_at')->update([
                'motivo_cancelamento' => $reason,
                'asaas_cancellation_requested_at' => now(),
            ]);
        if (! $claimed) {
            throw new IntegrationException('Já existe uma solicitação de cancelamento ou a nota mudou de situação.');
        }

        $remote = $this->api->post('invoices/'.rawurlencode($note->asaas_id).'/cancel', ['cancelOnlyOnAsaas' => false]);
        $this->apply($note->fresh(), $remote);
    }

    public function isCurrent(Nfse $note): bool
    {
        return $note->provider === 'asaas' && $note->asaas_environment === Api::environment();
    }

    private function apply(Nfse $note, array $remote): bool
    {
        $id = $remote['id'] ?? '';
        $status = $remote['status'] ?? '';
        if (! is_string($id) || ! preg_match('/^inv_[A-Za-z0-9]+$/D', $id)
            || ($note->asaas_id && $note->asaas_id !== $id)
            || ($remote['externalReference'] ?? null) !== $note->asaas_reference
            || ($remote['customer'] ?? null) !== $note->asaas_customer_id
            || ($remote['payment'] ?? null) || ($remote['installment'] ?? null)
            || ! is_string($status) || ! isset(self::STATUSES[$status])
            || in_array($status, ['QUEUED', 'SUBMITTING', 'LOCAL_ERROR'], true)) {
            throw new IntegrationException('Resposta fiscal do Asaas não corresponde à solicitação local.');
        }

        return DB::transaction(function () use ($note, $id, $status, $remote) {
            $current = Nfse::withTrashed()->lockForUpdate()->findOrFail($note->id);
            $resumed = $current->asaas_status === 'ERROR' && isset($current->asaas_request['manualAuthorizationStartedAt'])
                && in_array($status, ['SCHEDULED', 'SYNCHRONIZED'], true);
            if (! $resumed && ! $this->canTransition($current->asaas_status, $status)) {
                return true;
            }

            $changes = [
                'asaas_id' => $id,
                'asaas_status' => $status,
                'status' => self::STATUSES[$status][0],
                'ultimo_erro' => in_array($status, ['ERROR', 'CANCELLATION_DENIED'], true)
                    ? 'Confira o motivo no painel Asaas para a nota '.$id.'.'
                    : ($status === 'SCHEDULED' && isset($current->asaas_request['authorizationStartedAt']) ? $current->ultimo_erro : null),
            ];

            foreach (['number' => 'numero', 'validationCode' => 'codigo_verificacao', 'pdfUrl' => 'asaas_pdf_url',
                'xmlUrl' => 'asaas_xml_url'] as $field => $column) {
                if (is_string($remote[$field] ?? null) && $remote[$field] !== '') {
                    $changes[$column] = $remote[$field];
                }
            }

            if ($status === 'AUTHORIZED' && ! $current->data_emissao) {
                $date = $remote['effectiveDate'] ?? '';
                $changes['data_emissao'] = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? $date : now();
            }

            $current->update($changes);

            return true;
        });
    }

    private function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }

        return in_array($to, match ($from) {
            'SUBMITTING', 'SCHEDULED' => ['SCHEDULED', 'SYNCHRONIZED', 'AUTHORIZED', 'ERROR', 'PROCESSING_CANCELLATION', 'CANCELED', 'CANCELLATION_DENIED'],
            'SYNCHRONIZED' => ['AUTHORIZED', 'ERROR', 'PROCESSING_CANCELLATION', 'CANCELED', 'CANCELLATION_DENIED'],
            'ERROR' => ['AUTHORIZED', 'CANCELED'],
            'AUTHORIZED' => ['PROCESSING_CANCELLATION', 'CANCELED', 'CANCELLATION_DENIED'],
            'PROCESSING_CANCELLATION' => ['CANCELED', 'CANCELLATION_DENIED'],
            'CANCELLATION_DENIED' => ['CANCELED'],
            default => [],
        }, true);
    }
}
