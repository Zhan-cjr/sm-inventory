<?php

namespace App\Contracts;

interface PpobInqPayInterface
{
    /**
     * Perform PPOB inquiry (INQ) before payment.
     *
     * @param string $skuCode Provider SKU code
     * @param string $customerNo Target customer number / payment code
     * @param string $refId Unique transaction reference ID (reused for PAY)
     * @param array $additionalInfo Any additional info required by the provider
     * @return array Standardized inquiry response
     */
    public function inquiry(string $skuCode, string $customerNo, string $refId, array $additionalInfo = []);

    /**
     * Perform PPOB payment (PAY) after inquiry using the same refId.
     *
     * @param string $skuCode Provider SKU code
     * @param string $customerNo Target customer number / payment code
     * @param string $refId Same reference ID used in INQ
     * @param array $additionalInfo Any additional info required by the provider
     * @return array Standardized payment response
     */
    public function pay(string $skuCode, string $customerNo, string $refId, array $additionalInfo = []);
}
