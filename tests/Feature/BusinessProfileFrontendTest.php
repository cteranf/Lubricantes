<?php

namespace Tests\Feature;

use Tests\TestCase;

class BusinessProfileFrontendTest extends TestCase
{
    public function test_admin_business_profile_screen_has_progressive_grouped_form_and_logo_lifecycle(): void
    {
        $view = file_get_contents(resource_path('js/views/admin/BusinessProfile.vue'));
        $router = file_get_contents(resource_path('js/router.js'));
        $layout = file_get_contents(resource_path('js/layouts/AdminLayout.vue'));
        $request = file_get_contents(app_path('Http/Requests/Admin/UpdateBusinessProfileRequest.php'));
        $fieldInputStart = strpos($view, 'const FieldInput = defineComponent({');
        $fieldInputEnd = strpos($view, 'const loading = ref(true);', $fieldInputStart);
        $fieldInput = substr($view, $fieldInputStart, $fieldInputEnd - $fieldInputStart);

        $this->assertStringContainsString('Identidad del negocio', $view);
        $this->assertStringContainsString('Dirección y contacto', $view);
        $this->assertStringContainsString('Configuración operativa de consulta', $view);
        $this->assertStringContainsString('Información pendiente', $view);
        $this->assertStringContainsString('RUC', $view);
        $this->assertStringContainsString('no consulta SUNAT', $view);
        $this->assertStringContainsString('config/payment.php', $view);
        $this->assertStringContainsString('config/app.php', $view);
        $this->assertStringContainsString('URL.createObjectURL', $view);
        $this->assertStringContainsString('URL.revokeObjectURL', $view);
        $this->assertStringContainsString('logoLimits.max_width', $view);
        $this->assertStringContainsString('logoLimits.max_height', $view);
        $this->assertStringContainsString('Retirar vista previa nueva', $view);
        $this->assertStringContainsString('Eliminar logo guardado', $view);
        $this->assertSame(1, substr_count($view, 'label="Guardar'));
        $this->assertStringContainsString("import { useToast } from 'primevue/usetoast';", $view);
        $this->assertStringContainsString("toast.add({ severity: 'success', summary: 'Datos del negocio guardados'", $view);
        $this->assertStringContainsString("api.post('/admin/business-profile', body)", $view);
        $this->assertStringContainsString("formError.value = errors.value.request?.[0] ?? '';", $view);
        $this->assertStringContainsString('role="alert"', $view);
        $this->assertStringContainsString('inheritAttrs: false', $fieldInput);
        $this->assertStringContainsString("class: ['form-control', attrs.class]", $fieldInput);
        $this->assertStringContainsString(':deep(.form-control)', $view);
        $this->assertStringContainsString("path: '/admin/business-profile'", $router);
        $this->assertStringContainsString("label: 'Datos del negocio'", $layout);
        $this->assertStringContainsString('$this->user()?->is_active', $request);
        $this->assertStringContainsString('$this->user()?->isAdmin()', $request);
    }

    public function test_business_tax_profile_ui_is_separate_versioned_and_does_not_claim_tax_eligibility(): void
    {
        $view = file_get_contents(resource_path('js/views/admin/BusinessProfile.vue'));
        $routes = file_get_contents(base_path('routes/api.php'));
        $service = file_get_contents(app_path('Services/BusinessTaxProfileService.php'));
        $migration = file_get_contents(database_path('migrations/2026_12_01_000000_create_business_tax_profile_versions_tables.php'));

        $this->assertStringContainsString('Régimen tributario declarado', $view);
        $this->assertStringContainsString('No existe un perfil tributario vigente.', $view);
        $this->assertStringContainsString('Elegibilidad pendiente de revisión contable.', $view);
        $this->assertStringContainsString('habilita boletas, facturas o emisión electrónica', $view);
        $this->assertStringContainsString("api.get('/admin/business-tax-profile'", $view);
        $this->assertStringContainsString("api.post('/admin/business-tax-profile/versions'", $view);
        $this->assertStringContainsString('Recargar versión vigente', $view);
        $this->assertStringContainsString('expected_version', $view);
        $this->assertStringContainsString('idempotency_key', $view);
        $this->assertStringContainsString('profile_context', $view);
        $this->assertStringContainsString('ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL', $view);
        $this->assertStringContainsString("import { useConfirm } from 'primevue/useconfirm'", $view);
        $this->assertStringContainsString('confirm.require({', $view);
        $this->assertStringContainsString('La versión anterior permanecerá en el historial.', $view);
        $this->assertStringContainsString('business-tax-profile.show', $routes);
        $this->assertStringContainsString('business-tax-profile.versions.store', $routes);
        $this->assertStringContainsString('eligibility_status', $service);
        $this->assertStringContainsString('pending_review', $service);
        $this->assertStringContainsString('lockForUpdate()', $service);
        $this->assertStringContainsString('No se puede revertir la migración', $migration);
    }
}
