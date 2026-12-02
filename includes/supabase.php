<?php
declare(strict_types=1);

class SupabaseException extends RuntimeException
{
    public readonly string $pgCode;
    public readonly int $httpStatus;

    public function __construct(string $message, string $pgCode = '', int $httpStatus = 500)
    {
        parent::__construct($message, $httpStatus);
        $this->pgCode = $pgCode;
        $this->httpStatus = $httpStatus;
    }
}

class SupabaseClient
{
    private string $url;
    private string $apiKey;

    public function __construct(string $url, string $apiKey)
    {
        $this->url = rtrim($url, '/');
        $this->apiKey = $apiKey;
    }

    public function request(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        array $extraHeaders = []
    ): array {
        $fullUrl = $this->url . $path;
        if ($query !== []) {
            $fullUrl .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        // Send only apikey (sb_publishable_* is not a JWT and must not be sent as Bearer)
        $headers = array_merge([
            'apikey: ' . $this->apiKey,
            'Accept: application/json',
        ], $extraHeaders);

        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
            if ($payload === false) {
                throw new RuntimeException('Gagal mengodekan payload JSON: ' . json_last_error_msg(), 500);
            }
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($fullUrl);
            if ($ch === false) {
                throw new RuntimeException('Gagal menginisialisasi cURL.', 500);
            }
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
            ];
            if ($payload !== null) {
                $opts[CURLOPT_POSTFIELDS] = $payload;
            }
            curl_setopt_array($ch, $opts);
            $rawBody = curl_exec($ch);
            $curlErr = curl_error($ch);
            $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($rawBody === false) {
                throw new SupabaseException('Koneksi ke Supabase gagal: ' . ($curlErr ?: 'cURL error'), '', 502);
            }
        } else {
            $httpOpts = [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'timeout' => 20,
                'ignore_errors' => true,
            ];
            if ($payload !== null) {
                $httpOpts['content'] = $payload;
            }
            $ctx = stream_context_create(['http' => $httpOpts]);
            $rawBody = @file_get_contents($fullUrl, false, $ctx);
            $statusCode = 0;
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $hdr) {
                    if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', $hdr, $m)) {
                        $statusCode = (int)$m[1];
                    }
                }
            }
            if ($rawBody === false) {
                throw new SupabaseException('Koneksi ke Supabase gagal melalui stream HTTP.', '', 502);
            }
        }

        $decoded = null;
        if (is_string($rawBody) && $rawBody !== '') {
            $tmp = json_decode($rawBody, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $decoded = $tmp;
            }
        }

        return [
            'status' => $statusCode,
            'data' => $decoded,
            'raw' => (string)$rawBody,
        ];
    }

    public function unwrap(array $res, string $context = 'Operasi database'): mixed
    {
        if ($res['status'] >= 400 || $res['status'] === 0) {
            $data = is_array($res['data']) ? $res['data'] : [];
            $pgCode = (string)($data['code'] ?? '');
            $msg = (string)($data['message'] ?? $data['details'] ?? $data['hint'] ?? ($res['raw'] !== '' ? $res['raw'] : 'HTTP ' . $res['status']));
            throw new SupabaseException("{$context}: {$msg}", $pgCode, $res['status'] > 0 ? $res['status'] : 502);
        }
        return $res['data'];
    }

    public function rpc(string $fnName, array $params = [], string $context = 'Operasi database'): mixed
    {
        $body = $params === [] ? new stdClass() : $params;
        $res = $this->request('POST', '/rest/v1/rpc/' . rawurlencode($fnName), [], $body);
        return $this->unwrap($res, $context);
    }

    public function select(string $table, array $query = [], string $context = 'Operasi database', array $extraHeaders = []): array
    {
        $res = $this->request('GET', '/rest/v1/' . rawurlencode($table), $query, null, $extraHeaders);
        $data = $this->unwrap($res, $context);
        return is_array($data) ? $data : [];
    }
}
