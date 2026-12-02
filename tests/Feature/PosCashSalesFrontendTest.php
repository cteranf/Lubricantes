<?php

namespace Tests\Feature;

use Tests\TestCase;

class PosCashSalesFrontendTest extends TestCase
{
    public function test_pos_routes_require_explicit_assignment_and_admin_route_requires_admin(): void
    {
        $router = file_get_contents(resource_path('js/router.js'));
        $navbar = file_get_contents(resource_path('js/components/Navbar.vue'));
        $layout = file_get_contents(resource_path('js/layouts/AdminLayout.vue'));

        $this->assertStringContainsString("path: '/pos'", $router);
        $this->assertStringContainsString('requiresPos: true', $router);
        $this->assertStringContainsString('can_access_pos', $router);
        $this->assertStringContainsString("path: '/admin/pos/registers'", $router);
        $this->assertStringContainsString('requiresAdmin: true', $router);
        $this->assertStringContainsString('can_access_pos', $navbar);
        $this->assertStringContainsString('/admin/pos/registers', $layout);
        $this->assertStringContainsString("label: 'Vender', to: '/pos'", $layout);
        $this->assertStringContainsString("label: 'Cajas y cajeros', to: '/admin/pos/registers'", $layout);
        $this->assertStringContainsString('...(canAccessPos.value ?', $layout);
        $this->assertStringContainsString('...(isAdmin.value ?', $layout);
        $this->assertStringNotContainsString('canAccessPos.value || isAdmin.value', $layout);
    }

    public function test_cashier_screen_uses_server_quotes_cash_only_and_recovery_keys(): void
    {
        $sales = file_get_contents(resource_path('js/views/PosSales.vue'));
        $this->assertStringContainsString("'/pos/registers'", $sales);
        $this->assertStringContainsString("'/pos/receipt-options'", $sales);
        $this->assertStringContainsString('/products`, { params: { search: search.value }', $sales);
        $this->assertStringContainsString('@zxing/browser', $sales);
        $this->assertStringContainsString('accepted_quote_hash', $sales);
        $this->assertStringContainsString('cash_received', $sales);
        $this->assertStringContainsString('pos-create-retry', $sales);
        $this->assertStringContainsString('pos-sale-confirm:', $sales);
        $this->assertStringContainsString('/commercial-documents/${kind}', $sales);
        $this->assertStringContainsString('session.value = null; closeDialog.value = false;', $sales);
        $this->assertStringContainsString('await loadRegisters(); }); }', $sales);
        $this->assertStringNotContainsString('discount', strtolower($sales));
        $this->assertStringNotContainsString('payment_method: ', $sales);
        $this->assertStringContainsString('closing_reason', $sales);
    }

    public function test_confirmed_sale_refreshes_its_state_without_nesting_the_busy_action(): void
    {
        $sales = file_get_contents(resource_path('js/views/PosSales.vue'));

        $this->assertStringContainsString('async function loadDraft(id)', $sales);
        $this->assertStringContainsString('async function openDraft(id) { await action(() => loadDraft(id)); }', $sales);
        $this->assertStringContainsString('await loadDraft(id); await loadDrafts(); await loadRegisters();', $sales);
        $this->assertStringContainsString("v-if=\"activeDraft.status === 'confirmed'\"", $sales);
        $this->assertStringContainsString('@click="newSale">Iniciar nueva venta', $sales);
    }

    public function test_pos_draft_requests_use_the_canonical_buyer_object_payload(): void
    {
        $sales = file_get_contents(resource_path('js/views/PosSales.vue'));
        $payload = file_get_contents(resource_path('js/utils/posSalePayload.mjs'));

        $this->assertStringContainsString("import { buildPosSaleDraftPayload } from '@/utils/posSalePayload.mjs'", $sales);
        $this->assertStringContainsString('return buildPosSaleDraftPayload({ items: cart.value, buyer, receipt })', $sales);
        $this->assertStringContainsString('api.put(`/pos/sales/${activeDraft.value.id}`, { ...body, version:', $sales);
        $this->assertStringContainsString('api.post(`/pos/sessions/${session.value.id}/sales`, { ...body, idempotency_key:', $sales);
        $this->assertStringContainsString("type: buyer?.type === 'identified' ? 'identified' : 'occasional'", $payload);
        $this->assertStringContainsString('buyer: normalizePosBuyer(buyer)', $payload);
        $this->assertStringContainsString('`/pos/sales/${activeDraft.value.id}/proformas`', $sales);
    }

    public function test_register_admin_screen_uses_only_register_and_assignment_apis(): void
    {
        $registers = file_get_contents(resource_path('js/views/admin/PosRegisters.vue'));
        $this->assertStringContainsString("'/admin/pos/registers'", $registers);
        $this->assertStringContainsString('/cashiers/${userId}', $registers);
        $this->assertStringContainsString('/cashiers/${cashier.id}', $registers);
        $this->assertStringContainsString('is_active', $registers);
    }

    public function test_register_admin_trusts_the_active_warehouse_options_contract(): void
    {
        $registers = file_get_contents(resource_path('js/views/admin/PosRegisters.vue'));

        $this->assertStringContainsString('warehouses.value = rows(warehouseResponse)', $registers);
        $this->assertStringNotContainsString('warehouses.value = rows(warehouseResponse).filter', $registers);
    }

    public function test_pos_screens_share_persistent_navigation_and_protect_unsaved_work(): void
    {
        $sales = file_get_contents(resource_path('js/views/PosSales.vue'));
        $registers = file_get_contents(resource_path('js/views/admin/PosRegisters.vue'));

        $this->assertStringContainsString("import AdminLayout from '@/layouts/AdminLayout.vue'", $sales);
        $this->assertStringContainsString('<AdminLayout>', $sales);
        $this->assertStringContainsString('onBeforeRouteLeave', $sales);
        $this->assertStringContainsString('hasUnsavedDraftChanges', $sales);
        $this->assertStringContainsString('Sesión activa', $sales);
        $this->assertStringContainsString('session.register?.branch?.name', $sales);
        $this->assertStringContainsString("import AdminLayout from '@/layouts/AdminLayout.vue'", $registers);
        $this->assertStringContainsString('<AdminLayout>', $registers);
    }

    public function test_register_creation_uses_a_resetting_modal_and_destructive_actions_are_confirmed(): void
    {
        $registers = file_get_contents(resource_path('js/views/admin/PosRegisters.vue'));

        $this->assertStringContainsString('Nueva caja', $registers);
        $this->assertStringContainsString('role="dialog"', $registers);
        $this->assertStringContainsString('errors.value = e.response.data?.errors || {}', $registers);
        $this->assertStringContainsString('function resetForm()', $registers);
        $this->assertStringContainsString('modal.value = false; resetForm(); message.value =', $registers);
        $this->assertStringContainsString("confirm.require({ header: 'Desactivar caja'", $registers);
        $this->assertStringContainsString("confirm.require({ header: 'Revocar asignación'", $registers);
        $this->assertStringContainsString('v-if="canAccessPos" to="/pos"', $registers);
    }

    public function test_pos_proforma_actions_use_saved_versioned_quotes_and_keep_print_separate_from_payment(): void
    {
        $sales = file_get_contents(resource_path('js/views/PosSales.vue'));
        $routes = file_get_contents(base_path('routes/api.php'));
        $this->assertStringContainsString('Previsualizar proforma', $sales);
        $this->assertStringContainsString('const saved = await saveDraft()', $sales);
        $this->assertStringContainsString('if (!saved || !activeDraft.value', $sales);
        $this->assertStringContainsString('Recuperar proforma', $sales);
        $this->assertStringContainsString('/pos/sales/${activeDraft.value.id}/proformas', $sales);
        $this->assertStringContainsString('quote_hash: activeDraft.value.quote_hash', $sales);
        $this->assertStringContainsString('version: activeDraft.value.version', $sales);
        $this->assertStringContainsString('sessionStorage', $sales);
        $this->assertStringContainsString('Descargar PDF', $sales);
        $this->assertStringContainsString('printProforma', $sales);
        $this->assertStringContainsString('Confirmar cobro en efectivo', $sales);
        $this->assertStringContainsString('/sales/{draft}/proformas', $routes);
        $this->assertStringContainsString('/proformas/{proforma}/pdf', $routes);
        $this->assertStringContainsString("Route::middleware('pos_cashier')->prefix('pos')", $routes);
    }

    public function test_pos_sale_screen_distinguishes_service_lines_and_never_labels_payment_as_execution(): void
    {
        $sales = file_get_contents(resource_path('js/views/PosSales.vue'));
        $payload = file_get_contents(resource_path('js/utils/posSalePayload.mjs'));
        $document = file_get_contents(resource_path('views/pos/proformas/_document.blade.php'));

        $this->assertStringContainsString('Agregar productos o servicios', $sales);
        $this->assertStringContainsString("line.line_type === 'service'", $sales);
        $this->assertStringContainsString('el cobro no significa que el trabajo se haya realizado', $sales);
        $this->assertStringContainsString("{ line_type: 'service', service_id:", $payload);
        $this->assertStringContainsString("'Servicio: ' : 'Producto: '", $document);
        $this->assertStringContainsString('Subtotal de líneas', $document);
        $this->assertStringContainsString('Solo se generan proformas', file_get_contents(app_path('Services/PosSaleService.php')));
    }
}
