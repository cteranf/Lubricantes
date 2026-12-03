<template>
    <AdminLayout>
        <main class="mx-auto max-w-7xl space-y-5" aria-labelledby="work-orders-title">
            <AdminPageHeader eyebrow="OPERACIÓN DE SERVICIOS" title="Órdenes de trabajo" title-id="work-orders-title" description="Organiza los servicios vendidos. El estado de ejecución proviene del historial de cada línea." />

            <section v-if="notice" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900" role="status" aria-live="polite">{{ notice }}</section>
            <section v-if="error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert"><p class="font-bold">No se completó la operación</p><p class="mt-1">{{ error }}</p><button type="button" class="mt-3 rounded-lg border border-red-300 px-3 py-2 font-semibold" @click="load(page)">Reintentar</button></section>

            <section v-if="isAdmin" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="font-bold text-slate-900">Autorizaciones de técnicos por sede</h2><p class="mt-1 text-sm text-slate-600">Esta capacidad es independiente de Tesorería, Facturación y caja POS.</p></div><button class="secondary-button" type="button" :disabled="optionsLoading" @click="assignmentPanel = !assignmentPanel">{{ assignmentPanel ? 'Ocultar autorizaciones' : 'Gestionar autorizaciones' }}</button></div>
                <div v-if="assignmentPanel" class="mt-4 space-y-4 border-t border-slate-100 pt-4">
                    <form class="grid gap-3 md:grid-cols-[1fr_1fr_1.2fr_auto]" @submit.prevent="grantAssignment">
                        <label class="field-label">Sede<select v-model="grantForm.branch_id" required class="field"><option value="">Selecciona una sede</option><option v-for="branch in options.branches" :key="branch.id" :value="branch.id">{{ branch.name }} · {{ branch.code }}</option></select></label>
                        <label class="field-label">Técnico<select v-model="grantForm.user_id" required class="field"><option value="">Selecciona un técnico</option><option v-for="user in techniciansForGrant" :key="user.id" :value="user.id">{{ user.name }} · {{ user.email }}</option></select></label>
                        <label class="field-label">Motivo (opcional)<input v-model.trim="grantForm.reason" class="field" maxlength="500" placeholder="Asignación o reactivación" /></label>
                        <button class="primary-button self-end" :disabled="saving || optionsLoading">{{ saving ? 'Guardando…' : 'Autorizar técnico' }}</button>
                    </form>
                    <div v-if="activeAssignments.length" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        <article v-for="assignment in activeAssignments" :key="assignment.id" class="flex min-w-0 items-start justify-between gap-3 rounded-xl border border-slate-200 p-3">
                            <div class="min-w-0"><p class="break-words font-semibold">{{ assignment.user?.name || 'Cuenta no disponible' }}</p><p class="text-sm text-slate-600">{{ assignment.branch?.name || 'Sede no disponible' }}</p><p class="text-xs text-slate-500">Autorizado {{ date(assignment.assigned_at) }}</p></div>
                            <button class="text-sm font-bold text-red-700 underline" type="button" :disabled="saving" @click="revokeAssignment(assignment)">Revocar</button>
                        </article>
                    </div>
                    <p v-else class="text-sm text-slate-600">No hay autorizaciones activas.</p>
                </div>
            </section>

            <form class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:grid-cols-2 xl:grid-cols-[minmax(12rem,1.5fr)_minmax(10rem,1fr)_minmax(10rem,1fr)_minmax(9rem,.8fr)_auto]" @submit.prevent="load(1)">
                <label class="field-label sm:col-span-2 xl:col-span-1">Buscar<input v-model.trim="filters.search" class="field" placeholder="Pedido, servicio, código o placa" /></label>
                <label v-if="isAdmin" class="field-label">Sede<select v-model="filters.branch_id" class="field"><option value="">Todas</option><option v-for="branch in options.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option></select></label>
                <label v-if="isAdmin" class="field-label">Responsable<select v-model="filters.assigned_to" class="field"><option value="">Todos</option><option v-for="user in options.technicians" :key="user.id" :value="user.id">{{ user.name }}</option></select></label>
                <label class="field-label">Ejecución<select v-model="filters.status" class="field"><option value="">Todos</option><option v-for="state in statuses" :key="state.value" :value="state.value">{{ state.label }}</option></select></label>
                <label v-if="isAdmin" class="field-label">Canal<select v-model="filters.sales_channel" class="field"><option value="">Todos</option><option value="web">Web</option><option value="pos">Tienda</option></select></label>
                <div class="flex items-end gap-2"><button class="primary-button" type="submit" :disabled="loading">Aplicar</button><button class="secondary-button" type="button" :disabled="loading" @click="clearFilters">Limpiar</button></div>
            </form>

            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="Bandeja de órdenes de trabajo">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3"><h2 class="font-bold">Trabajos</h2><span class="text-sm text-slate-600" aria-live="polite">{{ total ? `${firstItem}–${lastItem} de ${total}` : 'Sin resultados' }}</span></header>
                <div v-if="loading" class="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-3" role="status"><span class="sr-only">Cargando órdenes de trabajo…</span><div v-for="n in 3" :key="n" class="h-40 animate-pulse rounded-xl bg-slate-100"></div></div>
                <AdminEmptyState v-else-if="!workOrders.length" icon="pi pi-wrench" title="No hay órdenes de trabajo" :description="hasFilters ? 'No hay trabajos con estos filtros. Prueba otros criterios.' : 'Las órdenes aparecen al confirmar una venta con servicios.'" />
                <div v-else class="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-3">
                    <article v-for="workOrder in workOrders" :key="workOrder.id" class="flex min-w-0 flex-col rounded-xl border border-slate-200 p-4 transition hover:border-blue-300 hover:shadow-sm">
                        <div class="flex items-start justify-between gap-3"><div class="min-w-0"><p class="font-black text-slate-900">Trabajo #{{ workOrder.id }} · Pedido #{{ workOrder.order.id }}</p><p class="mt-1 text-sm text-slate-600">{{ workOrder.order.sales_channel === 'pos' ? 'Tienda' : 'Web' }}<template v-if="isAdmin"> · {{ money(workOrder.order.total) }}</template></p></div><span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-bold" :class="stateTone(workOrder.execution_status)">{{ stateLabel(workOrder.execution_status) }}</span></div>
                        <p class="mt-3 text-sm font-semibold text-slate-800">{{ workOrder.service_lines.map(line => line.name).join(' · ') }}</p>
                        <p class="mt-2 text-sm text-slate-600">{{ workOrder.branch?.name || 'Sede por asignar' }} · {{ workOrder.technician?.name || 'Responsable por asignar' }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ workOrder.service_lines.length }} líneas · {{ statusCounts(workOrder.execution_counts) }}</p>
                        <p v-if="isAdmin" class="mt-3 text-sm font-semibold" :class="workOrder.order.payment_status === 'approved' ? 'text-emerald-700' : 'text-amber-800'">{{ paymentLabel(workOrder.order.payment_status) }}</p>
                        <button type="button" class="secondary-button mt-4 w-full" @click="openDetail(workOrder.id)">Ver detalle</button>
                    </article>
                </div>
                <footer v-if="lastPage > 1" class="flex items-center justify-between border-t border-slate-100 p-4"><button class="secondary-button" type="button" :disabled="page <= 1 || loading" @click="load(page - 1)">Anterior</button><span class="text-sm text-slate-600">Página {{ page }} de {{ lastPage }}</span><button class="secondary-button" type="button" :disabled="page >= lastPage || loading" @click="load(page + 1)">Siguiente</button></footer>
            </section>

            <div v-if="selected" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/60 p-0 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="detail-title" @click.self="closeDetail">
                <section class="max-h-[96vh] w-full max-w-4xl overflow-y-auto rounded-t-2xl bg-white shadow-2xl sm:max-h-[92vh] sm:rounded-2xl">
                    <header class="sticky top-0 z-10 flex items-start justify-between gap-3 border-b border-slate-200 bg-white p-4 sm:p-5"><div><p class="text-xs font-bold uppercase tracking-wide text-blue-700">{{ selected.order.sales_channel === 'pos' ? 'Tienda' : 'Web' }} · Pedido #{{ selected.order.id }}</p><h2 id="detail-title" class="mt-1 text-xl font-black">Orden de trabajo #{{ selected.id }}</h2></div><button class="secondary-button" type="button" aria-label="Cerrar detalle" @click="closeDetail">Cerrar</button></header>
                    <div class="space-y-5 p-4 sm:p-6">
                        <p v-if="!selected.execution_ready" class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">La ejecución está bloqueada hasta verificar el pago completo y una sede activa con responsable técnico autorizado. Un pago parcial o una autorización vencida no habilitan el inicio.</p>
                        <dl class="grid gap-3 rounded-xl bg-slate-50 p-4 text-sm sm:grid-cols-3"><div v-if="isAdmin"><dt class="text-slate-500">Pago</dt><dd class="font-bold">{{ paymentLabel(selected.order.payment_status) }}</dd></div><div v-if="isAdmin"><dt class="text-slate-500">Total del pedido</dt><dd class="font-bold">{{ money(selected.order.total) }}</dd></div><div><dt class="text-slate-500">Sede</dt><dd class="font-bold">{{ selected.branch?.name || 'Por asignar' }}</dd></div><div><dt class="text-slate-500">Responsable</dt><dd class="font-bold">{{ selected.technician?.name || 'Por asignar' }}</dd></div></dl>
                        <section v-if="isAdmin" class="rounded-xl border border-slate-200 p-4"><h3 class="font-bold">Asignación y enrutamiento</h3><p v-if="selected.service_lines.some(line => line.history?.some(event => event.event === 'started'))" class="mt-1 text-xs text-amber-800">La sede queda bloqueada después del inicio de cualquier servicio; la persona responsable todavía puede reasignarse con motivo.</p><form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="saveAssignment"><label class="field-label">Sede<select v-model="assignmentForm.branch_id" required class="field"><option value="">Selecciona una sede</option><option v-for="branch in options.branches" :key="branch.id" :value="branch.id">{{ branch.name }} · {{ branch.code }}</option></select></label><label class="field-label">Responsable<select v-model="assignmentForm.assigned_to" class="field"><option value="">Sin responsable</option><option v-for="user in techniciansForWorkOrder" :key="user.id" :value="user.id">{{ user.name }}</option></select></label><label class="field-label sm:col-span-2">Motivo de asignación o cambio<input v-model.trim="assignmentForm.reason" class="field" required maxlength="500" autocomplete="off" /></label><button class="primary-button sm:col-span-2 sm:justify-self-end" :disabled="saving">{{ saving ? 'Guardando…' : 'Guardar asignación' }}</button></form></section>
                        <section v-if="isAdmin" class="rounded-xl border border-slate-200 p-4"><h3 class="font-bold">Vehículo y notas internas</h3><p class="mt-1 text-xs text-slate-600">Estos datos solo se muestran en el panel de trabajo; no se agregan al seguimiento del cliente.</p><form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="saveDetails"><label class="field-label">Placa<input v-model.trim="detailsForm.vehicle_plate" class="field uppercase" maxlength="16" autocomplete="off" /></label><label class="field-label">Kilometraje<input v-model.number="detailsForm.odometer_km" class="field" type="number" min="0" step="1" /></label><label class="field-label">Marca<input v-model.trim="detailsForm.vehicle_make" class="field" maxlength="80" /></label><label class="field-label">Modelo<input v-model.trim="detailsForm.vehicle_model" class="field" maxlength="80" /></label><label class="field-label sm:col-span-2">Notas internas<textarea v-model.trim="detailsForm.internal_notes" class="field min-h-24" maxlength="2000" /></label><label class="field-label sm:col-span-2">Motivo del cambio<input v-model.trim="detailsForm.reason" required class="field" maxlength="500" /></label><button class="primary-button sm:col-span-2 sm:justify-self-end" :disabled="saving">Guardar datos</button></form></section>
                        <section class="space-y-3"><h3 class="font-bold">Servicios e historial de ejecución</h3><article v-for="line in selected.service_lines" :key="line.id" class="rounded-xl border border-slate-200 p-4"><div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"><div class="min-w-0"><p class="break-words font-bold">{{ line.name }}</p><p class="mt-1 text-sm text-slate-600">{{ line.code || 'Sin código' }} · Cantidad {{ line.quantity }}<template v-if="isAdmin"> · {{ money(line.subtotal) }}</template></p><span class="mt-2 inline-flex rounded-full px-2.5 py-1 text-xs font-bold" :class="stateTone(line.execution_status)">{{ stateLabel(line.execution_status) }}</span></div><div v-if="canExecute(line)" class="flex flex-wrap gap-2"><button v-if="line.execution_status === 'not_started'" class="primary-button" type="button" :disabled="saving" @click="transition(line, 'start')">Iniciar servicio</button><button v-if="line.execution_status === 'in_progress'" class="primary-button" type="button" :disabled="saving" @click="transition(line, 'complete')">Finalizar servicio</button></div></div><p v-if="line.execution_status === 'unknown'" class="mt-3 text-sm text-amber-900">No hay evidencia histórica suficiente. Revisa el caso; el sistema no lo convierte automáticamente en pendiente.</p><ol v-if="line.history?.length" class="mt-4 space-y-2 border-l-2 border-slate-200 pl-4"><li v-for="(event, index) in line.history" :key="`${line.id}-${index}`" class="text-sm"><p class="font-semibold">{{ eventLabel(event.event) }} · {{ stateLabel(event.status) }}</p><p class="text-xs text-slate-500">{{ date(event.created_at) }} · {{ event.actor || 'Cuenta no disponible' }}</p><p v-if="event.observation" class="mt-1 break-words text-slate-700">{{ event.observation }}</p></li></ol><p v-else class="mt-3 text-sm text-amber-800">Sin historial de ejecución.</p></article></section>
                        <section v-if="selected.audits?.length" class="rounded-xl bg-slate-50 p-4"><h3 class="font-bold">Historial de administración</h3><ol class="mt-3 space-y-3"><li v-for="(audit, index) in selected.audits" :key="index" class="border-l-2 border-slate-300 pl-3 text-sm"><p class="font-semibold">{{ auditLabel(audit.event) }} · {{ audit.actor || 'Cuenta no disponible' }}</p><p class="text-xs text-slate-500">{{ date(audit.created_at) }}</p><p v-if="audit.reason" class="mt-1 text-slate-700">{{ audit.reason }}</p></li></ol></section>
                    </div>
                </section>
            </div>
        </main>
    </AdminLayout>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import { useAuthStore } from '@/stores/auth';
import AdminLayout from '@/layouts/AdminLayout.vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import AdminEmptyState from '@/components/admin/AdminEmptyState.vue';

const auth = useAuthStore();
const confirm = useConfirm();
const isAdmin = computed(() => auth.isAdmin);
const workOrders = ref([]), options = ref({ branches: [], technicians: [], assignments: [] });
const selected = ref(null), page = ref(1), total = ref(0), lastPage = ref(1), loading = ref(false), saving = ref(false), optionsLoading = ref(false), error = ref(''), notice = ref(''), assignmentPanel = ref(false);
const filters = reactive({ search: '', branch_id: '', assigned_to: '', status: '', sales_channel: '' });
const grantForm = reactive({ branch_id: '', user_id: '', reason: '' });
const assignmentForm = reactive({ branch_id: '', assigned_to: '', reason: '' });
const detailsForm = reactive({ vehicle_plate: '', vehicle_make: '', vehicle_model: '', odometer_km: '', internal_notes: '', reason: '' });
const statuses = [{ value: 'not_started', label: 'Pendiente' }, { value: 'in_progress', label: 'En curso' }, { value: 'completed', label: 'Completado' }, { value: 'cancelled', label: 'Cancelado' }, { value: 'unknown', label: 'Sin evidencia histórica' }, { value: 'mixed', label: 'Estados mixtos' }];
const techniciansForGrant = computed(() => options.value.technicians.filter(user => !options.value.assignments.some(item => Number(item.branch_id) === Number(grantForm.branch_id) && Number(item.user_id) === Number(user.id) && item.is_active)));
const techniciansForWorkOrder = computed(() => options.value.assignments.filter(item => Number(item.branch_id) === Number(assignmentForm.branch_id) && item.is_active && item.user?.is_active && item.user?.role === 'service_technician').map(item => item.user));
const activeAssignments = computed(() => options.value.assignments.filter(item => item.is_active));
const hasFilters = computed(() => Object.values(filters).some(Boolean));
const firstItem = computed(() => total.value ? (page.value - 1) * 25 + 1 : 0);
const lastItem = computed(() => Math.min(page.value * 25, total.value));

function money(value) { return value == null ? '—' : new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'PEN' }).format(Number(value)); }
function date(value) { if (!value) return '—'; const parsed = new Date(value); return Number.isNaN(parsed.getTime()) ? '—' : new Intl.DateTimeFormat('es-PE', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/Lima' }).format(parsed); }
function paymentLabel(status) { return status === 'approved' ? 'Pago completo aprobado' : status === 'refunded' ? 'Pago devuelto' : status === 'refund_pending' ? 'Devolución en revisión' : status === 'rejected' ? 'Pago rechazado' : 'Pendiente de pago'; }
function stateLabel(state) { return ({ not_started: 'Pendiente', in_progress: 'En curso', completed: 'Completado', cancelled: 'Cancelado', unknown: 'Sin evidencia', mixed: 'Estados mixtos' })[state] || 'Sin evidencia'; }
function stateTone(state) { return ({ not_started: 'bg-slate-100 text-slate-700', in_progress: 'bg-blue-100 text-blue-800', completed: 'bg-emerald-100 text-emerald-800', cancelled: 'bg-red-100 text-red-800', unknown: 'bg-amber-100 text-amber-900', mixed: 'bg-violet-100 text-violet-800' })[state] || 'bg-slate-100 text-slate-700'; }
function eventLabel(event) { return event === 'registered_at_checkout' ? 'Registrado en la venta' : event === 'started' ? 'Inicio' : event === 'completed' ? 'Finalización' : event === 'cancelled' ? 'Cancelación del pedido' : event || 'Actualización'; }
function auditLabel(event) { return event === 'created' ? 'Orden creada' : event === 'assigned' ? 'Asignación inicial' : event === 'reassigned' ? 'Reasignación' : event === 'details_updated' ? 'Datos actualizados' : event; }
function statusCounts(counts) { return Object.entries(counts || {}).map(([state, count]) => `${count} ${stateLabel(state).toLowerCase()}`).join(' · ') || 'Sin estados'; }
function canExecute(line) {
    if (!selected.value?.execution_ready || !['not_started', 'in_progress'].includes(line.execution_status)) return false;
    return isAdmin.value || Number(selected.value.technician?.id) === Number(auth.user?.id);
}
function messageFrom(exception) { return exception.response?.data?.message || Object.values(exception.response?.data?.errors || {}).flat().join(' ') || 'No se pudo completar la operación. Inténtalo nuevamente.'; }
function queryParams(target) { return Object.fromEntries(Object.entries({ ...filters, page: target, per_page: 25 }).filter(([, value]) => value !== '' && value !== null && value !== undefined)); }

async function load(target = 1) {
    loading.value = true; error.value = '';
    try { const { data } = await api.get('/service-work-orders', { params: queryParams(target) }); workOrders.value = data.data || []; page.value = Number(data.meta?.current_page) || target; total.value = Number(data.meta?.total) || 0; lastPage.value = Number(data.meta?.last_page) || 1; }
    catch (exception) { error.value = messageFrom(exception); }
    finally { loading.value = false; }
}
async function loadOptions() { if (!isAdmin.value) return; optionsLoading.value = true; try { options.value = await api.get('/service-work-orders/options').then(response => response.data); } catch (exception) { error.value = messageFrom(exception); } finally { optionsLoading.value = false; } }
function clearFilters() { Object.assign(filters, { search: '', branch_id: '', assigned_to: '', status: '', sales_channel: '' }); load(1); }
async function openDetail(id) {
    error.value = '';
    try { selected.value = (await api.get(`/service-work-orders/${id}`)).data.data; Object.assign(assignmentForm, { branch_id: selected.value.branch?.id || '', assigned_to: selected.value.technician?.id || '', reason: '' }); Object.assign(detailsForm, { vehicle_plate: selected.value.vehicle?.plate || '', vehicle_make: selected.value.vehicle?.make || '', vehicle_model: selected.value.vehicle?.model || '', odometer_km: selected.value.vehicle?.odometer_km ?? '', internal_notes: selected.value.internal_notes || '', reason: '' }); }
    catch (exception) { error.value = messageFrom(exception); }
}
function closeDetail() { selected.value = null; }
async function saveAssignment() {
    if (saving.value || !selected.value) return; saving.value = true; error.value = '';
    try { selected.value = (await api.post(`/service-work-orders/${selected.value.id}/assign`, { branch_id: Number(assignmentForm.branch_id), assigned_to: assignmentForm.assigned_to ? Number(assignmentForm.assigned_to) : null, reason: assignmentForm.reason })).data.data; notice.value = 'Sede y responsable actualizados; el cambio quedó auditado.'; await load(page.value); await loadOptions(); }
    catch (exception) { error.value = messageFrom(exception); }
    finally { saving.value = false; }
}
async function saveDetails() {
    if (saving.value || !selected.value) return; saving.value = true; error.value = '';
    try { selected.value = (await api.put(`/service-work-orders/${selected.value.id}/details`, { ...detailsForm, odometer_km: detailsForm.odometer_km === '' ? null : Number(detailsForm.odometer_km) })).data.data; notice.value = 'Datos operativos guardados y auditados.'; await load(page.value); }
    catch (exception) { error.value = messageFrom(exception); }
    finally { saving.value = false; }
}
async function transition(line, action) {
    if (saving.value || !selected.value) return;
    const label = action === 'start' ? 'iniciar este servicio' : 'finalizar este servicio';
    confirm.require({ header: action === 'start' ? 'Iniciar servicio' : 'Finalizar servicio', message: `¿Confirmas que vas a ${label}? Registra la acción física correspondiente.`, icon: 'pi pi-wrench', acceptLabel: action === 'start' ? 'Iniciar' : 'Finalizar', rejectLabel: 'Volver', accept: () => submitTransition(line, action) });
}
async function submitTransition(line, action) {
    saving.value = true; error.value = '';
    try { await api.post(`/service-work-orders/orders/${selected.value.order.id}/lines/${line.id}/${action}`, {}); selected.value = (await api.get(`/service-work-orders/${selected.value.id}`)).data.data; await load(page.value); notice.value = action === 'start' ? 'Inicio registrado en el historial del servicio.' : 'Finalización registrada en el historial del servicio.'; }
    catch (exception) { error.value = messageFrom(exception); }
    finally { saving.value = false; }
}
function grantAssignment() {
    if (saving.value) return; saving.value = true; error.value = '';
    api.post('/service-work-orders/branch-assignments', { branch_id: Number(grantForm.branch_id), user_id: Number(grantForm.user_id), reason: grantForm.reason || null })
        .then(async () => { notice.value = 'Autorización de sede concedida.'; Object.assign(grantForm, { branch_id: '', user_id: '', reason: '' }); await loadOptions(); })
        .catch(exception => { error.value = messageFrom(exception); })
        .finally(() => { saving.value = false; });
}
function revokeAssignment(assignment) {
    confirm.require({ header: 'Revocar autorización', message: `¿Revocas el acceso de ${assignment.user?.name || 'esta cuenta'} a ${assignment.branch?.name || 'esta sede'}? Las órdenes e historial se conservarán.`, icon: 'pi pi-exclamation-triangle', acceptLabel: 'Revocar', rejectLabel: 'Cancelar', acceptClass: 'p-button-danger', accept: () => submitRevoke(assignment) });
}
async function submitRevoke(assignment) {
    const reason = window.prompt('Motivo de revocación'); if (!reason?.trim()) return;
    saving.value = true; error.value = '';
    try { await api.patch(`/service-work-orders/branch-assignments/${assignment.id}/revoke`, { reason: reason.trim() }); notice.value = 'Autorización revocada; se conservó su historial.'; await loadOptions(); await load(page.value); }
    catch (exception) { error.value = messageFrom(exception); }
    finally { saving.value = false; }
}
onMounted(async () => { await Promise.all([load(1), loadOptions()]); });
</script>

<style scoped>
.field-label{display:grid;gap:.35rem;font-size:.875rem;font-weight:700;color:#334155}.field{width:100%;min-height:2.75rem;border:1px solid #cbd5e1;border-radius:.625rem;background:#fff;padding:.625rem .75rem;color:#0f172a}.field:focus-visible,.primary-button:focus-visible,.secondary-button:focus-visible{outline:2px solid #2563eb;outline-offset:2px}.primary-button,.secondary-button{display:inline-flex;min-height:2.65rem;align-items:center;justify-content:center;border-radius:.65rem;padding:.65rem 1rem;font-size:.875rem;font-weight:800}.primary-button{background:#1d4ed8;color:#fff}.primary-button:hover{background:#1e40af}.secondary-button{border:1px solid #cbd5e1;background:#fff;color:#334155}.secondary-button:hover{background:#f8fafc}.primary-button:disabled,.secondary-button:disabled{cursor:not-allowed;opacity:.55}
</style>
