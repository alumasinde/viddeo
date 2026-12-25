<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Core\Queue\Queue;
use App\Jobs\SimulatedMpesaCallbackJob;
use Throwable;

/**
 * Safaricom Daraja M-Pesa Express (STK push). The customer approves the charge on their phone and
 * Safaricom calls back to /webhooks/mpesa/{token}. With MPESA_SIMULATE=true no request leaves the
 * server: a queued job delivers a realistic callback a few seconds later (local development only).
 */
final class MpesaGateway implements PaymentGateway
{
    private ?string $token = null;

    public function __construct(private array $config, private Queue $queue)
    {
    }

    public function slug(): string
    {
        return 'mpesa';
    }

    public function name(): string
    {
        return 'M-Pesa';
    }

    public function needsPhone(): bool
    {
        return true;
    }

    public function simulated(): bool
    {
        return (bool) ($this->config['simulate'] ?? false);
    }

    public function isConfigured(): bool
    {
        if ($this->simulated()) {
            return true;
        }
        foreach (['consumer_key', 'consumer_secret', 'shortcode', 'passkey', 'callback_url'] as $k) {
            if (trim((string) ($this->config[$k] ?? '')) === '') {
                return false;
            }
        }
        return true;
    }

    /** Normalises Kenyan numbers (07.., 01.., +254.., 254..) to 2547XXXXXXXX / 2541XXXXXXXX. */
    public static function normalizePhone(string $phone): ?string
    {
        $p = preg_replace('/\D+/', '', $phone) ?? '';
        if (preg_match('/^0([17]\d{8})$/', $p, $m)) {
            $p = '254' . $m[1];
        } elseif (preg_match('/^([17]\d{8})$/', $p, $m)) {
            $p = '254' . $m[1];
        }
        return preg_match('/^254[17]\d{8}$/', $p) ? $p : null;
    }

    public static function callbackToken(): string
    {
        return substr(hash_hmac('sha256', 'mpesa-callback', (string) config('app.key')), 0, 40);
    }

    public function start(array $payment, array $context): array
    {
        $phone = self::normalizePhone((string) ($context['phone'] ?? ''));
        if ($phone === null) {
            throw new PaymentException('Enter a valid Safaricom number, for example 0712 345 678.');
        }
        $amount = (int) ceil((float) $payment['amount']);
        if ($this->simulated()) {
            $ref = 'ws_CO_SIM_' . bin2hex(random_bytes(8));
            $this->queue->push(SimulatedMpesaCallbackJob::class, ['checkout' => $ref, 'amount' => $amount, 'phone' => $phone], 'default', 4);
            return ['checkout_reference' => $ref, 'message' => 'Simulated M-Pesa prompt sent. It confirms automatically in a few seconds.'];
        }
        [$timestamp, $password] = $this->password();
        $res = $this->call('/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $this->config['shortcode'],
            'Password' => $password,
            'Timestamp' => $timestamp,
            'TransactionType' => ($this->config['transaction_type'] ?? '') ?: 'CustomerPayBillOnline',
            'Amount' => $amount,
            'PartyA' => $phone,
            'PartyB' => ($this->config['till'] ?? '') ?: $this->config['shortcode'],
            'PhoneNumber' => $phone,
            'CallBackURL' => rtrim((string) $this->config['callback_url'], '/') . '/webhooks/mpesa/' . self::callbackToken(),
            'AccountReference' => substr((string) ($context['account_reference'] ?? 'Viddeo'), 0, 12),
            'TransactionDesc' => substr((string) ($context['description'] ?? 'Subscription'), 0, 13),
        ]);
        if ((string) ($res['ResponseCode'] ?? '') !== '0' || empty($res['CheckoutRequestID'])) {
            throw new PaymentException((string) ($res['errorMessage'] ?? $res['ResponseDescription'] ?? 'M-Pesa could not start the payment.'));
        }
        return ['checkout_reference' => (string) $res['CheckoutRequestID'], 'message' => 'Check your phone and enter your M-Pesa PIN to pay.'];
    }

    public function parseCallback(array $payload): ?array
    {
        $cb = $payload['Body']['stkCallback'] ?? null;
        if (!is_array($cb) || empty($cb['CheckoutRequestID'])) {
            return null;
        }
        $code = (int) ($cb['ResultCode'] ?? -1);
        $meta = [];
        foreach ($cb['CallbackMetadata']['Item'] ?? [] as $item) {
            if (isset($item['Name'])) {
                $meta[$item['Name']] = $item['Value'] ?? null;
            }
        }
        return [
            'checkout_reference' => (string) $cb['CheckoutRequestID'],
            'status' => $code === 0 ? 'completed' : ($code === 1032 ? 'cancelled' : 'failed'),
            'provider_reference' => isset($meta['MpesaReceiptNumber']) ? (string) $meta['MpesaReceiptNumber'] : null,
            'amount' => isset($meta['Amount']) ? (float) $meta['Amount'] : null,
            'reason' => $code === 0 ? null : (string) ($cb['ResultDesc'] ?? 'Payment was not completed.'),
        ];
    }

    public function query(array $payment): ?array
    {
        if ($this->simulated() || empty($payment['checkout_reference'])) {
            return null;
        }
        try {
            [$timestamp, $password] = $this->password();
            $res = $this->call('/mpesa/stkpushquery/v1/query', [
                'BusinessShortCode' => $this->config['shortcode'], 'Password' => $password,
                'Timestamp' => $timestamp, 'CheckoutRequestID' => $payment['checkout_reference'],
            ]);
        } catch (Throwable) {
            return null;
        }
        if (!isset($res['ResultCode'])) {
            return null;
        }
        $code = (int) $res['ResultCode'];
        // The query API has no receipt number; the callback (if it arrives) fills it in.
        return [
            'checkout_reference' => (string) $payment['checkout_reference'],
            'status' => $code === 0 ? 'completed' : ($code === 1032 ? 'cancelled' : 'failed'),
            'provider_reference' => null, 'amount' => null,
            'reason' => $code === 0 ? null : (string) ($res['ResultDesc'] ?? 'Payment was not completed.'),
        ];
    }

    private function base(): string
    {
        return ($this->config['env'] ?? 'sandbox') === 'production' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
    }

    /** @return array{0: string, 1: string} */
    private function password(): array
    {
        $ts = (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Nairobi')))->format('YmdHis');
        return [$ts, base64_encode($this->config['shortcode'] . $this->config['passkey'] . $ts)];
    }

    private function call(string $path, array $body): array
    {
        if ($this->token === null) {
            [, $res] = $this->request('GET', '/oauth/v1/generate?grant_type=client_credentials', ['Authorization: Basic ' . base64_encode($this->config['consumer_key'] . ':' . $this->config['consumer_secret'])]);
            $this->token = (string) ($res['access_token'] ?? '');
            if ($this->token === '') {
                throw new PaymentException('Could not authenticate with M-Pesa.');
            }
        }
        [$status, $res] = $this->request('POST', $path, ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json'], (string) json_encode($body));
        if ($status >= 400 && !isset($res['ResultCode'])) {
            throw new PaymentException((string) ($res['errorMessage'] ?? 'M-Pesa returned HTTP ' . $status . '.'));
        }
        return $res;
    }

    /** @return array{0: int, 1: array} */
    private function request(string $method, string $path, array $headers, ?string $body = null): array
    {
        $ch = curl_init($this->base() . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false) {
            throw new PaymentException('Could not reach M-Pesa. Please try again.');
        }
        return [$status, (array) json_decode((string) $raw, true)];
    }
}
