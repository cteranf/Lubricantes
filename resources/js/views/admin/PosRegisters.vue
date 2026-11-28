<template>
    <section class="mx-auto max-w-6xl space-y-6">
        <header><p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Punto de venta</p><h1 class="text-2xl font-black text-slate-900">Cajas y cajeros autorizados</h1><p class="mt-1 text-sm text-slate-600">El rol de administrador no concede acceso de cajero. Asigna cada persona explícitamente.</p></header>
        <p v-if="message" class="rounded-lg bg-blue-50 p-3 text-sm text-blue-900" role="status">{{ message }}</p>
        <p v-if="error" class="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ error }}</p>
        <form class="grid gap-3 rounded-xl border bg-white p-4 shadow-sm sm:grid-cols-4" @submit.prevent="createRegister">
            <h2 class="font-bold sm:col-span-4">Crear caja</h2>
            <label class="text-sm">Almacén activo<select v-model="form.warehouse_id" class="mt-1 w-full rounded-lg border p-2" required><option value="">Seleccionar</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }} · {{ warehouse.branch?.name }}</option></select></label>
            <label class="text-sm">Código<input v-model="form.code" class="mt-1 w-full rounded-lg border p-2" maxlength="64" required></label>
            <label class="text-sm">Nombre<input v-model="form.name" class="mt-1 w-full rounded-lg border p-2" maxlength="120" required></label>
            <button class="self-end rounded-lg bg-blue-700 px-4 py-2 font-bold text-white disabled:opacity-50" :disabled="busy">Crear caja</button>
        </form>
        <article v-for="register in registers" :key="register.id" class="rounded-xl border bg-white p-4 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="text-lg font-bold">{{ register.name }} <span class="text-sm text-slate-500">({{ register.code }})</span></h2><p class="text-sm text-slate-600">{{ register.branch?.name }} · {{ register.warehouse?.name }}</p></div><button class="rounded-lg border px-3 py-2 text-sm font-semibold" :disabled="busy" @click="toggle(register)">{{ register.is_active ? 'Desactivar caja' : 'Activar caja' }}</button></div>
            <div class="mt-4 flex flex-wrap items-end gap-2"><label class="min-w-56 flex-1 text-sm">Asignar cajero activo<select v-model="selectedUsers[register.id]" class="mt-1 w-full rounded-lg border p-2"><option value="">Seleccionar usuario</option><option v-for="user in users" :key="user.id" :value="user.id">{{ user.name }} · {{ user.role_label || user.role }}</option></select></label><button class="rounded-lg bg-slate-900 px-3 py-2 text-sm font-semibold text-white" :disabled="busy || !selectedUsers[register.id]" @click="assign(register)">Asignar</button></div>
            <ul class="mt-3 divide-y"> <li v-for="cashier in register.cashiers" :key="cashier.id" class="flex items-center justify-between py-2 text-sm"><span>{{ cashier.name }} · {{ cashier.role }}</span><button class="text-red-700 underline" :disabled="busy" @click="revoke(register, cashier)">Revocar</button></li><li v-if="!register.cashiers?.length" class="py-2 text-sm text-slate-500">Sin cajeros asignados.</li></ul>
        </article>
        <p v-if="!registers.length" class="rounded-xl bg-white p-6 text-center text-slate-600">No hay cajas configuradas.</p>
    </section>
</template>
<script setup>
import { onMounted, reactive, ref } from 'vue';
import api from '@/api';
const registers = ref([]); const warehouses = ref([]); const users = ref([]); const selectedUsers = reactive({});
const form = reactive({ warehouse_id: '', code: '', name: '' }); const busy = ref(false); const error = ref(''); const message = ref('');
const rows = (response) => response?.data?.data ?? response?.data ?? [];
async function load() {
    error.value = '';
    try {
        const [registerResponse, warehouseResponse, userResponse] = await Promise.all([api.get('/admin/pos/registers'), api.get('/admin/warehouses/options'), api.get('/admin/users', { params: { per_page: 100, active: 1 } })]);
        registers.value = rows(registerResponse); warehouses.value = rows(warehouseResponse);
        const userData = userResponse.data?.data; users.value = (Array.isArray(userData) ? userData : userData?.data || []).filter((user) => user.is_active && user.role !== 'customer');
    } catch (e) { error.value = e.response?.data?.message || 'No se pudo cargar la configuración de cajas.'; }
}
async function run(action, success) { busy.value = true; error.value = ''; message.value = ''; try { await action(); message.value = success; await load(); } catch (e) { error.value = e.response?.data?.message || 'No se pudo guardar el cambio.'; } finally { busy.value = false; } }
function createRegister() { return run(() => api.post('/admin/pos/registers', form), 'Caja creada.'); }
function toggle(register) { return run(() => api.patch(`/admin/pos/registers/${register.id}`, { is_active: !register.is_active }), 'Estado de caja actualizado.'); }
function assign(register) { const userId = selectedUsers[register.id]; return run(() => api.post(`/admin/pos/registers/${register.id}/cashiers/${userId}`), 'Cajero asignado.'); }
function revoke(register, cashier) { return run(() => api.delete(`/admin/pos/registers/${register.id}/cashiers/${cashier.id}`), 'Asignación revocada.'); }
onMounted(load);
</script>
