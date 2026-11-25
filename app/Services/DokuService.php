<?php

namespace App\Services;

use App\Exceptions\DokuRefundUnsupportedException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class DokuService
{
    private string $clientId;
    private string $secretKey;
    private string $privateKey;
    private string $baseUrl;

    public function __construct()
    {
        $this->clientId = config('services.doku.client_id');
        $this->secretKey = config('services.doku.secret_key');
        $privateKeyPath = config('services.doku.private_key');

        if (!file_exists($privateKeyPath)) {
            throw new \RuntimeException('Private key tidak ditemukan: ' . $privateKeyPath);
        }

        $this->privateKey = file_get_contents($privateKeyPath);
        $this->baseUrl = rtrim(config('services.doku.base_url', 'https://api-sandbox.doku.com'), '/');
    }

    public function getB2BToken(): array
    {
        $timestamp = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $stringToSign = $this->clientId . '|' . $timestamp;
        $signature = $this->generateTokenSignature($stringToSign);

        $response = Http::timeout(15)->withHeaders([
            'Content-Type' => 'application/json',
            'X-TIMESTAMP'  => $timestamp,
            'X-CLIENT-KEY' => $this->clientId,
            'X-SIGNATURE'  => $signature,
        ])->post($this->baseUrl . '/authorization/v1/access-token/b2b', [
            'grantType' => 'client_credentials',
        ]);

        return $this->responseData($response);
    }

    private function generateTokenSignature(string $stringToSign): string
    {
        if (empty($this->privateKey)) {
            throw new \RuntimeException('DOKU private key belum dikonfigurasi.');
        }

        $formattedPrivateKey = $this->formatPrivateKey($this->privateKey);
        $privateKey = openssl_pkey_get_private($formattedPrivateKey);

        if (!$privateKey) {
            throw new \RuntimeException('DOKU private key tidak valid: ' . openssl_error_string());
        }

        if (!openssl_sign($stringToSign, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Gagal membuat DOKU RSA signature.');
        }

        return base64_encode($signature);
    }

    private function formatPrivateKey(string $key): string
    {
        if (str_contains($key, '-----BEGIN PRIVATE KEY-----')) {
            return $key;
        }

        $key = trim(preg_replace('/\s+/', '', $key));
        $key = chunk_split($key, 64, "\n");

        return "-----BEGIN PRIVATE KEY-----\n" . $key . "-----END PRIVATE KEY-----";
    }

    public function createQrisPayment(string $reference, int $amount): array
    {
        $tokenResponse = $this->getB2BToken();
        $accessToken = $tokenResponse['accessToken'] ?? $tokenResponse['access_token'] ?? null;

        if (!$accessToken) {
            throw new \RuntimeException('DOKU access token was not returned.');
        }

        $timestamp = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $endpoint = '/snap-adapter/b2b/v1.0/qr/qr-mpm-generate';

        $body = [
            'partnerReferenceNo' => $reference,
            'amount' => [
                'value'    => number_format($amount, 2, '.', ''),
                'currency' => 'IDR',
            ],
            'merchantId' => config('services.doku.merchant_id'),
            'terminalId' => config('services.doku.terminal_id'),
            'validityPeriod' => now()->addHours(1)->toIso8601String(),
            'additionalInfo' => [
                'postalCode' => config('services.doku.postal_code'),
                'feeType'    => '1',
            ],
        ];

        $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($bodyJson === false) {
            throw new \RuntimeException('Failed to encode DOKU request body.');
        }

        $hashedBody = strtolower(hash('sha256', $bodyJson));
        $stringToSign = "POST:{$endpoint}:{$accessToken}:{$hashedBody}:{$timestamp}";
        $signature = base64_encode(hash_hmac('sha512', $stringToSign, $this->secretKey, true));
        $externalId = (string) ((int) (microtime(true) * 1000));

        try {
            $response = Http::timeout(15)->withHeaders([
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type'   => 'application/json',
                'Accept'         => '*/*',
                'X-PARTNER-ID'   => $this->clientId,
                'X-EXTERNAL-ID'  => $externalId,
                'X-TIMESTAMP'    => $timestamp,
                'X-SIGNATURE'    => $signature,
                'CHANNEL-ID'     => 'H2H',
            ])->withBody($bodyJson, 'application/json')->post($this->baseUrl . $endpoint);

            return $this->responseData($response);
        } catch (ConnectionException $e) {
            throw new \RuntimeException('DOKU request failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function queryQrisPayment(string $originalReferenceNo, string $originalPartnerReferenceNo): array
    {
        $tokenResponse = $this->getB2BToken();
        $accessToken = $tokenResponse['accessToken'] ?? $tokenResponse['access_token'] ?? null;

        if (!$accessToken) {
            throw new \RuntimeException('DOKU access token was not returned.');
        }

        $timestamp = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $endpoint = '/snap-adapter/b2b/v1.0/qr/qr-mpm-query';

        $body = [
            'originalReferenceNo'        => $originalReferenceNo,
            'originalPartnerReferenceNo' => $originalPartnerReferenceNo,
            'serviceCode'                => '47',
            'merchantId'                 => config('services.doku.merchant_id'),
        ];

        $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($bodyJson === false) {
            throw new \RuntimeException('Failed to encode DOKU request body.');
        }

        $hashedBody = strtolower(hash('sha256', $bodyJson));
        $stringToSign = "POST:{$endpoint}:{$accessToken}:{$hashedBody}:{$timestamp}";
        $signature = base64_encode(hash_hmac('sha512', $stringToSign, $this->secretKey, true));
        $externalId = (string) ((int) (microtime(true) * 1000));

        try {
            $response = Http::timeout(15)->withHeaders([
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type'   => 'application/json',
                'Accept'         => '*/*',
                'X-PARTNER-ID'   => $this->clientId,
                'X-EXTERNAL-ID'  => $externalId,
                'X-TIMESTAMP'    => $timestamp,
                'X-SIGNATURE'    => $signature,
                'CHANNEL-ID'     => 'H2H',
            ])->withBody($bodyJson, 'application/json')->post($this->baseUrl . $endpoint);

            return $this->responseData($response);
        } catch (ConnectionException $e) {
            throw new \RuntimeException('DOKU request failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function refundQrisPayment(
        string $originalPartnerReferenceNo,
        string $originalReferenceNo,
        string $refundPartnerReferenceNo,
        int $refundAmount,
        string $reason = 'Customer Request',
        ?string $approvalCode = null
    ): array {
        $tokenResponse = $this->getB2BToken();
        $accessToken = $tokenResponse['accessToken'] ?? $tokenResponse['access_token'] ?? null;

        if (!$accessToken) {
            throw new \RuntimeException('DOKU access token was not returned.');
        }

        $timestamp = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $endpoint = '/snap-adapter/b2b/v1.0/qr/qr-mpm-refund';

        $body = [
            'originalPartnerReferenceNo' => $originalPartnerReferenceNo,
            'originalReferenceNo'        => $originalReferenceNo,
            'partnerRefundNo'            => $refundPartnerReferenceNo,
            'merchantId'                 => config('services.doku.merchant_id'),
            'refundAmount' => [
                'value'    => number_format($refundAmount, 2, '.', ''),
                'currency' => 'IDR',
            ],
            'reason' => $reason,
        ];

        if (!empty($approvalCode)) {
            $body['additionalInfo'] = [
                'approvalCode' => (string) $approvalCode,
            ];
        }

        $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($bodyJson === false) {
            throw new \RuntimeException('Failed to encode DOKU request body.');
        }

        $hashedBody = strtolower(hash('sha256', $bodyJson));
        $stringToSign = "POST:{$endpoint}:{$accessToken}:{$hashedBody}:{$timestamp}";
        $signature = base64_encode(hash_hmac('sha512', $stringToSign, $this->secretKey, true));
        $externalId = (string) ((int) (microtime(true) * 1000));

        try {
            $response = Http::timeout(15)->withHeaders([
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type'   => 'application/json',
                'Accept'         => '*/*',
                'X-PARTNER-ID'   => $this->clientId,
                'X-EXTERNAL-ID'  => $externalId,
                'X-TIMESTAMP'    => $timestamp,
                'X-SIGNATURE'    => $signature,
                'CHANNEL-ID'     => 'H2H',
            ])->withBody($bodyJson, 'application/json')->post($this->baseUrl . $endpoint);

            if ($response->failed()) {
                $payload = $response->json();
                $responseCode = is_array($payload) ? (string) ($payload['responseCode'] ?? '') : '';
                $responseMessage = is_array($payload) ? (string) ($payload['responseMessage'] ?? '') : '';

                if (
                    $response->status() === 405
                    || $responseCode === '4057800'
                    || stripos($responseMessage, 'Not Supported') !== false
                ) {
                    throw new DokuRefundUnsupportedException(
                        $responseMessage ?: 'Requested Function Is Not Supported',
                        $responseCode !== '' ? $responseCode : null,
                        is_array($payload) ? $payload : null,
                    );
                }
            }

            return $this->responseData($response);
        } catch (ConnectionException $e) {
            throw new \RuntimeException('DOKU request failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function responseData(Response $response): array
    {
        if ($response->failed()) {
            throw new \RuntimeException('DOKU request failed: ' . $response->body());
        }

        return $response->json() ?? [];
    }
}