<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Core\Queue\Queue;
use App\Services\SettingsService;

/** Enabled payment providers come from the `billing.providers` setting; add new gateways in make(). */
final class GatewayRegistry
{
    public function __construct(private SettingsService $settings)
    {
    }

    public function make(string $slug): ?PaymentGateway
    {
        return match ($slug) {
            'mpesa' => new MpesaGateway((array) config('services.mpesa', []), app(Queue::class)),
            'manual' => new ManualGateway($this->settings),
            default => null,
        };
    }

    /** @return array<string, PaymentGateway> enabled and configured gateways */
    public function available(): array
    {
        $out = [];
        foreach ((array) $this->settings->get('billing.providers', ['mpesa', 'manual']) as $slug) {
            $g = $this->make((string) $slug);
            if ($g !== null && $g->isConfigured()) {
                $out[$g->slug()] = $g;
            }
        }
        return $out;
    }

    public function get(string $slug): PaymentGateway
    {
        $g = $this->available()[$slug] ?? null;
        if ($g === null) {
            throw new PaymentException('That payment method is not available.');
        }
        return $g;
    }
}
