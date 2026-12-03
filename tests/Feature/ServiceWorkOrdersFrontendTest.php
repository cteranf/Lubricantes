<?php

namespace Tests\Feature;

use Tests\TestCase;

class ServiceWorkOrdersFrontendTest extends TestCase
{
    public function test_work_order_navigation_is_role_scoped_and_view_uses_server_permissions_and_snapshots(): void
    {
        $layout = file_get_contents(resource_path('js/layouts/AdminLayout.vue'));
        $router = file_get_contents(resource_path('js/router.js'));
        $view = file_get_contents(resource_path('js/views/admin/ServiceWorkOrders.vue'));
        $users = file_get_contents(resource_path('js/views/admin/Users.vue'));

        $this->assertStringContainsString("label: 'Órdenes de trabajo', to: '/admin/service-work-orders'", $layout);
        $this->assertStringContainsString("item.to === '/admin/service-work-orders'", $layout);
        $this->assertStringContainsString('requiresServiceWorkOrders', $router);
        $this->assertStringContainsString("authStore.user?.role !== 'service_technician'", $router);
        $this->assertStringContainsString('api.get(\'/service-work-orders\'', $view);
        $this->assertStringContainsString('selected.value?.execution_ready', $view);
        $this->assertStringContainsString('auth.user?.id', $view);
        $this->assertStringContainsString('selected.service_lines', $view);
        $this->assertStringContainsString('internal_notes', $view);
        $this->assertStringContainsString('reason', $view);
        $this->assertStringContainsString('service_technician', $users);
        $this->assertStringContainsString('Técnico de servicios', $users);
        $this->assertStringNotContainsString('payment_data', $view);
        $this->assertStringNotContainsString('paymentTransactions', $view);
    }
}
