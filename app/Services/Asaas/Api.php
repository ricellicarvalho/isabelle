<?php

namespace App\Services\Asaas;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class Api
{
    public static function environment(): string
    {
        $environment = config('asaas.environment');

        if ($environment === 'sandbox' || ($environment === 'production'
            && config('asaas.production_enabled') === true && app()->environment('production') && ! app()->runningUnitTests())) {
            return $environment;
        }

        throw new IntegrationException('Ambiente do Asaas indisponível.');
    }

    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query);
    }

    public function post(string $path, ?array $data = null): array
    {
        return $this->request('POST', $path, $data);
    }

    private function request(string $method, string $path, ?array $data): array
    {
        $environment = self::environment();
        $key = config("asaas.{$environment}.key");
        $prefix = $environment === 'sandbox' ? '$aact_hmlg_' : '$aact_prod_';
        if (! is_string($key) || ! str_starts_with($key, $prefix)) {
            throw new IntegrationException('Configure a chave de API do ambiente Asaas ativo.');
        }

        $pauseKey = "asaas:rate-limited:{$environment}";
        if (Cache::has($pauseKey)) {
            throw new IntegrationException('O Asaas limitou as requisições temporariamente.', 429);
        }

        $host = $environment === 'sandbox' ? 'api-sandbox.asaas.com' : 'api.asaas.com';
        try {
            $request = Http::acceptJson()->asJson()->withUserAgent('Isabelle/1.0')
                ->withHeaders(['access_token' => $key])->withoutRedirecting()->connectTimeout(5)->timeout(15);
            $url = "https://{$host}/v3/{$path}";
            $response = match (true) {
                $method === 'GET' => $request->get($url, $data),
                $data === null => $request->send('POST', $url),
                default => $request->post($url, $data),
            };
        } catch (ConnectionException) {
            throw new IntegrationException('Falha de comunicação com o Asaas.');
        }

        if ($response->status() === 429) {
            $seconds = max(60, min(3600, (int) $response->header('Retry-After')));
            Cache::put($pauseKey, true, $seconds);
        }

        if (! $response->successful() || ! is_array($response->json())) {
            $status = $response->status();
            throw new IntegrationException("Asaas retornou HTTP {$status}.", $status);
        }

        return $response->json();
    }
}
