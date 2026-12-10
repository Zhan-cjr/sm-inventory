<?php

namespace App\Services;

use App\Contracts\PpobInqPayInterface;
use App\Contracts\PpobProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AmaService implements PpobProviderInterface, PpobInqPayInterface
{
    protected $userId;
    protected $apiKey; // PIN
    protected $baseUrl;

    public function __construct()
    {
        $this->userId = config('services.ama.user_id') ?? env('AMA_USER_ID', '262711139');
        $this->apiKey = config('services.ama.pin') ?? env('AMA_PIN', '352ee5');
        $this->baseUrl = rtrim(config('services.ama.api_url') ?? env('AMA_API_URL', 'https://202.43.189.122:13008/clientapi/v2/json'), '/');
    }

    private function getHttpClient()
    {
        return Http::withoutVerifying()
            ->withOptions([
                'curl' => [
                    CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=0',
                    CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_0,
                    CURLOPT_FRESH_CONNECT => true,
                    CURLOPT_FORBID_REUSE => true,
                    CURLOPT_TCP_KEEPALIVE => 1,
                    CURLOPT_TCP_KEEPIDLE => 10,
                    CURLOPT_TCP_KEEPINTVL => 5,
                ],
                'connect_timeout' => 10,
                'timeout' => 30,
            ]);
    }

    private function getTransactionUrl(): string
    {
        if (str_ends_with($this->baseUrl, '.json') || str_contains($this->baseUrl, '/clientapi/')) {
            return $this->baseUrl;
        }
        return $this->baseUrl . '/transaction';
    }

    private function generateSign($payloadJson)
    {
        // PIN di encrypt menggunakan HMAC 256. Format: HMAC256(request_json_data,eKEY)
        return hash_hmac('sha256', $payloadJson, $this->apiKey);
    }

    private function buildRequestPayload($method, $skuCode, $customerNo, $refId, $additionalInfo = [])
    {
        $infoStr = '';
        if (!empty($additionalInfo)) {
            // For example: Kode Toko|Nama Kasir
            $infoStr = implode('|', $additionalInfo);
        }

        return [
            'gwRq' => [
                'method' => $method,
                'userid' => $this->userId,
                'trxid' => $refId,
                'id' => $customerNo,
                'productid' => $skuCode,
                'trxdate' => date('YmdHis'),
                'add_info' => $infoStr
            ]
        ];
    }

    public function checkBalance()
    {
        // Note: The provided API doc does not specify a check balance endpoint for AMA.
        return ['data' => ['status' => 'success', 'balance' => 0]];
    }

    public function getPriceList()
    {
        // Based on PDF: <url_endpoint_product>?userid=<userid>
        // with X-API-KEY header: HMAC256(userid, eKEY)
        $sign = hash_hmac('sha256', $this->userId, $this->apiKey);
        $productUrl = str_ends_with($this->baseUrl, '.json')
            ? str_replace('/json', '/product', $this->baseUrl)
            : $this->baseUrl . '/product';

        try {
            $response = $this->getHttpClient()->withHeaders([
                'X-API-KEY' => $sign
            ])->get($productUrl, [
                'userid' => $this->userId
            ]);

            return $response->json();
        } catch (\Exception $e) {
            Log::error('AMA Price List Error: ' . $e->getMessage());
            return null;
        }
    }

    public function topup(string $skuCode, string $customerNo, string $refId, array $additionalInfo = [])
    {
        return $this->sendTransactionRequest('topUpRequest', $skuCode, $customerNo, $refId, $additionalInfo, true);
    }

    public function inquiry(string $skuCode, string $customerNo, string $refId, array $additionalInfo = [])
    {
        $result = $this->sendTransactionRequest('INQ', $skuCode, $customerNo, $refId, $additionalInfo, false);
        $data = $result['data'] ?? [];

        if (($data['status'] ?? '') !== 'Sukses') {
            return $result;
        }

        $parsed = $this->parseInquiryMessage(
            (string) ($data['message'] ?? ''),
            $customerNo,
            (string) ($data['sn'] ?? '')
        );

        if ($parsed === null) {
            return [
                'data' => [
                    'status' => 'Gagal',
                    'rc' => $data['rc'] ?? '99',
                    'sn' => $data['sn'] ?? '',
                    'message' => 'Format respon inquiry AMA tidak valid: ' . ($data['message'] ?? ''),
                    'price' => 0,
                ],
            ];
        }

        return [
            'data' => array_merge($data, [
                'ref_id' => $refId,
                'target_no' => $parsed['no_tlp'],
                'product_name' => $parsed['product_name'],
                'base_price' => $parsed['base_price'],
                'admin_fee' => $parsed['admin_fee'],
                'selling_price' => $parsed['selling_price'],
                'cost_price' => $parsed['cost_price'],
                'store_profit' => $parsed['store_profit'],
                'price' => $parsed['cost_price'],
                'raw_message' => $data['message'] ?? '',
            ]),
        ];
    }

    public function pay(string $skuCode, string $customerNo, string $refId, array $additionalInfo = [])
    {
        return $this->sendTransactionRequest('PAY', $skuCode, $customerNo, $refId, $additionalInfo, true);
    }

    private function sendTransactionRequest(
        string $method,
        string $skuCode,
        string $customerNo,
        string $refId,
        array $additionalInfo = [],
        bool $treatNetworkErrorAsPending = true
    ): array {
        $payload = $this->buildRequestPayload($method, $skuCode, $customerNo, $refId, $additionalInfo);

        $payloadJson = json_encode($payload);
        $sign = $this->generateSign($payloadJson);

        try {
            $response = $this->getHttpClient()->withHeaders([
                'Content-Type' => 'application/json',
                'X-API-KEY' => $sign
            ])->withBody($payloadJson, 'application/json')->post($this->getTransactionUrl());

            $res = $response->json();
            return $this->mapResponseToStandard($res);
        } catch (\Exception $e) {
            $errMsg = $e->getMessage();
            Log::error("AMA {$method} Error for refId {$refId}: " . $errMsg);

            $lowerErr = strtolower($errMsg);
            $isAmbiguousNetworkError = str_contains($lowerErr, 'timed out')
                || str_contains($lowerErr, 'timeout')
                || str_contains($lowerErr, 'curl error 28')
                || str_contains($lowerErr, 'curl error 56')
                || str_contains($lowerErr, 'curl error 52')
                || str_contains($lowerErr, 'recv failure')
                || str_contains($lowerErr, 'connection reset by peer')
                || str_contains($lowerErr, 'empty reply from server');

            if ($treatNetworkErrorAsPending && $isAmbiguousNetworkError) {
                return [
                    'data' => [
                        'status' => 'Pending',
                        'rc' => '68',
                        'sn' => '',
                        'message' => 'Transaksi pending (koneksi provider terputus/timeout saat menunggu balasan), menunggu callback AMA',
                        'price' => 0,
                    ]
                ];
            }
            return ['data' => ['status' => 'Gagal', 'message' => 'Exception: ' . $errMsg]];
        }
    }

    /**
     * Parse AMA inquiry message (5-segment: SN|NoTlp|Product|Harga|AdminFee, or 4-segment fallback).
     */
    private function parseInquiryMessage(string $message, string $fallbackNo, string $sn = ''): ?array
    {
        $parts = array_map('trim', explode('|', $message));
        $count = count($parts);

        if ($count >= 5) {
            $noTlp = $parts[1] !== '' ? $parts[1] : $fallbackNo;
            $productName = $parts[2];
            $basePrice = (float) preg_replace('/[^\d.]/', '', $parts[3]);
            $adminFee = (float) preg_replace('/[^\d.]/', '', $parts[4]);
        } elseif ($count === 4) {
            $noTlp = $parts[0] !== '' ? $parts[0] : $fallbackNo;
            $productName = $parts[1];
            $basePrice = (float) preg_replace('/[^\d.]/', '', $parts[2]);
            $adminFee = (float) preg_replace('/[^\d.]/', '', $parts[3]);
        } else {
            return null;
        }

        if ($basePrice <= 0) {
            return null;
        }

        // Harga jual ke konsumen = base_price + admin_fee (10000 + 2000 = 12000)
        // Modal ke AMA = base_price + 25% admin_fee (10000 + 500 = 10500), 75% admin_fee untuk toko (1500)
        $sellingPrice = $basePrice + $adminFee;
        $amaAdminShare = round($adminFee * 0.25, 2);
        $storeProfit = round($adminFee - $amaAdminShare, 2);
        $costPrice = $basePrice + $amaAdminShare;

        return [
            'sn' => $sn !== '' ? $sn : ($count >= 5 ? $parts[0] : ''),
            'no_tlp' => $noTlp,
            'product_name' => $productName,
            'base_price' => $basePrice,
            'admin_fee' => $adminFee,
            'selling_price' => $sellingPrice,
            'cost_price' => $costPrice,
            'store_profit' => $storeProfit,
        ];
    }

    public function checkStatus(string $skuCode, string $customerNo, string $refId)
    {
        // Berdasarkan dokumentasi H2H AMA (v1.3.3), AMA tidak menyediakan endpoint Pull Check Status untuk produk Topup/Prabayar.
        // Mengirim method 'INQ' pada produk topup akan memicu error '65 PRODUCT CLOSE' dari server AMA.
        // Status transaksi pending akan diperbarui secara otomatis ketika Webhook Callback diterima dari server AMA.
        return [
            'data' => [
                'status' => 'Pending',
                'rc' => '68',
                'sn' => '',
                'message' => 'Transaksi sedang diproses oleh AMA. Menunggu konfirmasi webhook atau cek Web Report AMA.',
                'price' => 0,
            ]
        ];
    }

    private function mapResponseToStandard($res)
    {
        if (!isset($res['gwRs'])) {
            return ['data' => ['status' => 'Pending', 'message' => 'Invalid response format from AMA']];
        }

        $gwRs = $res['gwRs'];
        $status = (string) ($gwRs['status'] ?? '');
        
        $mappedStatus = 'Pending';
        if ($status === '00') {
            $mappedStatus = 'Sukses';
        } elseif (in_array($status, ['03', '04', '05', '06', '63', '65', '67', '99'])) {
            $mappedStatus = 'Gagal';
        } elseif ($status === '68') {
            $mappedStatus = 'Pending';
        }

        return [
            'data' => [
                'status' => $mappedStatus,
                'rc' => $status,
                'sn' => $gwRs['serialnumber'] ?? $gwRs['sn'] ?? '',
                'message' => $gwRs['message'] ?? '',
                'price' => (float) ($gwRs['price'] ?? $gwRs['harga'] ?? 0),
            ]
        ];
    }
}
