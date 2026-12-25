<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Queue\Job;
use App\Core\Queue\JobContext;
use App\Services\Payments\BillingService;

/** Development only (MPESA_SIMULATE=true): delivers a Daraja-shaped STK callback. Numbers ending 0000 decline. */
final class SimulatedMpesaCallbackJob implements Job
{
    public function __construct(private BillingService $billing)
    {
    }

    public function handle(array $payload, JobContext $context): void
    {
        $declined = str_ends_with((string) $payload['phone'], '0000');
        $cb = ['MerchantRequestID' => 'SIM-' . bin2hex(random_bytes(4)), 'CheckoutRequestID' => $payload['checkout'],
            'ResultCode' => $declined ? 1032 : 0, 'ResultDesc' => $declined ? 'Request cancelled by user' : 'The service request is processed successfully.'];
        if (!$declined) {
            $cb['CallbackMetadata'] = ['Item' => [
                ['Name' => 'Amount', 'Value' => $payload['amount']],
                ['Name' => 'MpesaReceiptNumber', 'Value' => 'SIM' . strtoupper(bin2hex(random_bytes(4)))],
                ['Name' => 'TransactionDate', 'Value' => (int) gmdate('YmdHis')],
                ['Name' => 'PhoneNumber', 'Value' => (int) $payload['phone']],
            ]];
        }
        $this->billing->handleCallback('mpesa', ['Body' => ['stkCallback' => $cb]], '127.0.0.1');
    }
}
