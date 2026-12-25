<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\NotFoundException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\AuthorizationService;
use App\Services\Payments\BillingService;
use App\Services\Payments\GatewayRegistry;
use App\Services\Payments\MpesaGateway;

final class BillingController extends Controller
{
    public function __construct(private BillingService $billing, private GatewayRegistry $gateways, private AuthorizationService $authz)
    {
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $ws = (int) $this->workspace($request)['id'];
        return $this->view($request, 'billing.index', [
            'plans' => $this->billing->plans(),
            'catalog' => $this->billing->featureCatalog(),
            'subscription' => $this->billing->currentSubscription($ws),
            'usage' => $this->billing->usage($ws),
            'payments' => $this->billing->payments($ws, 20),
            'gateways' => array_map(fn ($g) => ['slug' => $g->slug(), 'name' => $g->name(), 'needs_phone' => $g->needsPhone()], array_values($this->gateways->available())),
            'canManage' => in_array($this->authz->workspaceRole((int) $user['id'], $ws), ['owner', 'admin'], true),
        ]);
    }

    public function plans(Request $request): Response
    {
        return $this->json(['data' => $this->billing->plans()]);
    }

    public function checkout(Request $request): Response
    {
        $data = $this->validate($request, [
            'plan' => 'required|slug|max:50', 'billing_cycle' => 'required|in:monthly,yearly',
            'provider' => 'required|slug|max:30', 'phone' => 'nullable|string|max:20',
        ]);
        $result = $this->billing->checkout($this->user($request), (int) $this->workspace($request)['id'], $data['plan'], $data['billing_cycle'], $data['provider'], $data['phone'] ?? null);
        return $this->json(['data' => $result['payment'], 'message' => $result['message']], 201);
    }

    public function payments(Request $request): Response
    {
        return $this->json(['data' => $this->billing->payments((int) $this->workspace($request)['id'])]);
    }

    public function payment(Request $request): Response
    {
        return $this->json(['data' => $this->billing->paymentStatus((int) $this->workspace($request)['id'], (string) $request->route('uuid'))]);
    }

    public function cancel(Request $request): Response
    {
        return $this->json(['data' => $this->billing->cancel($this->user($request), (int) $this->workspace($request)['id'])]);
    }

    public function resume(Request $request): Response
    {
        return $this->json(['data' => $this->billing->cancel($this->user($request), (int) $this->workspace($request)['id'], true)]);
    }

    /** Safaricom STK callback. The URL carries a secret token because Daraja callbacks are unsigned. */
    public function mpesaCallback(Request $request): Response
    {
        if (!hash_equals(MpesaGateway::callbackToken(), (string) $request->route('token'))) {
            throw new NotFoundException();
        }
        $this->billing->handleCallback('mpesa', $request->json(), $request->ip());
        return Response::json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
