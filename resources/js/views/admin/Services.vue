<template>
    <AdminLayout>
        <main class="mx-auto max-w-7xl space-y-6" aria-labelledby="services-title">
            <AdminPageHeader eyebrow="CATÁLOGO" title="Servicios" title-id="services-title" description="Administra servicios comerciales sin asociarlos a productos ni a existencias.">
                <template #action><button type="button" class="primary-button" :disabled="loading || saving" @click="openCreate"><i class="pi pi-plus mr-2" aria-hidden="true"></i>Nuevo servicio</button></template>
            </AdminPageHeader>

            <section class="rounded-2xl bg-white p-4 shadow-sm sm:p-5" aria-label="Filtros de servicios">
                <form class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_13rem_auto]" @submit.prevent="load(1)">
                    <label class="field-label">Buscar por código o nombre
                        <input v-model.trim="search" type="search" class="field mt-1" placeholder="Código o nombre del servicio" maxlength="120" autocomplete="off">
                    </label>
                    <label class="field-label">Estado
                        <select v-model="activeFilter" class="field mt-1"><option value="">Todos</option><option value="1">Activos</option><option value="0">Inactivos</option></select>
                    </label>
                    <div class="flex flex-wrap items-end gap-2">
                        <button type="submit" class="primary-button" :disabled="loading"><i class="pi pi-search mr-2" aria-hidden="true"></i>Buscar</button>
                        <button type="button" class="secondary-button" :disabled="loading" @click="clearFilters">Limpiar</button>
                    </div>
                </form>
            </section>

            <div v-if="loadError" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">
                <p class="font-bold">No se pudo cargar el catálogo</p><p class="mt-1">{{ loadError }}</p>
                <button type="button" class="mt-3 secondary-button" :disabled="loading" @click="load(page)">Reintentar</button>
            </div>

            <section v-else class="overflow-hidden rounded-2xl bg-white shadow-sm" aria-label="Listado de servicios">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3 sm:px-5">
                    <h2 class="font-bold text-slate-900">Servicios registrados</h2>
                    <span class="text-sm text-slate-600" aria-live="polite">{{ summary }}</span>
                </div>
                <div v-if="loading" class="space-y-3 p-5" role="status" aria-live="polite"><span class="sr-only">Cargando servicios…</span><div v-for="row in 4" :key="row" class="h-14 animate-pulse rounded-lg bg-slate-100"></div></div>
                <AdminEmptyState v-else-if="!items.length" icon="pi pi-wrench" title="No hay servicios para mostrar" :description="search || activeFilter !== '' ? 'Prueba otra búsqueda o limpia los filtros.' : 'Registra el primer servicio para comenzar.'">
                    <button v-if="!search && activeFilter === ''" type="button" class="primary-button mt-4" @click="openCreate">Nuevo servicio</button>
                    <button v-else type="button" class="secondary-button mt-4" @click="clearFilters">Limpiar filtros</button>
                </AdminEmptyState>
                <template v-else>
                    <div class="hidden overflow-x-auto md:block">
                        <table class="w-full min-w-[980px] text-left text-sm">
                            <thead class="bg-slate-100 text-xs font-bold uppercase tracking-wide text-slate-600"><tr><th scope="col" class="p-4">Servicio</th><th scope="col" class="p-4">Precio final</th><th scope="col" class="p-4">Unidad / cantidad</th><th scope="col" class="p-4">Duración</th><th scope="col" class="p-4">Clasificación registrada</th><th scope="col" class="p-4">Estado</th><th scope="col" class="p-4 text-right">Acciones</th></tr></thead>
                            <tbody><tr v-for="service in items" :key="service.id" class="border-t border-slate-100"><td class="max-w-sm p-4"><p class="font-bold text-slate-900">{{ service.name }}</p><p class="mt-1 text-xs text-slate-600">{{ service.code }}<span v-if="service.description"> · {{ service.description }}</span></p></td><td class="whitespace-nowrap p-4 font-semibold">{{ formatPrice(service.price) }}</td><td class="p-4"><span v-if="!service.unit_pending">{{ service.unit_label }}<small class="block text-slate-500">{{ quantityNatureLabel(service.quantity_nature) }}</small></span><span v-else class="text-amber-800">Unidad pendiente</span></td><td class="p-4">{{ durationLabel(service.estimated_duration_minutes) }}</td><td class="p-4"><span>{{ service.tax_affectation_label || 'Sin clasificar' }}</span><span v-if="service.tax_affectation" class="mt-1 block text-xs text-amber-800">Declaración registrada; no es certificación</span></td><td class="p-4"><AdminStatusBadge :active="service.is_active" :active-label="'Activo'" :inactive-label="'Inactivo'" /></td><td class="p-4"><div class="flex justify-end gap-2"><button type="button" class="table-action" :disabled="saving" @click="openEdit(service)">Editar</button><button type="button" class="table-action" :class="service.is_active ? 'text-red-700' : 'text-emerald-700'" :disabled="saving" @click="confirmStatus(service)">{{ service.is_active ? 'Desactivar' : 'Activar' }}</button></div></td></tr></tbody>
                        </table>
                    </div>
                    <ul class="divide-y divide-slate-100 md:hidden" aria-label="Servicios">
                        <li v-for="service in items" :key="service.id" class="space-y-3 p-4">
                            <div class="flex items-start justify-between gap-3"><div class="min-w-0"><p class="break-words font-bold text-slate-900">{{ service.name }}</p><p class="mt-1 text-sm text-slate-600">Código: {{ service.code }}</p></div><AdminStatusBadge :active="service.is_active" :active-label="'Activo'" :inactive-label="'Inactivo'" /></div>
                            <p v-if="service.description" class="break-words text-sm text-slate-700">{{ service.description }}</p>
                            <p class="text-sm"><span class="font-semibold">Unidad:</span> {{ service.unit_pending ? 'Pendiente de definir' : `${service.unit_label} · ${quantityNatureLabel(service.quantity_nature)}` }}</p>
                            <dl class="grid grid-cols-2 gap-2 text-sm"><div><dt class="text-xs font-semibold text-slate-500">Precio final</dt><dd class="font-semibold">{{ formatPrice(service.price) }}</dd></div><div><dt class="text-xs font-semibold text-slate-500">Duración</dt><dd>{{ durationLabel(service.estimated_duration_minutes) }}</dd></div><div class="col-span-2"><dt class="text-xs font-semibold text-slate-500">Clasificación</dt><dd>{{ service.tax_affectation_label || 'Sin clasificar' }}<span v-if="service.tax_affectation" class="block text-xs text-amber-800">Declaración registrada; no es certificación</span></dd></div></dl>
                            <div class="flex flex-wrap gap-2"><button type="button" class="table-action" :disabled="saving" @click="openEdit(service)">Editar</button><button type="button" class="table-action" :class="service.is_active ? 'text-red-700' : 'text-emerald-700'" :disabled="saving" @click="confirmStatus(service)">{{ service.is_active ? 'Desactivar' : 'Activar' }}</button></div>
                        </li>
                    </ul>
                    <AdminPagination :page="page" :last-page="lastPage" :loading="loading" :summary="summary" @change="load" />
                </template>
            </section>

            <div v-if="modalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-3" role="dialog" aria-modal="true" aria-labelledby="service-modal-title" @click.self="closeModal">
                <form class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white shadow-2xl" @submit.prevent="save">
                    <header class="border-b border-slate-100 p-5"><h2 id="service-modal-title" class="text-xl font-black text-slate-900">{{ editing ? 'Editar servicio' : 'Nuevo servicio' }}</h2><p class="mt-1 text-sm text-slate-600">Los servicios gratuitos están fuera de esta etapa; el precio debe ser positivo.</p></header>
                    <div class="grid gap-4 p-5 sm:grid-cols-2">
                        <div><label for="service-code" class="field-label">Código único</label><input id="service-code" v-model.trim="form.code" class="field mt-1" maxlength="50" required :aria-invalid="Boolean(fieldError('code'))" :disabled="saving"><p v-if="fieldError('code')" class="field-error">{{ fieldError('code') }}</p><p v-else class="field-help">Se normaliza a mayúsculas para detectar duplicados.</p></div>
                        <div><label for="service-name" class="field-label">Nombre</label><input id="service-name" v-model.trim="form.name" class="field mt-1" maxlength="180" required :aria-invalid="Boolean(fieldError('name'))" :disabled="saving"><p v-if="fieldError('name')" class="field-error">{{ fieldError('name') }}</p></div>
                        <div><label for="service-price" class="field-label">Precio final (S/)</label><input id="service-price" v-model.trim="form.price" type="number" min="0.01" max="99999999.99" step="0.01" inputmode="decimal" class="field mt-1" required :aria-invalid="Boolean(fieldError('price'))" :disabled="saving"><p v-if="fieldError('price')" class="field-error">{{ fieldError('price') }}</p><p v-else class="field-help">Importe en soles, hasta dos decimales.</p></div>
                        <div><label for="service-duration" class="field-label">Duración estimada (minutos, opcional)</label><input id="service-duration" v-model.trim="form.estimated_duration_minutes" type="number" min="1" max="65535" step="1" inputmode="numeric" class="field mt-1" :aria-invalid="Boolean(fieldError('estimated_duration_minutes'))" :disabled="saving"><p v-if="fieldError('estimated_duration_minutes')" class="field-error">{{ fieldError('estimated_duration_minutes') }}</p></div>
                        <div><label for="service-unit" class="field-label">Unidad técnica del servicio</label><select id="service-unit" v-model="form.unit_code" class="field mt-1" :aria-invalid="Boolean(fieldError('unit_code'))" :disabled="saving"><option value="">{{ editing ? 'Pendiente de definir' : 'Selecciona una unidad' }}</option><option value="ZZ">Unidad de servicio (ZZ · Catálogo SUNAT 03)</option></select><p v-if="fieldError('unit_code')" class="field-error">{{ fieldError('unit_code') }}</p><p v-else class="field-help">ZZ es la unidad comercial de servicios; no se asigna NIU a servicios.</p></div>
                        <div><label for="service-quantity-nature" class="field-label">Naturaleza de cantidad</label><select id="service-quantity-nature" v-model="form.quantity_nature" class="field mt-1" :aria-invalid="Boolean(fieldError('quantity_nature'))" :disabled="saving"><option value="">{{ editing ? 'Pendiente de definir' : 'Selecciona una naturaleza' }}</option><option value="quantifiable">Cuantificable</option><option value="non_quantifiable">No cuantificable (cantidad 1)</option></select><p v-if="fieldError('quantity_nature')" class="field-error">{{ fieldError('quantity_nature') }}</p><p v-else class="field-help">El catálogo no convierte servicios históricos ni cambia ventas existentes.</p></div>
                        <div class="sm:col-span-2"><label for="service-description" class="field-label">Descripción (opcional)</label><textarea id="service-description" v-model.trim="form.description" rows="3" maxlength="5000" class="field mt-1" :aria-invalid="Boolean(fieldError('description'))" :disabled="saving"></textarea><p v-if="fieldError('description')" class="field-error">{{ fieldError('description') }}</p></div>
                        <div class="sm:col-span-2"><label for="service-tax-affectation" class="field-label">Clasificación tributaria (opcional)</label><select id="service-tax-affectation" v-model="form.tax_affectation" class="field mt-1" :aria-invalid="Boolean(fieldError('tax_affectation'))" :disabled="saving"><option value="">Sin clasificación</option><option value="10">Gravada: operación onerosa</option><option value="20">Exonerada: operación onerosa</option><option value="30">Inafecta: operación onerosa</option></select><p v-if="fieldError('tax_affectation')" class="field-error">{{ fieldError('tax_affectation') }}</p><p v-else class="field-help">La clasificación es una declaración del catálogo; no certifica SUNAT ni constituye aprobación contable.</p></div>
                        <label class="flex min-h-11 items-center gap-3 text-sm font-semibold text-slate-800 sm:col-span-2"><input v-model="form.is_active" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-blue-700 focus:ring-blue-600" :disabled="saving">Servicio activo</label>
                        <p v-if="formError" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 sm:col-span-2" role="alert">{{ formError }}</p>
                    </div>
                    <footer class="flex flex-col-reverse gap-2 border-t border-slate-100 p-5 sm:flex-row sm:justify-end"><button type="button" class="secondary-button" :disabled="saving" @click="closeModal">Cancelar</button><button type="submit" class="primary-button" :disabled="saving">{{ saving ? 'Guardando…' : editing ? 'Guardar cambios' : 'Crear servicio' }}</button></footer>
                </form>
            </div>
        </main>
    </AdminLayout>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';
import api from '@/api';
import AdminLayout from '@/layouts/AdminLayout.vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import AdminPagination from '@/components/admin/AdminPagination.vue';
import AdminStatusBadge from '@/components/admin/AdminStatusBadge.vue';
import AdminEmptyState from '@/components/admin/AdminEmptyState.vue';

const confirm = useConfirm();
const toast = useToast();
const items = ref([]);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const loading = ref(false);
const saving = ref(false);
const loadError = ref('');
const formError = ref('');
const fieldErrors = ref({});
const search = ref('');
const activeFilter = ref('');
const modalOpen = ref(false);
const editing = ref(false);
let requestSequence = 0;
const summary = computed(() => total.value ? `Página ${page.value} · ${items.value.length} de ${total.value} servicios` : 'Sin servicios para mostrar');

function emptyForm() { return { id: null, code: '', name: '', description: '', price: '', estimated_duration_minutes: '', tax_affectation: '', unit_code: '', quantity_nature: '', is_active: true }; }
const form = ref(emptyForm());

async function load(target = 1) {
    const sequence = ++requestSequence;
    loading.value = true;
    loadError.value = '';
    try {
        const { data } = await api.get('/admin/services', { params: { page: target, per_page: 15, search: search.value || undefined, is_active: activeFilter.value || undefined } });
        if (sequence !== requestSequence) return;
        items.value = Array.isArray(data.data) ? data.data : [];
        page.value = Number(data.meta?.current_page) || target;
        lastPage.value = Number(data.meta?.last_page) || 1;
        total.value = Number(data.meta?.total) || 0;
    } catch {
        if (sequence === requestSequence) loadError.value = 'Inténtalo nuevamente. No se modificó ningún servicio.';
    } finally {
        if (sequence === requestSequence) loading.value = false;
    }
}

function clearFilters() { search.value = ''; activeFilter.value = ''; load(1); }
function openCreate() { editing.value = false; form.value = emptyForm(); fieldErrors.value = {}; formError.value = ''; modalOpen.value = true; }
function openEdit(service) {
    editing.value = true;
    form.value = { id: service.id, code: service.code, name: service.name, description: service.description || '', price: service.price, estimated_duration_minutes: service.estimated_duration_minutes ?? '', tax_affectation: service.tax_affectation || '', unit_code: service.unit_code || '', quantity_nature: service.quantity_nature || '', is_active: service.is_active };
    fieldErrors.value = {};
    formError.value = '';
    modalOpen.value = true;
}
function closeModal() { if (saving.value) return; modalOpen.value = false; form.value = emptyForm(); fieldErrors.value = {}; formError.value = ''; }
function fieldError(key) { return fieldErrors.value[key]?.[0] || ''; }
function payload() {
    return { ...form.value, estimated_duration_minutes: form.value.estimated_duration_minutes === '' ? null : Number(form.value.estimated_duration_minutes), tax_affectation: form.value.tax_affectation || null, unit_code: form.value.unit_code || null, quantity_nature: form.value.quantity_nature || null };
}
async function save() {
    if (saving.value) return;
    saving.value = true;
    fieldErrors.value = {};
    formError.value = '';
    try {
        if (editing.value) await api.put(`/admin/services/${form.value.id}`, payload());
        else await api.post('/admin/services', payload());
        toast.add({ severity: 'success', summary: 'Servicio guardado', detail: 'Los cambios se guardaron correctamente.', life: 3000 });
        modalOpen.value = false;
        form.value = emptyForm();
        await load(1);
    } catch (error) {
        fieldErrors.value = error.response?.status === 422 ? error.response.data.errors || {} : {};
        formError.value = error.response?.status === 422 ? '' : (error.response?.data?.message || 'No se pudo guardar el servicio. Revisa tu conexión e inténtalo otra vez.');
    } finally {
        saving.value = false;
    }
}
function confirmStatus(service) {
    const next = !service.is_active;
    confirm.require({
        message: `¿${next ? 'Activar' : 'Desactivar'} “${service.name}”? Se conservarán sus datos para referencias futuras.`,
        header: 'Confirmar estado del servicio',
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: next ? 'Activar servicio' : 'Desactivar servicio',
        rejectLabel: 'Cancelar',
        accept: () => changeStatus(service, next),
    });
}
async function changeStatus(service, isActive) {
    if (saving.value) return;
    saving.value = true;
    try {
        await api.patch(`/admin/services/${service.id}/status`, { is_active: isActive });
        toast.add({ severity: 'success', summary: 'Estado actualizado', detail: `Servicio ${isActive ? 'activado' : 'desactivado'}.`, life: 3000 });
        await load(page.value);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'No se pudo cambiar el estado', detail: error.response?.data?.message || 'Inténtalo nuevamente.', life: 3500 });
    } finally {
        saving.value = false;
    }
}
function formatPrice(value) { return new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'PEN' }).format(Number(value) || 0); }
function durationLabel(value) { return value ? `${value} min` : 'No indicada'; }
function quantityNatureLabel(value) { return value === 'quantifiable' ? 'Cantidad entera positiva' : value === 'non_quantifiable' ? 'No cuantificable · cantidad 1' : 'Pendiente'; }
onMounted(() => load());
onBeforeUnmount(() => { requestSequence += 1; });
</script>

<style scoped>
.primary-button,.secondary-button{display:inline-flex;min-height:2.75rem;align-items:center;justify-content:center;border-radius:.65rem;padding:.625rem 1rem;font-size:.875rem;font-weight:700}.primary-button{background:#1d4ed8;color:#fff}.primary-button:hover:not(:disabled){background:#1e40af}.secondary-button{border:1px solid #cbd5e1;background:#fff;color:#334155}.primary-button:disabled,.secondary-button:disabled{cursor:not-allowed;opacity:.55}.primary-button:focus-visible,.secondary-button:focus-visible,.table-action:focus-visible{outline:2px solid #1d4ed8;outline-offset:2px}.field-label{display:block;font-size:.875rem;font-weight:700;color:#334155}.field{display:block;width:100%;min-height:2.75rem;border:1px solid #cbd5e1;border-radius:.65rem;padding:.625rem .75rem;color:#0f172a}.field:focus{border-color:#2563eb;outline:2px solid #2563eb;outline-offset:1px}.field[aria-invalid="true"]{border-color:#b91c1c}.field-error{margin-top:.35rem;color:#b91c1c;font-size:.8rem;font-weight:600}.field-help{margin-top:.35rem;color:#475569;font-size:.8rem}.table-action{min-height:2.5rem;border-radius:.5rem;padding:.5rem .7rem;font-weight:700;color:#1d4ed8}.table-action:disabled{cursor:not-allowed;opacity:.5}
</style>
