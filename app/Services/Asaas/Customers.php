<?php

namespace App\Services\Asaas;

use App\Models\Client;
use App\Support\FiscalDocument;
use Illuminate\Support\Facades\DB;

class Customers
{
    public function __construct(private Api $api) {}

    public static function document(Client $client): string
    {
        $document = FiscalDocument::digits($client->cnpj_cpf);
        if (! preg_match('/^[0-9.\/\-\s]+$/D', (string) $client->cnpj_cpf)
            || ! FiscalDocument::isValid($document)
            || ! FiscalDocument::isCompatibleWithPersonType($document, $client->tipo_pessoa)) {
            throw new IntegrationException('Confira o CPF/CNPJ e o tipo de pessoa do cliente.');
        }

        return $document;
    }

    public static function validate(Client $client): string
    {
        $document = self::document($client);
        $invalid = array_filter([
            'nome ou razão social' => blank($client->razao_social),
            'e-mail válido' => ! filter_var($client->email, FILTER_VALIDATE_EMAIL),
            'CEP com 8 dígitos' => strlen(FiscalDocument::digits($client->cep)) !== 8,
            'logradouro' => blank($client->endereco),
            'número do endereço' => blank($client->numero),
            'bairro' => blank($client->bairro),
        ]);

        if ($invalid !== []) {
            throw new IntegrationException('Corrija no cadastro do cliente: '.implode(', ', array_keys($invalid)).'.');
        }

        return $document;
    }

    public function resolve(Client $client): string
    {
        $document = self::validate($client);
        $postalCode = FiscalDocument::digits($client->cep);

        $key = ['environment' => Api::environment(), 'document' => $document];
        DB::table('asaas_customers')->insertOrIgnore($key);
        $row = DB::table('asaas_customers')->where($key)->first();
        $reference = "isabelle-client-{$client->id}";

        if ($row->remote_id) {
            $remote = $this->api->get('customers/'.rawurlencode($row->remote_id));
        } else {
            $list = $this->api->get('customers', ['cpfCnpj' => $document, 'limit' => 2]);
            if (! is_array($list['data'] ?? null) || count($list['data']) > 1 || ($list['hasMore'] ?? false)) {
                throw new IntegrationException('Cadastro do cliente no Asaas requer conferência manual.');
            }

            $remote = $list['data'][0] ?? null;
            if ($remote === null) {
                $claimed = DB::table('asaas_customers')->where($key)->whereNull('remote_id')
                    ->whereNull('creation_started_at')->update(['creation_started_at' => now()]);
                if (! $claimed) {
                    throw new IntegrationException('Cadastro do cliente já solicitado. Confira o resultado no Asaas.');
                }

                $remote = $this->api->post('customers', [
                    'name' => $client->razao_social,
                    'cpfCnpj' => $document,
                    'email' => $client->email,
                    'postalCode' => $postalCode,
                    'address' => $client->endereco,
                    'addressNumber' => $client->numero,
                    'province' => $client->bairro,
                    'externalReference' => $reference,
                    'notificationDisabled' => true,
                ]);
            }
        }

        $id = $remote['id'] ?? '';
        if (! is_string($id) || ! preg_match('/^cus_[A-Za-z0-9]+$/D', $id)
            || preg_replace('/\D/', '', (string) ($remote['cpfCnpj'] ?? '')) !== $document
            || ($remote['deleted'] ?? false) || ($row->remote_id && $row->remote_id !== $id)) {
            throw new IntegrationException('Não foi possível confirmar a identidade do cadastro no Asaas.');
        }

        $differences = array_filter([
            'nome ou razão social' => strcasecmp(trim((string) ($remote['name'] ?? '')), trim($client->razao_social)) !== 0,
            'CEP' => FiscalDocument::digits($remote['postalCode'] ?? null) !== $postalCode,
            'logradouro' => strcasecmp(trim((string) ($remote['address'] ?? '')), trim($client->endereco)) !== 0,
            'número do endereço' => trim((string) ($remote['addressNumber'] ?? '')) !== trim($client->numero),
            'bairro' => strcasecmp(trim((string) ($remote['province'] ?? '')), trim($client->bairro)) !== 0,
        ]);
        if ($differences !== []) {
            throw new IntegrationException('Cadastro divergente no Asaas ('.$id.'): '.implode(', ', array_keys($differences)).'.');
        }

        DB::table('asaas_customers')->where($key)->whereNull('remote_id')->update(['remote_id' => $id]);

        return $id;
    }
}
