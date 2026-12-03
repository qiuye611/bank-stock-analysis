<?php
declare(strict_types=1);

namespace Bank\Data;

final class Http
{
    public function getJson(string $url, int $timeout = 25, array $headers = []): ?array
    {
        $raw = $this->get($url, $timeout, $headers);
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $json = json_decode($raw, true);
        return is_array($json) ? $json : null;
    }

    public function postJson(string $url, array $payload, int $timeout = 30, array $headers = [], ?int &$status = null): ?array
    {
        $status = null;
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $headerLines = array_merge(['Content-Type: application/json'], $headers);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) ?: null;
            curl_close($ch);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $json = json_decode($raw, true);
            return is_array($json) ? $json : ['raw' => $raw];
        }
        return null;
    }

    public function get(string $url, int $timeout = 25, array $headers = []): ?string
    {
        $headerLines = array_merge([
            'User-Agent: Mozilla/5.0',
            'Referer: https://quote.eastmoney.com/',
        ], $headers);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_HTTPHEADER => $headerLines,
            ]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if (is_string($raw) && $raw !== '' && ($code === 0 || $code < 400)) {
                return $raw;
            }
        }
        $ctx = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'header' => "User-Agent: Mozilla/5.0\r\nReferer: https://quote.eastmoney.com/\r\n",
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
