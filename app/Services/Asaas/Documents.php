<?php

namespace App\Services\Asaas;

use App\Models\Nfse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class Documents
{
    public function download(Nfse $note, string $format): Response
    {
        abort_unless($note->data_emissao, 404);
        $url = $format === 'pdf' ? $note->asaas_pdf_url : $note->asaas_xml_url;
        $parts = parse_url((string) $url);
        $host = $parts['host'] ?? '';
        abort_unless(($parts['scheme'] ?? '') === 'https'
            && ($host === 'asaas.com' || str_ends_with($host, '.asaas.com'))
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']), 404);

        try {
            $response = Http::withoutRedirecting()->timeout(15)->connectTimeout(5)->get($url);
        } catch (ConnectionException) {
            abort(502, 'Documento temporariamente indisponível.');
        }

        $bytes = $response->body();
        abort_unless($response->successful() && strlen($bytes) <= 10 * 1024 * 1024
            && ($format === 'pdf' ? str_starts_with($bytes, '%PDF-') : str_starts_with(ltrim($bytes), '<')), 502);

        return response($bytes, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/xml',
            'Content-Disposition' => ($format === 'pdf' ? 'inline' : 'attachment')."; filename=\"NFSe-{$note->id}.{$format}\"",
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
