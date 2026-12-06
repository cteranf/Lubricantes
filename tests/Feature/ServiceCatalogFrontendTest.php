<?php

namespace Tests\Feature;

use Tests\TestCase;

class ServiceCatalogFrontendTest extends TestCase
{
    public function test_service_catalog_is_in_admin_catalog_navigation_and_uses_responsive_crud_contract(): void
    {
        $view = file_get_contents(resource_path('js/views/admin/Services.vue'));
        $router = file_get_contents(resource_path('js/router.js'));
        $layout = file_get_contents(resource_path('js/layouts/AdminLayout.vue'));

        foreach ([
            'Nuevo servicio', 'Buscar por código o nombre', 'Todos', 'Activos', 'Inactivos',
            'Precio final (S/)', 'Duración estimada (minutos, opcional)', 'Clasificación tributaria (opcional)',
            'Unidad técnica del servicio', 'Naturaleza de cantidad', 'Unidad de servicio (ZZ · Catálogo SUNAT 03)',
            'Pendiente de definir', 'service.unit_pending', 'Unidad pendiente',
            'no certifica SUNAT ni constituye aprobación contable', 'Los servicios gratuitos están fuera de esta etapa;',
            'No hay servicios para mostrar', 'role="dialog"', 'aria-modal="true"', 'Cancelar',
            'confirm.require', '/admin/services', '/status', 'AdminPagination', 'md:hidden', 'md:block',
        ] as $expected) {
            $this->assertStringContainsString($expected, $view);
        }

        $this->assertStringContainsString("path: '/admin/services'", $router);
        $this->assertStringContainsString('meta: { requiresAdmin: true }', $router);
        $this->assertStringContainsString("{ label: 'Servicios', to: '/admin/services'", $layout);
        $this->assertStringNotContainsString('warehouse_id', $view);
        $this->assertStringNotContainsString('stock', $view);
        $this->assertStringNotContainsString('value="NIU"', $view);
    }

    public function test_public_service_catalog_is_navigable_and_reuses_server_search_pagination_and_cart(): void
    {
        $view = file_get_contents(resource_path('js/views/ServiceCatalog.vue'));
        $router = file_get_contents(resource_path('js/router.js'));
        $navbar = file_get_contents(resource_path('js/components/Navbar.vue'));
        $cart = file_get_contents(resource_path('js/views/Cart.vue'));
        $checkout = file_get_contents(resource_path('js/views/Checkout.vue'));

        $this->assertStringContainsString("path: '/services'", $router);
        $this->assertStringContainsString("{ label: 'Servicios', to: '/services' }", $navbar);
        $this->assertStringContainsString('id="mobile-navigation"', $navbar);
        foreach ([
            "api.get('/services'", 'params:', 'page:', 'per_page: 20', 'CatalogPagination',
            'service.description', 'service.estimated_duration_minutes', 'formatPen(service.price)',
            'cartStore.addService(service)', 'Ir al carrito', 'No pudimos cargar los servicios',
            'Reintentar', 'No encontramos servicios', 'AbortController', 'aria-live="polite"',
        ] as $expected) {
            $this->assertStringContainsString($expected, $view);
        }
        $this->assertStringNotContainsString('tax_affectation', $view);
        $this->assertStringNotContainsString('SPOT', $view);
        $this->assertStringContainsString("{ path: '/checkout', component: Checkout, meta: { noindex: true } }", $router);
        $this->assertStringContainsString("if (!authStore.isAuthenticated) return router.push('/login?redirect=/checkout')", $checkout);
        $this->assertStringContainsString("api.get('/services'", $cart);
        $this->assertStringContainsString('cartStore.addService(service)', $cart);
        $this->assertStringContainsString("line_type: item.line_type || 'product'", $checkout);
        $this->assertStringContainsString('service_id: item.service_id', $checkout);
    }
}
