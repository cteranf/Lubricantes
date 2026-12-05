<?php

namespace App\Services;

use App\Models\BusinessProfile;
use App\Models\CatalogService;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PosAuditEvent;
use App\Models\PosCashMovement;
use App\Models\PosCashSession;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
use App\Models\PosSaleProforma;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Models\WarehouseInventory;
use App\Support\SalesReceiptRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PosSaleService
{
    private const PROFORMA_VALIDITY_MINUTES = 15;

    public function __construct(
        private PosCashSessionService $sessions,
        private InventoryService $inventory,
        private OrderPaymentService $payments,
        private OrderTaxCalculationService $taxes,
        private OrderTaxProfileSnapshotService $taxProfiles,
        private SalesReceiptRules $receiptRules,
        private ProductPricingService $pricing,
        private MoneyService $money,
        private ProductBarcodeService $barcodes,
        private ServiceWorkOrderService $serviceWorkOrders,
    ) {}

    public function products(PosCashSession $candidate, User $cashier, string $search): array
    {
        $candidate->loadMissing('register.warehouse.branch');
        $this->sessions->assertAssignedCashier($candidate->register, $cashier);
        abort_unless($candidate->status === PosCashSession::OPEN && (int) $candidate->cashier_user_id === (int) $cashier->id, 409, 'La sesión POS no está abierta para este cajero.');
        $warehouseId = (int) $candidate->register->warehouse_id;
        $search = trim($search);
        $query = Product::query()->where('is_active', true)->with(['activePromotion', 'productModel:id,name', 'barcodes:id,product_id,code,format,is_primary']);
        if ($search !== '') {
            $resolved = $this->resolveCodeProductId($search);
            $query->where(function ($builder) use ($search, $resolved): void {
                $builder->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', $search)
                    ->orWhereHas('productModel', fn ($model) => $model->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('barcodes', fn ($barcode) => $barcode->where('code', $search));
                if ($resolved !== null) {
                    $builder->orWhereKey($resolved);
                }
            });
        }
        $products = $query->orderBy('name')->limit(20)->get();
        $balances = WarehouseInventory::query()->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $products->modelKeys())->get(['product_id', 'quantity', 'reserved_quantity'])->keyBy('product_id');

        $productRows = $products->map(function (Product $product) use ($balances): array {
            $quote = $this->pricing->quote($product);
            $balance = $balances->get($product->id);

            return [
                'line_type' => 'product',
                'id' => (int) $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'model' => $product->productModel?->name,
                'barcodes' => $product->barcodes->map(fn (ProductBarcode $barcode) => ['code' => $barcode->code, 'format' => $barcode->format])->values(),
                'regular_price' => $this->money->fromMinor($this->money->toMinor((string) $quote['regular_price'])),
                'price' => $this->money->fromMinor($this->money->toMinor((string) $quote['price'])),
                'promotion_id' => $quote['promotion_id'],
                'physical_quantity' => (int) ($balance?->quantity ?? 0),
                'reserved_quantity' => (int) ($balance?->reserved_quantity ?? 0),
                'available_quantity' => $balance ? max(0, (int) $balance->quantity - (int) $balance->reserved_quantity) : 0,
            ];
        });
        $serviceQuery = CatalogService::query()->where('is_active', true);
        if ($search !== '') {
            $serviceQuery->where(fn ($builder) => $builder->where('name', 'like', '%'.$search.'%')->orWhere('code', 'like', '%'.$search.'%'));
        }
        $serviceRows = $serviceQuery->orderBy('name')->limit(20)->get()
            ->map(fn (CatalogService $service): array => [
                'line_type' => 'service',
                'id' => (int) $service->id,
                'name' => $service->name,
                'code' => $service->code,
                'regular_price' => $this->money->fromMinor($this->money->toMinor((string) $service->price)),
                'price' => $this->money->fromMinor($this->money->toMinor((string) $service->price)),
                'tax_affectation' => $service->tax_affectation,
                'available_quantity' => null,
            ]);

        return $productRows->concat($serviceRows)->values()->all();
    }

    public function create(PosCashSession $candidate, User $cashier, array $input): PosSaleDraft
    {
        $items = $this->normalizeItems($input['items']);
        $buyer = $this->normalizeBuyer($input['buyer']);
        $receipt = $this->normalizeReceipt($input['receipt_request'] ?? null);
        $requestHash = $this->fingerprint(['items' => $items, 'buyer' => $buyer, 'receipt_request' => $receipt]);

        try {
            return DB::transaction(function () use ($candidate, $cashier, $input, $items, $buyer, $receipt, $requestHash): PosSaleDraft {
                $session = $this->sessions->lockOpenSessionForSale((int) $candidate->id, $cashier);
                $existing = PosSaleDraft::query()->where('creation_idempotency_key', $input['idempotency_key'])->first();
                if ($existing) {
                    if ((int) $existing->session_id !== (int) $session->id || (int) $existing->cashier_user_id !== (int) $cashier->id
                        || ! hash_equals($existing->creation_request_hash, $requestHash)) {
                        throw new ConflictHttpException('La clave de creación ya se utilizó con otros datos.');
                    }

                    return $existing;
                }
                $quote = $this->quote($items, (int) $session->register->warehouse_id);
                $draft = PosSaleDraft::query()->create([
                    'session_id' => $session->id,
                    'cashier_user_id' => $cashier->id,
                    'version' => 1,
                    'status' => PosSaleDraft::DRAFT,
                    'creation_idempotency_key' => $input['idempotency_key'],
                    'creation_request_hash' => $requestHash,
                    'draft_payload_hash' => $requestHash,
                    'items_snapshot' => $items,
                    'buyer_snapshot' => $buyer,
                    'receipt_request' => $receipt,
                    'quote_snapshot' => $quote['snapshot'],
                    'quote_hash' => $quote['hash'],
                ]);

                return $draft;
            });
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            $existing = PosSaleDraft::query()->where('creation_idempotency_key', $input['idempotency_key'])->first();
            if (! $existing || (int) $existing->session_id !== (int) $candidate->id
                || (int) $existing->cashier_user_id !== (int) $cashier->id
                || ! hash_equals($existing->creation_request_hash, $requestHash)) {
                throw new ConflictHttpException('La clave de creación ya se utilizó con otros datos.');
            }

            return $existing;
        }
    }

    public function update(int $draftId, User $cashier, array $input): PosSaleDraft
    {
        $locator = PosSaleDraft::query()->whereKey($draftId)->where('cashier_user_id', $cashier->id)->firstOrFail();
        $items = $this->normalizeItems($input['items']);
        $buyer = $this->normalizeBuyer($input['buyer']);
        $receipt = $this->normalizeReceipt($input['receipt_request'] ?? null);

        return DB::transaction(function () use ($locator, $cashier, $input, $items, $buyer, $receipt): PosSaleDraft {
            $session = $this->sessions->lockOpenSessionForSale((int) $locator->session_id, $cashier);
            $draft = PosSaleDraft::query()->whereKey($locator->id)->lockForUpdate()->firstOrFail();
            abort_if($draft->status !== PosSaleDraft::DRAFT, 409, 'Solo se pueden editar borradores POS.');
            abort_if((int) $draft->version !== (int) $input['version'], 409, 'El borrador cambió. Carga la versión vigente antes de guardar.');
            $requestHash = $this->fingerprint(['items' => $items, 'buyer' => $buyer, 'receipt_request' => $receipt]);
            if (hash_equals($draft->draft_payload_hash, $requestHash)) {
                return $draft;
            }
            $quote = $this->quote($items, (int) $session->register->warehouse_id);
            $draft->forceFill([
                'items_snapshot' => $items,
                'buyer_snapshot' => $buyer,
                'receipt_request' => $receipt,
                'quote_snapshot' => $quote['snapshot'],
                'quote_hash' => $quote['hash'],
                'draft_payload_hash' => $requestHash,
                'version' => $draft->version + 1,
            ])->save();

            return $draft;
        });
    }

    public function cancel(int $draftId, User $cashier, int $version): PosSaleDraft
    {
        $locator = PosSaleDraft::query()->whereKey($draftId)->where('cashier_user_id', $cashier->id)->firstOrFail();

        return DB::transaction(function () use ($locator, $cashier, $version): PosSaleDraft {
            $this->sessions->lockOpenSessionForSale((int) $locator->session_id, $cashier);
            $draft = PosSaleDraft::query()->whereKey($locator->id)->lockForUpdate()->firstOrFail();
            abort_if($draft->status === PosSaleDraft::CONFIRMED, 409, 'Una venta cobrada no se puede cancelar desde POS.');
            if ($draft->status === PosSaleDraft::CANCELED) {
                return $draft;
            }
            abort_if((int) $draft->version !== $version, 409, 'El borrador cambió. Carga la versión vigente antes de cancelar.');
            $draft->forceFill(['status' => PosSaleDraft::CANCELED, 'canceled_at' => now(), 'version' => $draft->version + 1])->save();

            return $draft;
        });
    }

    public function show(int $draftId, User $cashier): array
    {
        $draft = PosSaleDraft::query()->whereKey($draftId)->where('cashier_user_id', $cashier->id)->with(['session.register.warehouse.branch', 'order.items'])->firstOrFail();
        if ($draft->status === PosSaleDraft::CONFIRMED) {
            return $this->draftData($draft, $draft->quote_snapshot, $draft->quote_hash, false);
        }
        $quote = $this->quote($draft->items_snapshot, (int) $draft->session->register->warehouse_id);

        return $this->draftData($draft, $quote['snapshot'], $quote['hash'], ! hash_equals($draft->quote_hash, $quote['hash']));
    }

    public function createProforma(int $draftId, User $cashier, int $version, string $quoteHash, string $idempotencyKey): PosSaleProforma
    {
        $existing = PosSaleProforma::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            abort_unless((int) $existing->draft_id === $draftId && (int) $existing->cashier_user_id === (int) $cashier->id
                && (int) $existing->draft_version === $version && hash_equals($existing->quote_hash, $quoteHash),
                409, 'La clave de proforma ya fue utilizada con otros datos.');

            return $existing;
        }
        $locator = PosSaleDraft::query()->whereKey($draftId)->where('cashier_user_id', $cashier->id)->firstOrFail();

        try {
            return DB::transaction(function () use ($locator, $cashier, $version, $quoteHash, $idempotencyKey): PosSaleProforma {
                $session = $this->sessions->lockOpenSessionForSale((int) $locator->session_id, $cashier);
                $session->loadMissing('register.warehouse.branch');
                $draft = PosSaleDraft::query()->whereKey($locator->id)->lockForUpdate()->firstOrFail();
                $existing = PosSaleProforma::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    abort_unless((int) $existing->draft_id === (int) $draft->id && (int) $existing->cashier_user_id === (int) $cashier->id
                        && (int) $existing->draft_version === $version && hash_equals($existing->quote_hash, $quoteHash),
                        409, 'La clave de proforma ya fue utilizada con otros datos.');

                    return $existing;
                }
                abort_if($draft->status !== PosSaleDraft::DRAFT, 409, 'Solo se generan proformas desde borradores POS vigentes.');
                abort_if((int) $draft->version !== $version, 409, 'El borrador cambió. Carga la versión vigente antes de generar la proforma.');
                $taxProfileSnapshot = $this->taxProfiles->resolveForOperation(lock: true);
                $quote = $this->quote($draft->items_snapshot, (int) $session->register->warehouse_id, ['tax_profile_snapshot' => $taxProfileSnapshot]);
                abort_if(! hash_equals($quote['hash'], $quoteHash), 409, 'La cotización cambió. Actualiza el borrador y revisa los importes.');

                $issuedAt = now();
                $snapshot = [
                    'reference' => 'PF-'.strtoupper(Str::random(10)),
                    'draft_id' => (int) $draft->id,
                    'draft_version' => (int) $draft->version,
                    'quote_hash' => $quote['hash'],
                    'issued_at' => $issuedAt->toISOString(),
                    'valid_until' => $issuedAt->copy()->addMinutes(self::PROFORMA_VALIDITY_MINUTES)->toISOString(),
                    'cashier_name' => (string) $cashier->name,
                    'branch_name' => $session->register->warehouse->branch?->name,
                    'warehouse_name' => $session->register->warehouse?->name,
                    'register_name' => $session->register?->name,
                    'buyer' => $draft->buyer_snapshot,
                    'quote' => $quote['snapshot'],
                    'tax_profile_snapshot' => $quote['tax_profile_snapshot'],
                    'tax_status' => data_get($quote['snapshot'], 'tax_snapshot.status', 'incomplete'),
                    'notice' => 'Proforma. No acredita pago ni es comprobante de pago tributario',
                    'price_and_stock_notice' => 'La vigencia de esta proforma no garantiza el precio ni reserva existencias.',
                    'tax_notice' => data_get($quote['snapshot'], 'tax_snapshot.status') === 'complete'
                        ? null : 'Desglose tributario no disponible por configuración incompleta; no se inventan importes.',
                    'seller_name' => BusinessProfile::query()->where('singleton_key', BusinessProfile::SINGLETON_KEY)->value('commercial_name'),
                ];

                return PosSaleProforma::query()->create([
                    'draft_id' => $draft->id,
                    'cashier_user_id' => $cashier->id,
                    'reference' => $snapshot['reference'],
                    'idempotency_key' => $idempotencyKey,
                    'draft_version' => $draft->version,
                    'quote_hash' => $quote['hash'],
                    'snapshot' => $snapshot,
                    'issued_at' => $issuedAt,
                    'valid_until' => $issuedAt->copy()->addMinutes(self::PROFORMA_VALIDITY_MINUTES),
                ]);
            });
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            $existing = PosSaleProforma::query()->where('idempotency_key', $idempotencyKey)->first();
            if (! $existing || (int) $existing->draft_id !== $draftId || (int) $existing->cashier_user_id !== (int) $cashier->id
                || (int) $existing->draft_version !== $version || ! hash_equals($existing->quote_hash, $quoteHash)) {
                throw new ConflictHttpException('La clave de proforma ya fue utilizada con otros datos.', $exception);
            }

            return $existing;
        }
    }

    public function proformaForCashier(int $proformaId, User $cashier): PosSaleProforma
    {
        return PosSaleProforma::query()->whereKey($proformaId)->where('cashier_user_id', $cashier->id)
            ->with('draft.session.register.assignments')->firstOrFail();
    }

    public function confirm(int $draftId, User $cashier, array $input): array
    {
        $locator = PosSaleDraft::query()->whereKey($draftId)->where('cashier_user_id', $cashier->id)->firstOrFail();
        $cashReceivedMinor = $this->money->toMinor((string) $input['cash_received']);
        $requestHash = $this->fingerprint([
            'draft_id' => (int) $locator->id,
            'version' => (int) $input['version'],
            'accepted_quote_hash' => (string) $input['accepted_quote_hash'],
            'cash_received_minor' => $cashReceivedMinor,
        ]);

        try {
            return DB::transaction(function () use ($locator, $cashier, $input, $cashReceivedMinor, $requestHash): array {
                // All commands lock register, then session, then draft. A confirmed replay
                // is read after those locks and is allowed even after the drawer closed.
                $registerId = (int) PosCashSession::query()->whereKey($locator->session_id)->value('register_id');
                $register = PosRegister::query()->whereKey($registerId)->lockForUpdate()->firstOrFail();
                $session = PosCashSession::query()->whereKey($locator->session_id)->lockForUpdate()->firstOrFail();
                $draft = PosSaleDraft::query()->whereKey($locator->id)->lockForUpdate()->firstOrFail();
                if ($draft->status === PosSaleDraft::CONFIRMED) {
                    if ($draft->confirmation_idempotency_key === $input['idempotency_key']
                        && $draft->confirmation_request_hash !== null
                        && hash_equals($draft->confirmation_request_hash, $requestHash)) {
                        return $this->confirmedResult($draft, true);
                    }
                    throw new ConflictHttpException('El borrador ya fue cobrado. Recupera la venta con la misma clave de confirmación.');
                }
                $keyOwner = PosSaleDraft::query()->where('confirmation_idempotency_key', $input['idempotency_key'])->where('id', '!=', $draft->id)->exists();
                if ($keyOwner) {
                    throw new ConflictHttpException('La clave de confirmación ya se utilizó para otra venta.');
                }
                abort_if($draft->status !== PosSaleDraft::DRAFT, 409, 'Solo se puede confirmar un borrador POS.');
                abort_if((int) $draft->version !== (int) $input['version'], 409, 'El borrador cambió. Carga la versión vigente antes de cobrar.');
                abort_if($session->status !== PosCashSession::OPEN || (int) $session->cashier_user_id !== (int) $cashier->id
                    || (int) $session->register_id !== (int) $register->id, 409, 'La caja ya está cerrada para esta venta.');
                $this->sessions->assertAssignedCashier($register, $cashier, lock: true);
                abort_unless($register->is_active, 409, 'La caja está inactiva.');

                $warehouseId = (int) $register->warehouse_id;
                $productIds = collect($draft->items_snapshot)->filter(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'product')
                    ->pluck('product_id')->map(fn ($id) => (int) $id)->sort()->values();
                $context = $this->inventory->lockPosSaleInventoryContext($warehouseId, $productIds);
                if ((int) $context['warehouse']->id !== $warehouseId) {
                    throw new ConflictHttpException('El almacén de la caja cambió. Revisa la venta.');
                }
                $services = CatalogService::query()->where('is_active', true)
                    ->whereIn('id', collect($draft->items_snapshot)->filter(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service')->pluck('service_id'))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $quoteContext = $context;
                $quoteContext['services'] = $services;
                $taxProfileSnapshot = $this->taxProfiles->resolveForOperation(lock: true);
                $quoteContext['tax_profile_snapshot'] = $taxProfileSnapshot;
                $quote = $this->quote($draft->items_snapshot, $warehouseId, $quoteContext);
                if (! hash_equals($quote['hash'], (string) $input['accepted_quote_hash'])) {
                    throw new ConflictHttpException('El precio, impuesto o disponibilidad cambió. Revisa la cotización vigente y confirma nuevamente.');
                }
                if ($cashReceivedMinor < (int) $quote['total_minor']) {
                    throw ValidationException::withMessages(['cash_received' => ['El efectivo recibido no cubre el total de la venta.']]);
                }
                $changeMinor = $cashReceivedMinor - (int) $quote['total_minor'];
                $this->assertMoneyStorageBounds($cashReceivedMinor, $changeMinor, (int) $quote['total_minor']);

                $receiptSnapshot = [];
                if ($draft->receipt_request !== null) {
                    $settings = $this->receiptRules->settings(lock: true);
                    if (! hash_equals((string) ($draft->receipt_request['settings_version'] ?? ''), (string) $settings['version'])) {
                        throw new ConflictHttpException('La configuración de comprobantes cambió. Revisa la solicitud antes de cobrar.');
                    }
                    $receiptSnapshot = $this->receiptRules->validateRequest(
                        $draft->receipt_request['data'],
                        (int) $quote['total_minor'],
                        $settings
                    );
                }

                $branch = $context['warehouse']->branch ?? $register->warehouse->branch;
                $now = now();
                $order = Order::query()->create([
                    'user_id' => null,
                    'sales_channel' => 'pos',
                    'pos_sold_by' => $cashier->id,
                    'pos_register_id' => $register->id,
                    'pos_cash_session_id' => $session->id,
                    'pos_buyer_snapshot' => $draft->buyer_snapshot,
                    'status' => 'delivered',
                    'subtotal' => $quote['subtotal'],
                    'discount_total' => '0.00',
                    'shipping_amount' => '0.00',
                    'total' => $quote['total'],
                    'tax_calculation_status' => $quote['tax_snapshot']['status'],
                    'tax_snapshot' => $quote['tax_snapshot'],
                    'tax_calculation_version' => $quote['tax_snapshot']['calculation_version'],
                    'business_tax_profile_version_id' => $taxProfileSnapshot['version_id'],
                    'tax_profile_snapshot' => $taxProfileSnapshot,
                    'tax_profile_resolved_at' => $taxProfileSnapshot['resolved_at'],
                    'checkout_token' => 'pos-sale-draft-'.$draft->id,
                    'shipping_info' => ['pos_sale_draft_id' => (int) $draft->id],
                    'payment_method' => 'cash',
                    'payment_status' => 'pending',
                    'delivery_type' => 'pickup',
                    'pickup_branch_id' => $branch?->id,
                    'pickup_branch_code_snapshot' => $branch?->code,
                    'pickup_branch_name_snapshot' => $branch?->name,
                    'pickup_address_snapshot' => $branch?->address,
                    'tracking_status' => 'picked_up',
                    'fulfillment_status' => 'delivered',
                    'delivered_at' => $now,
                    'picked_up_at' => $now,
                    'delivered_by' => $cashier->id,
                ] + $receiptSnapshot);

                $orderItems = collect($quote['lines'])->map(function (array $line) use ($order, $warehouseId, $cashier): OrderItem {
                    $serviceLine = $line['line_type'] === 'service';
                    $item = OrderItem::query()->create([
                        'order_id' => $order->id,
                        'line_type' => $line['line_type'],
                        'product_id' => $serviceLine ? null : $line['product_id'],
                        'service_id' => $serviceLine ? $line['service_id'] : null,
                        'product_name' => $line['name'],
                        'line_name_snapshot' => $line['name'],
                        'line_code_snapshot' => $line['code'],
                        'service_unit_code_snapshot' => $line['line_type'] === 'service' ? $line['unit_code'] : null,
                        'service_quantity_nature_snapshot' => $line['line_type'] === 'service' ? $line['quantity_nature'] : null,
                        'product_sku_snapshot' => $serviceLine ? null : $line['sku'],
                        'warehouse_id' => $serviceLine ? null : $warehouseId,
                        'quantity' => $line['quantity'],
                        'price' => $line['price'],
                        'regular_price' => $line['regular_price'],
                        'promotion_id' => $line['promotion_id'],
                        'subtotal' => $line['subtotal'],
                        'tax_snapshot' => $line['tax_snapshot'],
                    ]);
                    if ($serviceLine) {
                        OrderServiceExecutionEvent::query()->create([
                            'order_item_id' => $item->id,
                            'from_status' => null,
                            'to_status' => OrderServiceExecutionEvent::NOT_STARTED,
                            'event_type' => 'registered_at_checkout',
                            'actor_id' => $cashier->id,
                            'idempotency_key' => 'service-execution-line-'.$item->id.'-'.OrderServiceExecutionEvent::NOT_STARTED,
                            'created_at' => now(),
                        ]);
                    }

                    return $item;
                });

                $this->serviceWorkOrders->ensureForConfirmedOrder($order, $cashier);

                $productOrderItems = $orderItems->filter(fn (OrderItem $item): bool => $item->isProductLine())->values();
                if ($productOrderItems->isNotEmpty()) {
                    $this->inventory->sellPosItemsWithLockedContext($productOrderItems, $cashier, $context);
                }
                $payment = $this->payments->recordPosCashSale(
                    $order,
                    $cashier,
                    $this->money->fromMinor($cashReceivedMinor),
                    $this->money->fromMinor($changeMinor)
                );
                $this->sessions->recordSaleMovement(
                    $session,
                    $cashier,
                    $order->fresh(),
                    $payment,
                    $this->money->fromMinor($cashReceivedMinor),
                    $this->money->fromMinor($changeMinor)
                );
                PosAuditEvent::query()->create([
                    'register_id' => $register->id,
                    'session_id' => $session->id,
                    'actor_user_id' => $cashier->id,
                    'event' => 'sale_confirmed',
                    'before_values' => ['draft_id' => (int) $draft->id, 'status' => PosSaleDraft::DRAFT],
                    'after_values' => ['draft_id' => (int) $draft->id, 'order_id' => (int) $order->id, 'total' => $quote['total']],
                    'created_at' => $now,
                ]);

                $draft->forceFill([
                    'status' => PosSaleDraft::CONFIRMED,
                    'confirmed_order_id' => $order->id,
                    'confirmation_idempotency_key' => $input['idempotency_key'],
                    'confirmation_request_hash' => $requestHash,
                    'confirmed_at' => $now,
                ])->save();

                return ['order' => $this->orderData($order->fresh(['items'])), 'cash' => [
                    'cash_received' => $this->money->fromMinor($cashReceivedMinor),
                    'change_given' => $this->money->fromMinor($changeMinor),
                    'net_amount' => $quote['total'],
                ], 'recovered' => false];
            }, 3);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }
            $keyOwner = PosSaleDraft::query()->where('confirmation_idempotency_key', $input['idempotency_key'])->first();
            if ($keyOwner && (int) $keyOwner->id !== (int) $locator->id) {
                throw new ConflictHttpException('La clave de confirmación ya se utilizó para otra venta.');
            }
            if ($keyOwner && $keyOwner->status === PosSaleDraft::CONFIRMED
                && $keyOwner->confirmation_request_hash !== null
                && hash_equals($keyOwner->confirmation_request_hash, $requestHash)) {
                return $this->confirmedResult($keyOwner, true);
            }

            throw new ConflictHttpException('La venta no pudo confirmarse por un conflicto de idempotencia.');
        }
    }

    private function quote(array $items, int $warehouseId, ?array $context = null): array
    {
        $productItems = collect($items)->filter(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'product')->values();
        $serviceItems = collect($items)->filter(fn (array $line): bool => ($line['line_type'] ?? 'product') === 'service')->values();
        $ids = $productItems->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $products = $context['products'] ?? Product::query()->whereIn('id', $ids)->where('is_active', true)->with(['activePromotion', 'productModel:id,name'])->get()->keyBy('id');
        if ($products->count() !== $ids->count()) {
            throw ValidationException::withMessages(['items' => ['Uno de los productos ya no está activo o disponible.']]);
        }
        $balances = $context['inventories'] ?? WarehouseInventory::query()->where('warehouse_id', $warehouseId)->whereIn('product_id', $ids)->get()->keyBy(fn (WarehouseInventory $balance) => $balance->warehouse_id.':'.$balance->product_id);
        $serviceIds = $serviceItems->pluck('service_id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $services = $context['services'] ?? CatalogService::query()->whereIn('id', $serviceIds)->where('is_active', true)->get()->keyBy('id');
        if ($services->count() !== $serviceIds->count()) {
            throw ValidationException::withMessages(['items' => ['Uno de los servicios ya no está activo o disponible.']]);
        }
        $lines = [];
        $taxItems = [];
        $subtotalMinor = 0;

        foreach ($items as $input) {
            if (($input['line_type'] ?? 'product') === 'service') {
                $serviceId = (int) $input['service_id'];
                $quantity = (int) $input['quantity'];
                $service = $services->get($serviceId);
                $priceMinor = $service ? $this->money->toMinor((string) $service->price) : 0;
                if (! $service || $quantity < 1 || $priceMinor < 1) {
                    throw ValidationException::withMessages(['items' => ['El servicio no está disponible o su precio no es válido.']]);
                }
                if ($service->quantity_nature === 'non_quantifiable' && $quantity !== 1) {
                    throw ValidationException::withMessages(['items' => ["{$service->name}: el servicio no cuantificable debe tener cantidad 1."]]);
                }
                $price = $this->money->fromMinor($priceMinor);
                $lineSubtotalMinor = $priceMinor * $quantity;
                $subtotalMinor += $lineSubtotalMinor;
                $line = ['line_type' => 'service', 'service_id' => $serviceId, 'name' => (string) $service->name,
                    'code' => (string) $service->code, 'sku' => null, 'quantity' => $quantity,
                    'unit_code' => $service->unit_code, 'quantity_nature' => $service->quantity_nature,
                    'regular_price' => $price, 'price' => $price, 'promotion_id' => null,
                    'subtotal' => $this->money->fromMinor($lineSubtotalMinor), 'available_quantity' => null];
                $taxItems[] = ['line_type' => 'service', 'service' => $service, 'product' => null,
                    'quantity' => $quantity, 'regular_price' => $price, 'price' => $price, 'subtotal' => $line['subtotal']];
                $lines[] = $line;

                continue;
            }
            $productId = (int) $input['product_id'];
            $quantity = (int) $input['quantity'];
            $product = $products->get($productId);
            if (! $product || $quantity < 1) {
                throw ValidationException::withMessages(['items' => ['Las líneas del borrador no son válidas.']]);
            }
            $balance = $balances->get($warehouseId.':'.$productId);
            $available = $balance ? max(0, (int) $balance->quantity - (int) $balance->reserved_quantity) : 0;
            if ($quantity > $available) {
                throw ValidationException::withMessages(['items' => ["{$product->name}: cantidad solicitada {$quantity}, disponible {$available}."]]);
            }
            $price = $this->pricing->quote($product);
            $regularPrice = $this->money->fromMinor($this->money->toMinor((string) $price['regular_price']));
            $appliedPrice = $this->money->fromMinor($this->money->toMinor((string) $price['price']));
            $lineSubtotalMinor = $this->money->toMinor($appliedPrice) * $quantity;
            $subtotalMinor += $lineSubtotalMinor;
            $line = [
                'line_type' => 'product',
                'product_id' => $productId,
                'name' => (string) $product->name,
                'code' => (string) $product->sku,
                'sku' => (string) $product->sku,
                'quantity' => $quantity,
                'regular_price' => $regularPrice,
                'price' => $appliedPrice,
                'promotion_id' => $price['promotion_id'],
                'subtotal' => $this->money->fromMinor($lineSubtotalMinor),
                'available_quantity' => $available,
            ];
            $taxItems[] = ['line_type' => 'product', 'product' => $product, 'service' => null, 'quantity' => $quantity, 'regular_price' => $line['regular_price'], 'price' => $line['price'], 'subtotal' => $line['subtotal']];
            $lines[] = $line;
        }

        $taxSnapshot = $this->taxes->calculate($taxItems, 0, 0, $context !== null);
        $total = $this->money->fromMinor($subtotalMinor);
        if ($this->money->toMinor((string) $taxSnapshot['totals']['gross_minor']) !== $subtotalMinor) {
            throw ValidationException::withMessages(['tax_snapshot' => ['El desglose tributario no coincide con el precio final de la venta.']]);
        }
        foreach ($lines as $index => &$line) {
            $line['tax_snapshot'] = $taxSnapshot['lines'][$index] ?? null;
        }
        unset($line);

        $taxProfileSnapshot = $context['tax_profile_snapshot'] ?? $this->taxProfiles->resolveForOperation();

        $snapshot = [
            'warehouse_id' => $warehouseId,
            'currency' => config('payment.currency', 'PEN'),
            'lines' => $lines,
            'subtotal' => $total,
            'shipping_amount' => '0.00',
            'total' => $total,
            'tax_snapshot' => $taxSnapshot,
            'business_tax_profile' => $this->taxProfiles->identity($taxProfileSnapshot),
        ];

        return ['snapshot' => $snapshot, 'hash' => $this->fingerprint($snapshot), 'lines' => $lines,
            'subtotal' => $total, 'total' => $total, 'total_minor' => $subtotalMinor, 'tax_snapshot' => $taxSnapshot,
            'tax_profile_snapshot' => $taxProfileSnapshot];
    }

    private function normalizeItems(array $items): array
    {
        $normalized = collect($items)->map(function (array $item): array {
            $type = $item['line_type'] ?? 'product';
            if (! in_array($type, ['product', 'service'], true) || (int) ($item['quantity'] ?? 0) < 1
                || ($type === 'product' && (! isset($item['product_id']) || isset($item['service_id'])))
                || ($type === 'service' && (! isset($item['service_id']) || isset($item['product_id'])))) {
                throw ValidationException::withMessages(['items' => ['Cada línea debe identificar un producto o servicio válido y una cantidad positiva.']]);
            }

            return $type === 'service'
                ? ['line_type' => 'service', 'service_id' => (int) $item['service_id'], 'quantity' => (int) $item['quantity']]
                : ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity']];
        })->sortBy(fn (array $item): string => ($item['line_type'] ?? 'product').':'.str_pad((string) ($item['product_id'] ?? $item['service_id']), 12, '0', STR_PAD_LEFT))->values()->all();
        $keys = array_map(fn (array $item): string => ($item['line_type'] ?? 'product').':'.($item['product_id'] ?? $item['service_id']), $normalized);
        if ($normalized === [] || count($normalized) > 100 || count(array_unique($keys)) !== count($keys)) {
            throw ValidationException::withMessages(['items' => ['La venta requiere entre 1 y 100 líneas únicas.']]);
        }

        return $normalized;
    }

    private function normalizeBuyer(array $buyer): array
    {
        $type = $buyer['type'] ?? 'occasional';
        $name = trim((string) ($buyer['name'] ?? ''));
        if ($type === 'identified' && $name === '') {
            throw ValidationException::withMessages(['buyer.name' => ['Ingresa el nombre del cliente identificado.']]);
        }

        return array_filter([
            'type' => $type,
            'name' => $name !== '' ? $name : 'Cliente ocasional',
            'document_type' => isset($buyer['document_type']) && $buyer['document_type'] !== '' ? strtoupper(trim((string) $buyer['document_type'])) : null,
            'document_number' => isset($buyer['document_number']) && $buyer['document_number'] !== '' ? trim((string) $buyer['document_number']) : null,
            'phone' => isset($buyer['phone']) && $buyer['phone'] !== '' ? trim((string) $buyer['phone']) : null,
            'email' => isset($buyer['email']) && $buyer['email'] !== '' ? strtolower(trim((string) $buyer['email'])) : null,
            'source' => 'pos_operator_entry',
        ], fn ($value) => $value !== null);
    }

    private function normalizeReceipt(?array $receipt): ?array
    {
        if ($receipt === null || ! ($receipt['requested'] ?? false)) {
            return null;
        }
        $data = $receipt['data'] ?? [];
        if (! is_array($data)) {
            throw ValidationException::withMessages(['receipt_request' => ['La solicitud de comprobante no es válida.']]);
        }

        return ['settings_version' => (string) ($receipt['settings_version'] ?? ''), 'data' => $data];
    }

    private function draftData(PosSaleDraft $draft, array $quote, string $quoteHash, bool $quoteChanged): array
    {
        return [
            'id' => (int) $draft->id,
            'session_id' => (int) $draft->session_id,
            'version' => (int) $draft->version,
            'status' => $draft->status,
            'items' => $draft->items_snapshot,
            'buyer' => $draft->buyer_snapshot,
            'receipt_request' => $draft->receipt_request,
            'quote' => $quote,
            'quote_hash' => $quoteHash,
            'quote_changed' => $quoteChanged,
            'confirmed_order' => $draft->order ? $this->orderData($draft->order) : null,
            'confirmed_at' => $draft->confirmed_at?->toISOString(),
        ];
    }

    private function confirmedResult(PosSaleDraft $draft, bool $recovered): array
    {
        // Under InnoDB REPEATABLE READ, a non-locking relation read can reuse
        // the snapshot created before another request committed the sale.
        // This method is reached only while the register/session/draft locks
        // are held, so fetch the confirmed order as a current locking read.
        $order = $draft->confirmed_order_id
            ? Order::query()->whereKey($draft->confirmed_order_id)->with('items')->lockForUpdate()->first()
            : null;

        if (! $order) {
            throw new ConflictHttpException('La venta está marcada como confirmada, pero el pedido no puede recuperarse.');
        }

        return ['order' => $this->orderData($order), 'recovered' => $recovered];
    }

    private function orderData(Order $order): array
    {
        $order->loadMissing(['posSeller:id,name', 'posRegister.warehouse.branch', 'posCashSession:id,register_id,cashier_user_id,opened_at,status', 'items.serviceExecutionEvents']);
        $cash = PosCashMovement::query()->where('order_id', $order->id)->first(['cash_received', 'change_given', 'net_amount']);

        return [
            'id' => (int) $order->id, 'status' => $order->status, 'payment_status' => $order->payment_status,
            'total' => (string) $order->total, 'sales_channel' => $order->sales_channel,
            'tax_profile_snapshot' => $order->tax_profile_snapshot,
            'buyer' => $order->pos_buyer_snapshot,
            'pos_context' => [
                'cashier_name' => $order->posSeller?->name,
                'register' => $order->posRegister ? ['id' => (int) $order->posRegister->id, 'code' => $order->posRegister->code, 'name' => $order->posRegister->name] : null,
                'session_id' => $order->pos_cash_session_id ? (int) $order->pos_cash_session_id : null,
                'branch' => $order->posRegister?->warehouse?->branch?->only(['id', 'code', 'name']),
                'warehouse' => $order->posRegister?->warehouse?->only(['id', 'code', 'name']),
            ],
            'cash' => $cash ? ['cash_received' => (string) $cash->cash_received, 'change_given' => (string) $cash->change_given, 'net_amount' => (string) $cash->net_amount] : null,
            'items' => $order->items->map(fn (OrderItem $item) => [
                'id' => (int) $item->id, 'line_type' => $item->line_type ?: 'product', 'product_name' => $item->line_name, 'sku' => $item->line_code,
                'quantity' => (int) $item->quantity, 'price' => (string) $item->price,
                'regular_price' => (string) $item->regular_price, 'subtotal' => (string) $item->subtotal,
                'execution_status' => $item->isServiceLine() ? $item->serviceExecutionStatus() : null,
            ])->values(),
        ];
    }

    private function resolveCodeProductId(string $code): ?int
    {
        if (preg_match('/\ALS1:PRODUCT:([1-9][0-9]{0,9})\z/D', $code, $matches) === 1) {
            return (int) $matches[1];
        }
        $keys = $this->barcodes->inferredKeys($code);
        $ids = $keys === [] ? collect() : ProductBarcode::query()->whereIn('normalized_code', $keys)->pluck('product_id')->unique();
        $sku = Product::normalizeSku($code);
        if ($sku !== null && hash_equals($sku, strtoupper($code))) {
            $id = Product::query()->where('sku', $sku)->value('id');
            if ($id) {
                $ids->push((int) $id);
            }
        }
        $ids = $ids->unique();
        if ($ids->count() > 1) {
            throw new ConflictHttpException('El código coincide con más de un producto.');
        }

        return $ids->first() ? (int) $ids->first() : null;
    }

    private function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($this->sortRecursively($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function sortRecursively(array $data): array
    {
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = $this->sortRecursively($value);
            }
        }
        unset($value);
        if (! array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }

    private function assertMoneyStorageBounds(int ...$minor): void
    {
        foreach ($minor as $value) {
            if ($value < 0 || $value > 9_999_999_999) {
                throw ValidationException::withMessages(['cash_received' => ['El importe supera el límite de almacenamiento monetario.']]);
            }
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[1] ?? ''), ['19', '1062'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique constraint');
    }
}
