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
}
