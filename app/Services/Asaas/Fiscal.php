<?php

namespace App\Services\Asaas;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class Fiscal
{
    public const LOCAL_FIELDS = [
        'cpfCnpj' => 'cnpj',
        'companyName' => 'razao_social',
        'cityName' => 'nome_municipio',
        'cityIbgeCode' => 'municipio_ibge',
        'cityState' => 'uf',
        'address' => 'endereco',
        'addressNumber' => 'numero',
        'complement' => 'complemento',
        'province' => 'bairro',
        'postalCode' => 'cep',
        'phone' => 'telefone',
        'email' => 'email',
        'municipalInscription' => 'inscricao_municipal',
        'simplesNacional' => 'simples_nacional',
        'cnae' => 'codigo_cnae',
        'specialTaxRegime' => 'regime_especial_tributacao',
        'serviceListItem' => 'item_lista_servico',
        'rpsSerie' => 'serie_rps',
    ];

    public function __construct(private Api $api) {}

    public function read(): array
    {
        $fiscal = $this->api->get('fiscalInfo/');
        if (($fiscal['object'] ?? null) !== 'customerFiscalInfo' || ! is_bool($fiscal['simplesNacional'] ?? null)) {
            throw new IntegrationException('As informações fiscais recebidas do Asaas estão incompletas.');
        }

        $municipal = $this->api->get('fiscalInfo/municipalOptions');

        $company = $this->api->get('myAccount/commercialInfo/');
        $account = Arr::only($company, ['cpfCnpj', 'companyName', 'taxRegime', 'address', 'addressNumber',
            'complement', 'province', 'postalCode', 'phone']) + [
                'cityName' => data_get($company, 'city.name'),
                'cityIbgeCode' => data_get($company, 'city.ibgeCode'),
                'cityState' => data_get($company, 'city.state'),
            ];

        return Arr::only($fiscal, [...array_keys(self::LOCAL_FIELDS), 'rpsNumber', 'loteNumber',
            'certificateSent', 'useNationalPortal', 'nationalPortalTaxCalculationRegime', 'serviceProvisionCityDefaultType',
            'nbsCode', 'culturalProjectsPromoter']) + [
                'supportsCancellation' => ($municipal['supportsCancellation'] ?? null) === true,
                'authenticationType' => $municipal['authenticationType'] ?? null,
            ] + $account;
    }

    public function snapshot(): ?object
    {
        return DB::table('asaas_fiscal_snapshots')->where('environment', Api::environment())->first();
    }

    public function import(array $settings): void
    {
        DB::table('asaas_fiscal_snapshots')->upsert([[
            'environment' => Api::environment(),
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'synced_at' => now(),
        ]], ['environment'], ['settings', 'synced_at']);
    }

    public function nationalPortalConfirmed(): bool
    {
        return config('asaas.'.Api::environment().'.national_portal_confirmed') === true;
    }

    public function forEmission(): array
    {
        if (! $this->nationalPortalConfirmed()) {
            throw new IntegrationException('Confirme o Portal Nacional no painel Asaas antes de habilitar a emissão.');
        }

        $settings = $this->read();
        if (array_key_exists('useNationalPortal', $settings) && $settings['useNationalPortal'] !== true) {
            throw new IntegrationException('O Asaas não confirmou o Portal Nacional como emissor ativo.');
        }
        if ((string) ($settings['cityIbgeCode'] ?? '') !== '1709500') {
            throw new IntegrationException('Confira o município do prestador no cadastro da conta Asaas. O Isabelle está configurado para Gurupi/TO.');
        }
        if (($settings['certificateSent'] ?? null) !== true) {
            throw new IntegrationException('Confira o certificado digital nas configurações fiscais do Asaas.');
        }

        return $settings;
    }
}
