<?php

declare(strict_types=1);

namespace App\Core\Storage;

use RuntimeException;

/**
 * S3-compatible object storage (AWS S3, MinIO, Cloudflare R2, Wasabi, DO Spaces)
 * using AWS Signature V4 over cURL, so no SDK dependency is required.
 */
final class S3Disk implements Disk
{
    /** @param array{endpoint: string, region: string, bucket: string, key: string, secret: string, path_style: bool} $config */
    public function __construct(private array $config, private string $prefix, private string $cacheDir)
    {
    }

    public function put(string $path, string $contents): void
    {
        $this->request('PUT', $this->key($path), $contents);
    }

    public function putFile(string $path, string $localFile, bool $move = true): void
    {
        $this->request('PUT', $this->key($path), null, $localFile);
        if ($move) {
            @unlink($localFile);
        }
    }

    public function get(string $path): string
    {
        return $this->request('GET', $this->key($path))['body'];
    }

    public function exists(string $path): bool
    {
        return $this->request('HEAD', $this->key($path), null, null, false)['status'] === 200;
    }

    public function delete(string $path): void
    {
        $this->request('DELETE', $this->key($path), null, null, false);
    }

    public function deleteDirectory(string $path): void
    {
        foreach ($this->files($path, true) as $file) {
            $this->delete($file);
        }
    }

    public function size(string $path): int
    {
        $res = $this->request('HEAD', $this->key($path), null, null, false);
        return (int) ($res['headers']['content-length'] ?? 0);
    }

    public function localPath(string $path): string
    {
        $local = rtrim($this->cacheDir, '/') . '/s3/' . sha1($this->key($path)) . '-' . basename($path);
        if (!is_file($local)) {
            @mkdir(dirname($local), 0775, true);
            file_put_contents($local, $this->get($path));
        }
        return $local;
    }

    public function files(string $directory, bool $recursive = false): array
    {
        $prefix = $this->key($directory === '' ? '' : rtrim($directory, '/') . '/');
        $query = ['list-type' => '2', 'prefix' => $prefix];
        if (!$recursive) {
            $query['delimiter'] = '/';
        }
        $out = [];
        do {
            $res = $this->request('GET', '', null, null, true, $query);
            $xml = simplexml_load_string($res['body']);
            if ($xml === false) {
                break;
            }
            foreach ($xml->Contents as $item) {
                $out[] = substr((string) $item->Key, strlen($this->prefix) + 1);
            }
            $token = (string) ($xml->NextContinuationToken ?? '');
            $query['continuation-token'] = $token;
        } while ($token !== '');
        return $out;
    }

    public function lastModified(string $path): int
    {
        $res = $this->request('HEAD', $this->key($path), null, null, false);
        return (int) strtotime((string) ($res['headers']['last-modified'] ?? 'now'));
    }

    private function key(string $path): string
    {
        return trim($this->prefix, '/') . '/' . ($path === '' ? '' : PathGuard::clean(rtrim($path, '/')) . (str_ends_with($path, '/') ? '/' : ''));
    }

    /**
     * @param array<string, string> $query
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function request(string $method, string $key, ?string $body = null, ?string $file = null, bool $throw = true, array $query = []): array
    {
        $endpoint = rtrim($this->config['endpoint'] ?: "https://s3.{$this->config['region']}.amazonaws.com", '/');
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $scheme = (string) parse_url($endpoint, PHP_URL_SCHEME);
        $bucket = $this->config['bucket'];
        if ($this->config['path_style']) {
            $uri = '/' . $bucket . ($key === '' ? '/' : '/' . $this->encodeKey($key));
        } else {
            $host = $bucket . '.' . $host;
            $uri = '/' . $this->encodeKey($key);
        }
        ksort($query);
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $payloadHash = $file !== null ? hash_file('sha256', $file) : hash('sha256', $body ?? '');
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= "{$k}:{$v}\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonical = implode("\n", [$method, $uri, $qs, $canonicalHeaders, $signedHeaders, $payloadHash]);
        $scope = "{$date}/{$this->config['region']}/s3/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n" . hash('sha256', $canonical);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $this->config['secret'], true);
        $kRegion = hash_hmac('sha256', $this->config['region'], $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $toSign, $kSigning);
        $auth = "AWS4-HMAC-SHA256 Credential={$this->config['key']}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $ch = curl_init("{$scheme}://{$host}{$uri}" . ($qs !== '' ? "?{$qs}" : ''));
        $httpHeaders = ["Authorization: {$auth}", "x-amz-content-sha256: {$payloadHash}", "x-amz-date: {$amzDate}"];
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_TIMEOUT => 600,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        $fh = null;
        if ($file !== null) {
            $fh = fopen($file, 'rb');
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_INFILE, $fh);
            curl_setopt($ch, CURLOPT_INFILESIZE, (int) filesize($file));
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $httpHeaders);
        $resBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
        if ($throw && ($resBody === false || $status >= 300)) {
            throw new RuntimeException("S3 {$method} failed ({$status}) {$err}");
        }
        return ['status' => $status, 'body' => (string) $resBody, 'headers' => $responseHeaders];
    }

    private function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }
}
