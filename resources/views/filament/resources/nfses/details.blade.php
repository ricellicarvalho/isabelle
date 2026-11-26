<div style="display: grid; gap: 1rem">
    <x-filament::section heading="Dados da NFS-e" icon="heroicon-o-document-text" icon-color="primary" class="nfse-modal-section" compact>
        <dl style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr)); gap: .85rem">
            @foreach ($fields as $label => $value)
                @if (filled($value))
                    <div style="overflow-wrap: anywhere">
                        <dt><strong>{{ $label }}</strong></dt>
                        <dd>{{ $value }}</dd>
                    </div>
                @endif
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section heading="Serviço e documentos" icon="heroicon-o-paper-clip" icon-color="info" class="nfse-modal-section" compact>
        <p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $note->discriminacao }}</p>
        <div style="display: flex; align-items: center; gap: .75rem; flex-wrap: wrap; margin-top: 1rem">
            @if ($pdfUrl)
                <x-filament::button tag="a" :href="$pdfUrl" target="_blank" rel="noopener noreferrer" color="danger" icon="heroicon-o-document-arrow-down">
                    Baixar PDF
                </x-filament::button>
            @endif
            @if ($xmlUrl)
                <x-filament::button tag="a" :href="$xmlUrl" target="_blank" rel="noopener noreferrer" color="gray" outlined icon="heroicon-o-code-bracket">
                    Baixar XML
                </x-filament::button>
            @else
                <span>XML indisponível.</span>
            @endif
        </div>
    </x-filament::section>

    @if (filled($note->ultimo_erro))
        <x-filament::section heading="Último erro" icon="heroicon-o-exclamation-circle" icon-color="danger" class="nfse-modal-section" compact>
            <p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $note->ultimo_erro }}</p>
        </x-filament::section>
    @endif

    @if ($history->isNotEmpty() || $events->isNotEmpty())
        <x-filament::section heading="Acompanhamento da nota" icon="heroicon-o-clock" icon-color="info" class="nfse-modal-section" compact collapsible>
            <ul style="display: grid; gap: .65rem">
                @foreach ($events as $event)
                    <li>
                        <strong>{{ $eventLabels[$event->event] ?? 'Evento fiscal' }}</strong>
                        <div>{{ \Illuminate\Support\Carbon::parse($event->received_at)->format('d/m/Y H:i') }} · {{ $event->processed_at ? 'Processado' : 'Recebido' }}</div>
                    </li>
                @endforeach
                @foreach ($history as $log)
                    <li style="overflow-wrap: anywhere">
                        <strong>{{ $log->acao }}</strong>
                        <div>{{ $log->created_at?->format('d/m/Y H:i') }} · {{ $log->situacao }}</div>
                        @if (filled($log->mensagem))
                            <div>{{ $log->mensagem }}</div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</div>
