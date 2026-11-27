<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-300">
        Parcelas de contratos por mês de vencimento. A situação da NFS-e considera os vínculos no ambiente
        {{ config('asaas.environment') === 'production' ? 'de produção' : 'Sandbox' }}.
    </p>

    {{ $this->table }}
</x-filament-panels::page>
