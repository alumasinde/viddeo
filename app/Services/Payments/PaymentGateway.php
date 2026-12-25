<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * A payment provider. Gateways only talk to the provider; BillingService owns
 * payments, subscriptions and entitlements, so adding a provider never touches billing rules.
 */
interface PaymentGateway
{
    public function slug(): string;

    public function name(): string;

    public function isConfigured(): bool;

    /** Whether the gateway needs the payer's phone number (mobile money). */
    public function needsPhone(): bool;

    /**
     * Starts a checkout for a pending payment row.
     *
     * @return array{checkout_reference: ?string, message: string, redirect_url?: ?string}
     */
    public function start(array $payment, array $context): array;

    /**
     * Parses a provider callback into a normalized result, or null when the payload is not recognised.
     *
     * @return null|array{checkout_reference: string, status: 'completed'|'failed'|'cancelled', provider_reference: ?string, amount: ?float, reason: ?string}
     */
    public function parseCallback(array $payload): ?array;

    /** Asks the provider for the status of a pending checkout (same shape as parseCallback), or null if still pending/unknown. */
    public function query(array $payment): ?array;
}
