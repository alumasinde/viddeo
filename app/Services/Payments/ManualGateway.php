<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Services\SettingsService;

/** Bank transfer / invoice / cash: the payment stays pending until an administrator confirms it. */
final class ManualGateway implements PaymentGateway
{
    public function __construct(private SettingsService $settings)
    {
    }

    public function slug(): string
    {
        return 'manual';
    }

    public function name(): string
    {
        return 'Bank transfer / invoice';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function needsPhone(): bool
    {
        return false;
    }

    public function start(array $payment, array $context): array
    {
        $ref = 'INV-' . strtoupper(substr(str_replace('-', '', $payment['uuid']), -10));
        $how = (string) $this->settings->get('billing.manual_instructions', 'Contact support to pay by bank transfer.');
        return ['checkout_reference' => $ref, 'message' => "{$how} Use reference {$ref}. Your plan is activated once an administrator confirms the payment."];
    }

    public function parseCallback(array $payload): ?array
    {
        return null;
    }

    public function query(array $payment): ?array
    {
        return null;
    }
}
