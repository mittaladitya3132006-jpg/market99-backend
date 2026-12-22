<?php

namespace App\Services\Edc\Contracts;

interface EdcProviderInterface
{
    /**
     * Payment request bhejta hai EDC machine pe.
     * $data mein aayega: mid, tid, merchantTransactionId, invoiceNo, transactionAmount, paymentMode
     */
    public function requestPayment(array $data): array;

    /**
     * Payment ka current status check karta hai.
     * $data mein aayega: mid, tid, merchantTransactionId
     */
    public function checkStatus(array $data): array;

    /**
     * Pending payment request ko cancel/void karta hai.
     * $data mein aayega: mid, tid, merchantTransactionId
     */
    public function voidTransaction(array $data): array;
}