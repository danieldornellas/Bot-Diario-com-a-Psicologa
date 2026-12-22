<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;

final class SupabaseClient
{
    private string $baseUrl;
    private string $apiKey;

    public function __construct(?string $url = null, ?string $key = null)
    {
        $this->baseUrl = rtrim($url ?? Config::require('SUPABASE_URL'), '/') . '/rest/v1';
        $this->apiKey = $key ?? Config::require('SUPABASE_KEY');
    }

    /**
     * @param array<string, string|array<int, string>> $query
     * @return array<int, array<string, mixed>>
     */
    public function select(string $table, array $query = []): array
    {
        $res = $this->request('GET', $table, $query);
        return is_array($res) ? $res : [];
    }

    /**
     * @param array<string, string|array<int, string>> $query
     * @return array<string, mixed>|null
     */
    public function selectOne(string $table, array $query = []): ?array
    {
        $query['limit'] = '1';
        $rows = $this->select($table, $query);
        return $rows[0] ?? null;
    }

    /**
     * Insere um ou mais registros.
     * Quando $ignoreDuplicates=true, conflitos de UNIQUE retornam array vazio [] sem erro.
     *
     * @param array<string, mixed>|array<int, array<string, mixed>> $data
     * @return array<int, array<string, mixed>>
     */
    public function insert(
        string $table,
        array $data,
        bool $ignoreDuplicates = false,
        ?string $onConflict = null
    ): array {
        $query = [];
        $prefer = ['return=representation'];

        if ($ignoreDuplicates) {
            $prefer[] = 'resolution=ignore-duplicates';
        }
        if ($onConflict !== null && $onConflict !== '') {
            $query['on_conflict'] = $onConflict;
        }

        $res = $this->request('POST', $table, $query, $data, [
            'Prefer: ' . implode(',', $prefer),
        ]);

        return is_array($res) ? $res : [];
    }

    /**
     * @param array<string, mixed>|array<int, array<string, mixed>> $data
     * @return array<int, array<string, mixed>>
     */
    public function upsert(string $table, array $data, string $onConflict): array
    {
        $res = $this->request(
            'POST',
            $table,
            ['on_conflict' => $onConflict],
            $data,
            ['Prefer: resolution=merge-duplicates,return=representation']
        );

        return is_array($res) ? $res : [];
    }

    /**
     * @param array<string, string|array<int, string>> $filters
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    public function update(string $table, array $filters, array $data): array
    {
        $res = $this->request(
            'PATCH',
            $table,
            $filters,
            $data,
            ['Prefer: return=representation']
        );

        return is_array($res) ? $res : [];
    }

    /**
     * @param array<string, string|array<int, string>> $filters
     * @return array<int, array<string, mixed>>
     */
    public function delete(string $table, array $filters): array
    {
        $res = $this->request(
            'DELETE',
            $table,
            $filters,
            null,
            ['Prefer: return=representation']
        );

        return is_array($res) ? $res : [];
    }

    /**
     * @param array<string, string|array<int, string>> $query
     * @param array<mixed>|null $body
     * @param array<int, string> $extraHeaders
     * @return mixed
     */
    private function request(
        string $method,
        string $table,
        array $query = [],
        ?array $body = null,
        array $extraHeaders = []
    ): mixed {
        $url = $this->baseUrl . '/' . ltrim($table, '/');
        $queryString = $this->buildQueryString($query);
        if ($queryString !== '') {
            $url .= '?' . $queryString;
        }

        $headers = array_merge([
            'apikey: ' . $this->apiKey,
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ], $extraHeaders);

        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Não foi possível inicializar cURL para Supabase.');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);

        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($payload === false) {
                curl_close($ch);
                throw new \RuntimeException('Falha ao serializar JSON para Supabase.');
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $rawResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            Config::log('Supabase cURL error', ['method' => $method, 'table' => $table, 'error' => $curlError]);
            throw new \RuntimeException("Erro de rede ao acessar Supabase ({$table}): {$curlError}");
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            Config::log('Supabase HTTP error', [
                'method' => $method,
                'table' => $table,
                'status' => $statusCode,
                'response' => $rawResponse,
            ]);
            throw new \RuntimeException("Supabase retornou HTTP {$statusCode} em {$table}: {$rawResponse}");
        }

        if (trim((string) $rawResponse) === '') {
            return [];
        }

        $decoded = json_decode((string) $rawResponse, true);
        return $decoded ?? [];
    }

    /**
     * Suporta múltiplos filtros na mesma coluna (ex: ['entry_date' => ['gte.2026-12-01', 'lte.2026-12-07']]).
     *
     * @param array<string, string|array<int, string>> $query
     */
    private function buildQueryString(array $query): string
    {
        $parts = [];
        foreach ($query as $key => $value) {
            $encodedKey = rawurlencode((string) $key);
            if (is_array($value)) {
                foreach ($value as $single) {
                    $parts[] = $encodedKey . '=' . rawurlencode((string) $single);
                }
            } else {
                $parts[] = $encodedKey . '=' . rawurlencode((string) $value);
            }
        }
        return implode('&', $parts);
    }
}
