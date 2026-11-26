<div class="space-y-4">
    <p><strong>Ambiente:</strong> {{ $environment === 'sandbox' ? 'Sandbox / Homologação' : ($environment === 'production' ? 'Produção' : 'Indefinido') }}</p>

    @if ($portalConfirmedLocally !== null)
        <p>
            <strong>Confirmação do Portal Nacional no Isabelle:</strong>
            {{ $portalConfirmedLocally ? 'Configurada' : 'Pendente' }}
        </p>
    @endif

    @if ($error !== null)
        <p role="alert"><strong>Falha na consulta fiscal:</strong> {{ $error }}</p>
    @else
        <p role="status"><strong>Consulta fiscal concluída.</strong></p>

        <dl class="grid gap-4 sm:grid-cols-2">
            @foreach ([
                'companyName' => 'Razão social',
                'cpfCnpj' => 'CPF/CNPJ',
                'cityName' => 'Município',
                'cityIbgeCode' => 'Código IBGE',
                'cityState' => 'UF',
                'municipalInscription' => 'Inscrição municipal',
                'taxRegime' => 'Regime tributário da conta',
                'simplesNacional' => 'Optante pelo Simples Nacional',
                'useNationalPortal' => 'Portal Nacional ativo',
                'certificateSent' => 'Certificado cadastrado no Asaas',
                'authenticationType' => 'Tipo de autenticação fiscal',
                'rpsSerie' => 'Série de emissão no Asaas (RPS/DPS)',
                'rpsNumber' => 'Último número informado pelo Asaas (RPS/DPS)',
                'supportsCancellation' => 'Cancelamento via integração',
            ] as $key => $label)
                @php($value = $settings[$key] ?? null)
                <div>
                    <dt class="font-semibold">{{ $label }}</dt>
                    <dd>{{ is_bool($value) ? ($value ? 'Sim' : 'Não') : (filled($value) ? $value : 'Não informado pelo Asaas') }}</dd>
                </div>
            @endforeach
        </dl>
    @endif
</div>
