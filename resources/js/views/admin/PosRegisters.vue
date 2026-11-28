<template>
    <AdminLayout>
        <section class="mx-auto max-w-6xl space-y-6">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Punto de venta</p>
                    <h1 class="text-2xl font-black text-slate-900">Cajas y cajeros</h1>
                    <p class="mt-1 max-w-2xl text-sm text-slate-600">Administra las cajas y asignaciones explícitas. Ser administrador no concede acceso de cajero.</p>
                </div>
                <div class="flex w-full flex-wrap gap-2 sm:w-auto">
                    <router-link v-if="canAccessPos" to="/pos" class="inline-flex min-h-11 flex-1 items-center justify-center gap-2 rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 sm:flex-none">
                        <i class="pi pi-shopping-cart" aria-hidden="true"></i> Ir a vender
                    </router-link>
                    <button type="button" class="inline-flex min-h-11 flex-1 items-center justify-center gap-2 rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white hover:bg-blue-800 disabled:cursor-wait disabled:opacity-60 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 sm:flex-none" :disabled="loading || busy" @click="openCreate">
                        <i class="pi pi-plus" aria-hidden="true"></i> Nueva caja
                    </button>
                </div>
            </header>

            <p v-if="message" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900" role="status">{{ message }}</p>
            <p v-if="error" class="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ error }}</p>

            <div v-if="loading" class="rounded-xl border border-slate-200 bg-white p-8 text-center text-sm text-slate-600" role="status">
                <i class="pi pi-spinner pi-spin mr-2" aria-hidden="true"></i> Cargando cajas y asignaciones…
            </div>
            <div v-else-if="!registers.length" class="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center">
                <i class="pi pi-wallet text-3xl text-slate-400" aria-hidden="true"></i>
                <h2 class="mt-3 font-bold text-slate-900">Aún no hay cajas</h2>
                <p class="mt-1 text-sm text-slate-600">Crea una caja para empezar a asignar cajeros.</p>
                <button type="button" class="mt-4 min-h-11 rounded-lg bg-blue-700 px-4 py-2 font-bold text-white" @click="openCreate">Nueva caja</button>
            </div>
            <div v-else class="grid min-w-0 gap-4 lg:grid-cols-2">
                <article v-for="register in registers" :key="register.id" class="min-w-0 rounded-xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="break-words text-lg font-bold text-slate-900">{{ register.name }}</h2>
                                <span class="rounded-full px-2.5 py-1 text-xs font-bold" :class="register.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-700'">{{ register.is_active ? 'Activa' : 'Inactiva' }}</span>
                            </div>
                            <p class="mt-1 text-sm text-slate-600">Código: <span class="font-semibold text-slate-800">{{ register.code }}</span></p>
                        </div>
                        <button type="button" class="min-h-10 rounded-lg border px-3 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700" :class="register.is_active ? 'border-red-200 text-red-700 hover:bg-red-50' : 'border-slate-300 text-slate-700 hover:bg-slate-50'" :disabled="busy" @click="toggle(register)">
                            {{ busyRegisterId === register.id ? 'Procesando…' : register.is_active ? 'Desactivar' : 'Activar' }}
                        </button>
                    </div>

                    <dl class="mt-4 grid gap-3 rounded-lg bg-slate-50 p-3 text-sm sm:grid-cols-2">
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Sede</dt><dd class="mt-1 break-words font-medium text-slate-900">{{ register.branch?.name || 'No disponible' }}</dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Almacén</dt><dd class="mt-1 break-words font-medium text-slate-900">{{ register.warehouse?.name || 'No disponible' }}</dd></div>
                    </dl>

                    <section class="mt-4" :aria-labelledby="`cashiers-title-${register.id}`">
                        <div class="flex items-center justify-between gap-2"><h3 :id="`cashiers-title-${register.id}`" class="text-sm font-bold text-slate-900">Cajeros asignados</h3><span class="text-xs text-slate-500">{{ register.cashiers?.length || 0 }}</span></div>
                        <ul class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-100">
                            <li v-for="cashier in register.cashiers" :key="cashier.id" class="flex min-w-0 items-center justify-between gap-3 p-3 text-sm">
                                <span class="min-w-0 break-words font-medium text-slate-800">{{ cashier.name }} <span class="text-slate-500">· {{ cashier.role }}</span></span>
                                <button type="button" class="min-h-10 shrink-0 rounded-md px-3 text-sm font-semibold text-red-700 hover:bg-red-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-700" :disabled="busy" @click="revoke(register, cashier)">Revocar</button>
                            </li>
                            <li v-if="!register.cashiers?.length" class="p-3 text-sm text-slate-500">Sin cajeros asignados.</li>
                        </ul>
                    </section>

                    <form class="mt-4 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end" @submit.prevent="assign(register)">
                        <label class="min-w-0 text-sm font-semibold text-slate-700">Asignar cajero activo
                            <select v-model="selectedUsers[register.id]" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white p-2.5 font-normal focus:border-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-100" :disabled="busy" :aria-label="`Seleccionar cajero para ${register.name}`">
                                <option value="">Seleccionar usuario</option>
                                <option v-for="user in users" :key="user.id" :value="user.id">{{ user.name }} · {{ user.role_label || user.role }}</option>
                            </select>
                        </label>
                        <button class="min-h-11 rounded-lg bg-slate-900 px-4 py-2 text-sm font-bold text-white hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-50" :disabled="busy || !selectedUsers[register.id]">{{ busyRegisterId === register.id ? 'Guardando…' : 'Asignar cajero' }}</button>
                    </form>
                </article>
            </div>

            <div v-if="modal" class="fixed inset-0 z-[70] flex items-center justify-center overflow-y-auto bg-slate-950/60 p-3 sm:p-6" role="dialog" aria-modal="true" aria-labelledby="pos-register-modal-title" @mousedown.self="closeCreate">
                <form class="my-auto w-full max-w-xl overflow-hidden rounded-2xl bg-white shadow-2xl" @submit.prevent="createRegister">
                    <header class="flex items-start justify-between gap-3 border-b border-slate-100 p-5">
                        <div><p class="text-xs font-bold uppercase tracking-wide text-blue-700">Punto de venta</p><h2 id="pos-register-modal-title" class="mt-1 text-xl font-black text-slate-900">Nueva caja</h2><p class="mt-1 text-sm text-slate-600">Selecciona una sede con almacén activo y define sus datos.</p></div>
                        <button type="button" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700" aria-label="Cerrar" :disabled="busy" @click="closeCreate"><i class="pi pi-times" aria-hidden="true"></i></button>
                    </header>
                    <div class="space-y-4 p-5">
                        <label class="block text-sm font-semibold text-slate-700">Almacén activo
                            <select v-model="form.warehouse_id" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white p-2.5 font-normal focus:border-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-100" required :aria-invalid="Boolean(fieldError('warehouse_id'))" :aria-describedby="fieldError('warehouse_id') ? 'pos-register-warehouse-error' : undefined">
                                <option value="">Seleccionar almacén</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }} · {{ warehouse.branch?.name }}</option>
                            </select>
                            <span v-if="fieldError('warehouse_id')" id="pos-register-warehouse-error" class="mt-1 block text-sm text-red-700">{{ fieldError('warehouse_id') }}</span>
                        </label>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block text-sm font-semibold text-slate-700">Código
                                <input v-model.trim="form.code" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 p-2.5 font-normal focus:border-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-100" maxlength="64" required :aria-invalid="Boolean(fieldError('code'))" :aria-describedby="fieldError('code') ? 'pos-register-code-error' : undefined">
                                <span v-if="fieldError('code')" id="pos-register-code-error" class="mt-1 block text-sm text-red-700">{{ fieldError('code') }}</span>
                            </label>
                            <label class="block text-sm font-semibold text-slate-700">Nombre
                                <input v-model.trim="form.name" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 p-2.5 font-normal focus:border-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-100" maxlength="120" required :aria-invalid="Boolean(fieldError('name'))" :aria-describedby="fieldError('name') ? 'pos-register-name-error' : undefined">
                                <span v-if="fieldError('name')" id="pos-register-name-error" class="mt-1 block text-sm text-red-700">{{ fieldError('name') }}</span>
                            </label>
                        </div>
                        <p v-if="formError" class="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ formError }}</p>
                    </div>
                    <footer class="flex flex-col-reverse gap-2 border-t border-slate-100 bg-slate-50 p-4 sm:flex-row sm:justify-end sm:p-5">
                        <button type="button" class="min-h-11 rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50" :disabled="busy" @click="closeCreate">Cancelar</button>
                        <button class="min-h-11 rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white hover:bg-blue-800 disabled:cursor-wait disabled:opacity-60" :disabled="busy">{{ busy ? 'Creando caja…' : 'Crear caja' }}</button>
                    </footer>
                </form>
            </div>
        </section>
    </AdminLayout>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import AdminLayout from '@/layouts/AdminLayout.vue';
import api from '@/api';
import { useAuthStore } from '@/stores/auth';

const confirm = useConfirm();
const authStore = useAuthStore();
const canAccessPos = computed(() => Boolean(authStore.user?.can_access_pos));
const registers = ref([]); const warehouses = ref([]); const users = ref([]); const selectedUsers = reactive({});
const form = reactive({ warehouse_id: '', code: '', name: '' }); const busy = ref(false); const loading = ref(false); const busyRegisterId = ref(null); const error = ref(''); const message = ref(''); const modal = ref(false); const errors = ref({}); const formError = ref('');
const rows = (response) => response?.data?.data ?? response?.data ?? [];
function fieldError(field) {
    const message = errors.value[field]?.[0] || '';
    if (field === 'code' && /already been taken|unique/i.test(message)) return 'Este código ya está registrado. Usa otro código.';

    return message;
}
function resetForm() { form.warehouse_id = ''; form.code = ''; form.name = ''; errors.value = {}; formError.value = ''; }
function openCreate() { resetForm(); modal.value = true; }
function closeCreate() { if (busy.value) return; modal.value = false; resetForm(); }
async function load() {
    loading.value = true; error.value = '';
    try {
        const [registerResponse, warehouseResponse, userResponse] = await Promise.all([api.get('/admin/pos/registers'), api.get('/admin/warehouses/options'), api.get('/admin/users', { params: { per_page: 100, active: 1 } })]);
        registers.value = rows(registerResponse); warehouses.value = rows(warehouseResponse);
        const userData = userResponse.data?.data; users.value = (Array.isArray(userData) ? userData : userData?.data || []).filter((user) => user.is_active && user.role !== 'customer');
    } catch (e) { error.value = e.response?.data?.message || 'No se pudo cargar la configuración de cajas.'; }
    finally { loading.value = false; }
}
async function run(action, success, registerId = null) { if (busy.value) return; busy.value = true; busyRegisterId.value = registerId; error.value = ''; message.value = ''; try { await action(); message.value = success; await load(); } catch (e) { error.value = e.response?.data?.message || 'No se pudo guardar el cambio.'; } finally { busy.value = false; busyRegisterId.value = null; } }
async function createRegister() {
    if (busy.value) return;
    busy.value = true; errors.value = {}; formError.value = ''; error.value = ''; message.value = '';
    try { await api.post('/admin/pos/registers', { ...form }); modal.value = false; resetForm(); message.value = 'Caja creada correctamente.'; await load(); }
    catch (e) {
        if (e.response?.status === 422) { errors.value = e.response.data?.errors || {}; formError.value = 'Corrige los campos indicados antes de continuar.'; }
        else error.value = e.response?.data?.message || 'No se pudo crear la caja.';
    } finally { busy.value = false; }
}
function toggle(register) {
    const activate = !register.is_active;
    const save = () => run(() => api.patch(`/admin/pos/registers/${register.id}`, { is_active: activate }), activate ? 'Caja activada.' : 'Caja desactivada.', register.id);
    if (activate) return save();
    confirm.require({ header: 'Desactivar caja', message: `¿Deseas desactivar “${register.name}”?`, icon: 'pi pi-exclamation-triangle', acceptLabel: 'Desactivar caja', rejectLabel: 'Cancelar', acceptClass: 'p-button-danger', accept: save });
}
function assign(register) { const userId = selectedUsers[register.id]; if (!userId) return; return run(() => api.post(`/admin/pos/registers/${register.id}/cashiers/${userId}`), 'Cajero asignado.', register.id); }
function revoke(register, cashier) {
    confirm.require({ header: 'Revocar asignación', message: `¿Revocar el acceso de ${cashier.name} a “${register.name}”?`, icon: 'pi pi-exclamation-triangle', acceptLabel: 'Revocar', rejectLabel: 'Cancelar', acceptClass: 'p-button-danger', accept: () => run(() => api.delete(`/admin/pos/registers/${register.id}/cashiers/${cashier.id}`), 'Asignación revocada.', register.id) });
}
onMounted(load);
</script>
