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
}
