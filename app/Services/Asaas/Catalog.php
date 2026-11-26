<?php

namespace App\Services\Asaas;


class Catalog
{
    public function __construct(private Api $api) {}

    public function federalServiceExists(string $code): bool
    {
        if (! preg_match('/^[0-9]{6}$/D', $code)) {
            throw new IntegrationException('Informe um código de tributação nacional com seis dígitos.');
        }

        $result = $this->api->get('fiscalInfo/federalServiceCodes', ['code' => $code, 'limit' => 10]);
        if (! is_array($result['data'] ?? null)) {
            throw new IntegrationException('O catálogo nacional retornou uma resposta inválida.');
        }

        return collect($result['data'])->contains(fn ($entry) => ($entry['code'] ?? null) === $code);
    }
}
