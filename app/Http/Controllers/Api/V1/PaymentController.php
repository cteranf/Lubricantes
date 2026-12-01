<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\InventoryException;
use App\Exceptions\PaymentFinancialReviewException;
use App\Exceptions\PaymentLinkEvidenceException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentPreference;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Services\InventoryReservationExpirationService;
use App\Services\InventoryService;
use App\Services\MoneyService;
use App\Services\OrderPaymentService;
use App\Services\OrderStateService;
use App\Services\PaymentGateway\PaymentGatewayFactory;
use App\Services\PaymentPreferenceService;
use App\Services\PaymentProcessingService;
use App\Services\PaymentSettingService;
use App\Services\PaymentWebhookNormalizer;
use App\Services\PaymentWebhookSignatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use MercadoPago\Exceptions\InvalidWebhookSignatureException;

class PaymentController extends Controller
{
    public function __construct(private PaymentSettingService $paymentSettings, private PaymentPreferenceService $preferences, private PaymentProcessingService $processor, private PaymentWebhookSignatureService $signatures, private OrderStateService $states, private InventoryService $inventory, private OrderPaymentService $payments, private InventoryReservationExpirationService $reservationExpiration, private PaymentWebhookNormalizer $normalizer) {}

    public function createPayment(Request $request)
    {
        $data = $request->validate(['order_id' => 'required|exists:orders,id']);
        $order = Order::with('items.product', 'user')->findOrFail($data['order_id']);
        abort_unless((int) $order->user_id === (int) $request->user()->id, 403);
        $physicalReservationExpired = ! $order->isServiceOnly() && $order->reserved_until && $order->reserved_until->isPast();
        if (in_array($order->status, ['canceled', 'rejected'], true) || $physicalReservationExpired) {
            if ($physicalReservationExpired) {
                $this->reservationExpiration->expireOrder($order->id);
            }

            return response()->json(['code' => 'reservation_expired', 'message' => 'El pedido o su reserva no se encuentran vigentes.', 'can_retry' => true], 409);
        }
        $this->assertPayable($order);
        $orderData = $this->gatewayOrderData($order);
        if (! $this->paymentAmountsMatch($orderData)) {
            return response()->json([
                'code' => 'order_total_mismatch',
                'message' => 'No se pudo validar el importe guardado del pedido. Contacta con atención al cliente.',
            ], 409);
        }
        $preference = $this->preferences->createFor($order, $orderData, $this->paymentSettings->getActiveGateway());
        if ($preference->state !== PaymentPreference::ACTIVE) {
            return response()->json(['code' => $preference->state === PaymentPreference::ORPHANED ? 'payment_reconciliation_required' : 'payment_preference_failed', 'message' => 'La preferencia no está disponible todavía; no se creó un segundo intento.'], 409);
        }

        return response()->json(['payment_id' => $preference->provider_preference_id, 'preference_id' => $preference->provider_preference_id, 'checkout_url' => config('payment.mercadopago.sandbox') ? ($preference->sandbox_init_point ?: $preference->init_point) : $preference->init_point]);
    }

    /** Browser returns are display-only: they never call the provider or change inventory. */
    public function handleReturn(Request $request)
    {
        $data = $request->validate(['preference_id' => 'nullable|string|max:255', 'result' => 'nullable|string|max:40']);
        abort_unless(! empty($data['preference_id']), 422, 'No se pudo identificar la preferencia de pago.');
        $order = Order::where('user_id', $request->user()->id)->where(function ($query) use ($data) {
            $query->where('payment_id', $data['preference_id'])->orWhereHas('currentPaymentPreference', fn ($p) => $p->where('provider_preference_id', $data['preference_id']));
        })->firstOrFail();

        return response()->json(['order_id' => $order->id, 'order_status' => $order->status, 'payment_status' => $order->payment_status, 'display_status' => $order->payment_status]);
    }

    public function verifyPayment(Request $request, string $paymentId)
    {
        $data = $request->validate(['order_id' => 'required|integer|exists:orders,id']);
        $order = Order::whereKey($data['order_id'])->where('user_id', $request->user()->id)->firstOrFail();
        $preference = $order->currentPaymentPreference;
        abort_unless($preference && $preference->state === PaymentPreference::ACTIVE, 404);
        abort_unless(PaymentTransaction::where('order_id', $order->id)->where('gateway', $preference->gateway)->where('provider_payment_id', $paymentId)->exists(), 404);
        $updated = $this->processor->process($preference, PaymentGatewayFactory::create($preference->gateway)->verifyPayment($paymentId));

        return response()->json(['order_id' => $updated->id, 'order_status' => $updated->status, 'payment_status' => $updated->payment_status]);
    }

    public function webhook(Request $request)
    {
        // Existing simulator callers are retained only for the automated test environment.
        // Real Mercado Pago traffic always takes the signed path below.
        if ($this->legacyMockWebhookAllowed($request)) {
            return $this->processLegacyMockWebhook($request);
        }
        try {
            $normalized = $this->normalizer->normalize($request);
        } catch (\InvalidArgumentException) {
            return response()->json(['status' => 'invalid'], 422);
        }
        $paymentId = $normalized['payment_id'];
        try {
            $this->signatures->validate($request->header('x-signature'), $request->header('x-request-id'), $paymentId ?: null);
        } catch (InvalidWebhookSignatureException|\InvalidArgumentException) {
            Log::warning('Mercado Pago webhook signature rejected');

            return response()->json(['status' => 'unauthorized'], 401);
        }
        $event = $this->recordEvent($request, $paymentId, $normalized['payload']);
        if ($event->gateway !== 'mercadopago' || $event->provider_payment_id !== $paymentId || $event->event_type !== 'payment') {
            return response()->json(['status' => 'invalid'], 422);
        }
        if ($event->status === PaymentWebhookEvent::PROCESSED) {
            return response()->json(['status' => 'ok']);
        }
        if ($event->status === PaymentWebhookEvent::REVIEW_REQUIRED) {
            // 202 acknowledges durable reconciliation work; it never means the payment was approved.
            $code = match ($event->failure_reason) {
                PaymentWebhookEvent::MANUAL_RECONCILIATION_REQUIRED => PaymentWebhookEvent::MANUAL_RECONCILIATION_REQUIRED,
                PaymentWebhookEvent::UNSUPPORTED_REMOTE_STATUS => PaymentWebhookEvent::UNSUPPORTED_REMOTE_STATUS,
                default => PaymentWebhookEvent::FINANCIAL_REVIEW_REQUIRED,
            };

            return response()->json(['status' => 'review_required', 'code' => $code], 202);
        }
        if ($event->status === PaymentWebhookEvent::IGNORED && $event->failure_reason !== PaymentWebhookEvent::REMOTE_PREFERENCE_UNAVAILABLE) {
            if ($event->failure_reason === null) {
                $event->update(['failure_reason' => PaymentWebhookEvent::LEGACY_IGNORE_REASON_UNKNOWN]);
            }

            return response()->json(['status' => 'ignored']);
        }
        try {
            $payment = PaymentGatewayFactory::create('mercadopago')->verifyPayment($paymentId);
            // These fields only locate a candidate. The processor compares the
            // full evidence and current local link under its financial locks.
            $preference = PaymentPreference::where('provider_preference_id', $payment['preference_id'] ?? null)->first();
            if (! $preference) {
                $preference = PaymentPreference::where('external_reference', $payment['external_reference'] ?? null)->first();
            }
            if (! $preference) {
                $this->finishEvent($event, PaymentWebhookEvent::FAILED, PaymentWebhookEvent::LOCAL_LINK_NOT_FOUND);

                return response()->json(['status' => 'invalid'], 422);
            }
            $this->processor->process($preference, $payment);
            $this->finishEvent($event, PaymentWebhookEvent::PROCESSED);
        } catch (PaymentFinancialReviewException $exception) {
            $this->finishEvent($event, PaymentWebhookEvent::REVIEW_REQUIRED, $exception->category);

            return response()->json(['status' => 'review_required', 'code' => $exception->category], 202);
        } catch (PaymentLinkEvidenceException $exception) {
            $this->finishEvent($event, PaymentWebhookEvent::FAILED, $exception->category);

            return response()->json(['status' => 'invalid'], 422);
        } catch (ValidationException|InventoryException) {
            $this->finishEvent($event, PaymentWebhookEvent::FAILED, 'payment_validation_failed');

            return response()->json(['status' => 'invalid'], 422);
        } catch (\Throwable $exception) {
            $this->finishEvent($event, PaymentWebhookEvent::FAILED, 'provider_or_processing_error');
            Log::error('Mercado Pago webhook processing failed');

            throw $exception;
        }

        return response()->json(['status' => 'ok']);
    }

    private function recordEvent(Request $request, string $paymentId, array $payload): PaymentWebhookEvent
    {
        $canonicalPayload = $this->canonicalize($payload);
        $payloadHash = hash('sha256', json_encode($canonicalPayload, JSON_UNESCAPED_SLASHES));
        $eventId = data_get($payload, 'id');
        // Query-only notifications carry no provider event identity. Separate
        // authenticated requests so a later approval is not hidden by an older
        // pending notification; financial idempotency remains under order locks.
        $key = $eventId ? 'mp:event:'.$eventId : 'mp:notification:'.hash('sha256', implode('|', [$paymentId, data_get($payload, 'type', ''), data_get($payload, 'action', ''), $payloadHash, $this->hash($request->header('x-request-id'))]));

        return DB::transaction(function () use ($request, $paymentId, $payload, $payloadHash, $eventId, $key) {
            $event = PaymentWebhookEvent::firstOrCreate(['idempotency_key' => $key], ['gateway' => 'mercadopago', 'provider_event_id' => $eventId ? (string) $eventId : null, 'provider_payment_id' => $paymentId, 'event_type' => data_get($payload, 'type'), 'action' => data_get($payload, 'action'), 'payload_hash' => $payloadHash, 'request_id_hash' => $this->hash($request->header('x-request-id')), 'status' => PaymentWebhookEvent::RECEIVED, 'received_at' => now()]);

            return PaymentWebhookEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
        }, 3);
    }

    private function finishEvent(PaymentWebhookEvent $event, string $status, ?string $reason = null): void
    {
        $event->update(['status' => $status, 'failure_reason' => $reason, 'processing_started_at' => $event->processing_started_at ?: now(), 'processed_at' => now()]);
    }

    private function processLegacyMockWebhook(Request $request)
    {
        $order = Order::find(data_get($request->all(), 'order_id'));
        if (! $order) {
            return response()->json(['status' => 'ok']);
        }
        $payment = PaymentGatewayFactory::create('mock')->handleWebhook($request->all());
        DB::transaction(function () use ($order, $payment) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $updated = $this->states->applyPaymentStatus($locked, $payment);
            if ($updated->payment_status === 'approved') {
                $this->payments->recordCardAttempt($updated, $payment['id'], PaymentTransaction::APPROVED, $payment);
                if ($updated->reservations()->exists()) {
                    $this->inventory->consumeOrderReservation($updated);
                }
                if (! $updated->paid_at) {
                    $updated->update(['paid_at' => now()]);
                }
            }
        });

        return response()->json(['status' => 'ok']);
    }

    private function legacyMockWebhookAllowed(Request $request): bool
    {
        if (! app()->environment('testing') || ! config('payment.testing_legacy_webhook') || $this->paymentSettings->getActiveGateway() !== 'mock' || $request->header('x-signature')) {
            return false;
        }

        // Legacy simulator contract is deliberately unambiguous: both identifiers
        // must be present and the signed Mercado Pago shape must not be mixed in.
        return filled($request->input('order_id'))
            && filled($request->input('payment_id'))
            && ! $request->has('data');
    }

    private function assertPayable(Order $order): void
    {
        if ($order->payment_method !== 'card' || ! $this->paymentSettings->isMethodAllowed('card', $order->delivery_type)) {
            throw ValidationException::withMessages(['order_id' => ['El pago con tarjeta no está disponible para este pedido.']]);
        }
        if ($order->payment_status === 'approved' || $order->paid_at || in_array($order->status, ['canceled', 'rejected'], true) || (! $order->isServiceOnly() && $order->reserved_until && $order->reserved_until->isPast())) {
            throw ValidationException::withMessages(['order_id' => ['El pedido no está disponible para pago.']]);
        }
    }

    private function gatewayOrderData(Order $order): array
    {
        return [
            'order_id' => $order->id,
            'items' => $order->items->map(fn ($item) => [
                'name' => $item->product_name ?: $item->product?->name ?: 'Producto',
                'quantity' => (int) $item->quantity,
                // The unit amount is the persisted order snapshot; never reprice here.
                'price' => $item->price,
            ])->all(),
            'shipping_amount' => $order->shipping_amount,
            'total' => $order->total,
            'customer' => ['name' => $order->user->name, 'email' => $order->user->email],
        ];
    }

    private function paymentAmountsMatch(array $orderData): bool
    {
        try {
            $money = app(MoneyService::class);
            $itemsMinor = 0;
            foreach ($orderData['items'] as $item) {
                $itemsMinor += $money->toMinor((string) $item['price']) * (int) $item['quantity'];
            }

            return $itemsMinor + $money->toMinor((string) ($orderData['shipping_amount'] ?? '0'))
                === $money->toMinor((string) $orderData['total']);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    private function hash(?string $value): ?string
    {
        return $value ? hash('sha256', $value) : null;
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }
        if (array_is_list($value)) {
            return $value;
        }
        ksort($value, SORT_STRING);

        return $value;
    }
}
