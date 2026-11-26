<?php

namespace App\Services\Asaas;

use Illuminate\Support\Facades\Validator;

class ServiceMapping
{
    public const RATES = ['iss', 'inss', 'ir', 'pis', 'cofins', 'csll'];

    public static function validate(array $mapping): array
    {
        $rules = [
            'approved' => 'accepted',
            'code' => 'required|string|max:40|regex:/^[0-9.]+$/',
            'name' => 'nullable|string|max:255',
            'deductions' => 'required|numeric|min:0',
            'taxes' => 'required|array:retainIss,iss,inss,ir,pis,cofins,csll,federalServiceTaxCode,nbsCode,taxSituationCode,taxClassificationCode,operationIndicatorCode,pisCofinsTaxStatus,operationPis,operationCofins',
            'taxes.retainIss' => 'nullable|boolean',
            'taxes.federalServiceTaxCode' => 'required|regex:/^[0-9]{6}$/',
            'taxes.nbsCode' => 'nullable|regex:/^[0-9.]+$/|max:20',
            'taxes.taxSituationCode' => 'nullable|regex:/^[0-9]{3}$/',
            'taxes.taxClassificationCode' => 'nullable|regex:/^[0-9]{6}$/',
            'taxes.operationIndicatorCode' => 'nullable|regex:/^[0-9]{6}$/',
            'taxes.pisCofinsTaxStatus' => 'nullable|regex:/^[A-Z_]+$/|max:80',
            'taxes.operationPis' => 'nullable|numeric|min:0|max:100',
            'taxes.operationCofins' => 'nullable|numeric|min:0|max:100',
        ];

        foreach (self::RATES as $rate) {
            $rules["taxes.{$rate}"] = 'required|numeric|min:0|max:100';
        }

        $validator = Validator::make($mapping, $rules);
        if ($validator->fails()) {
            throw new IntegrationException('O serviço precisa de mapeamento fiscal completo e confirmado para este ambiente.');
        }

        $mapping = $validator->validated();
        $code = $mapping['taxes']['federalServiceTaxCode'];
        if (in_array(substr($code, 0, 4), ['2505', '1509', '1712', '1005'], true)
            || in_array($mapping['taxes']['operationIndicatorCode'] ?? null, ['020101', '020201', '020301'], true)) {
            throw new IntegrationException('Esse serviço exige informações adicionais por operação.');
        }

        return $mapping;
    }

    public static function isReady(array $mapping): bool
    {
        try {
            self::validate($mapping);

            return true;
        } catch (IntegrationException) {
            return false;
        }
    }

    public static function taxes(array $mapping, bool $simples): array
    {
        $taxes = array_filter($mapping['taxes'], static fn ($value) => $value !== null && $value !== '');
        $taxes['retainIss'] = (bool) $taxes['retainIss'];
        foreach ([...self::RATES, 'operationPis', 'operationCofins'] as $rate) {
            if (isset($taxes[$rate])) {
                $taxes[$rate] = (float) $taxes[$rate];
            }
        }

        if ($simples) {
            foreach (['pis', 'cofins', 'csll', 'operationPis', 'operationCofins', 'pisCofinsTaxStatus'] as $field) {
                if (! empty($taxes[$field])) {
                    throw new IntegrationException('Revise PIS, COFINS e CSLL para o regime do Simples Nacional.');
                }
                unset($taxes[$field]);
            }
        } elseif (empty($taxes['pisCofinsTaxStatus'])) {
            throw new IntegrationException('Informe a situação tributária de PIS/COFINS para o regime normal.');
        }

        return $taxes;
    }
}
