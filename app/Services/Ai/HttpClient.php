<?php

declare(strict_types=1);

namespace App\Services\Ai;

/** Minimal cURL client for provider APIs. */
class HttpClient
{
    /** @return array{0:int,1:string,2:string} status, body, content type */
    public function send(string $method, string $url, array $headers, mixed $body = null, int $timeout = 60): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new AiProviderException('Could not reach the AI provider: ' . $error);
        }
        if ($status >= 400) {
            $decoded = json_decode((string) $response, true);
            $msg = is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['error'] ?? $decoded['message'] ?? '') : '';
            throw new AiProviderException(sprintf('AI provider returned HTTP %d%s', $status, is_string($msg) && $msg !== '' ? ': ' . mb_substr($msg, 0, 300) : ''));
        }
        return [$status, (string) $response, $type];
    }

    public function json(string $url, array $headers, array $payload, int $timeout = 60): array
    {
        [, $body] = $this->send('POST', $url, array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers), json_encode($payload, JSON_UNESCAPED_UNICODE), $timeout);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new AiProviderException('AI provider returned an unreadable response.');
        }
        return $data;
    }
}
