<template>
    <AppLayout>
        <div class="bg-slate-50 py-8 sm:py-10 lg:py-12">
            <div class="site-container">
                <nav aria-label="Migas de pan" class="mb-5 text-sm text-slate-500">
                    <ol class="flex flex-wrap items-center gap-2">
                        <li><router-link to="/" class="rounded hover:text-blue-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-blue-700">Inicio</router-link></li>
                        <li aria-hidden="true">/</li>
                        <li aria-current="page" class="font-semibold text-slate-700">Servicios</li>
                    </ol>
                </nav>

                <header class="mb-8 max-w-3xl">
                    <p class="eyebrow">Atención para tu vehículo</p>
                    <h1 class="text-4xl font-black tracking-tight text-slate-950 sm:text-5xl">Servicios</h1>
                    <p class="mt-3 text-base leading-relaxed text-slate-600 sm:text-lg">Explora los servicios disponibles, revisa sus detalles y agrégalos al carrito. La ejecución se coordina por separado.</p>
                </header>

                <section class="mb-6 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5" aria-label="Buscar servicios">
                    <form role="search" class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end" @submit.prevent="submitSearch">
                        <div>
                            <label for="service-catalog-search" class="mb-2 block text-sm font-bold text-slate-800">Buscar servicios</label>
                            <input id="service-catalog-search" v-model="searchDraft" type="search" class="search-input" placeholder="Nombre o código del servicio" autocomplete="off">
                        </div>
                        <button type="submit" class="btn-primary min-h-11 justify-center" :disabled="loading">
                            <i class="pi pi-search" aria-hidden="true"></i> Buscar
                        </button>
                    </form>
                </section>

                <p v-if="notice" class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-900" role="status" aria-live="polite">
                    <span><i class="pi pi-check-circle mr-2" aria-hidden="true"></i>{{ notice }}</span>
                    <router-link to="/cart" class="inline-flex min-h-11 items-center rounded-lg px-3 font-bold text-emerald-900 underline underline-offset-4 hover:bg-emerald-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800">Ir al carrito</router-link>
                </p>

                <section class="mb-5 flex min-h-14 flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm" aria-label="Resultados de servicios">
                    <p class="text-sm font-semibold text-slate-700" role="status" aria-live="polite">{{ resultsSummary }}</p>
                    <CatalogPagination :current-page="meta.current_page" :last-page="meta.last_page" @page="setPage" />
                </section>

                <div v-if="loading" class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3" aria-busy="true" aria-label="Cargando servicios">
                    <div v-for="index in 6" :key="index" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                        <Skeleton width="5rem" height="1.5rem" />
                        <Skeleton class="mt-5" width="80%" height="1.75rem" />
                        <Skeleton class="mt-3" width="100%" height="3rem" />
                        <Skeleton class="mt-6" width="55%" height="1.5rem" />
                        <Skeleton class="mt-5" width="100%" height="2.75rem" />
                    </div>
                </div>

                <section v-else-if="loadError" class="state-panel" role="alert">
                    <i class="pi pi-exclamation-circle" aria-hidden="true"></i>
                    <h2>No pudimos cargar los servicios</h2>
                    <p>{{ loadError }}</p>
                    <button type="button" class="btn-primary" @click="loadServices">Reintentar</button>
                </section>

                <section v-else-if="!services.length" class="state-panel" role="status">
                    <i class="pi pi-wrench" aria-hidden="true"></i>
                    <h2>No encontramos servicios</h2>
                    <p>{{ filters.search ? 'Prueba con otro nombre o código.' : 'Por ahora no hay servicios disponibles.' }}</p>
                    <button v-if="filters.search" type="button" class="btn-outline" @click="clearSearch">Limpiar búsqueda</button>
                </section>

                <ul v-else class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3" aria-label="Servicios disponibles">
                    <li v-for="service in services" :key="service.id" class="flex min-w-0 flex-col rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
                        <div class="flex items-center gap-3">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-800" aria-hidden="true"><i class="pi pi-wrench text-lg"></i></span>
                            <div class="min-w-0">
                                <p class="text-xs font-black uppercase tracking-[0.12em] text-blue-800">Servicio · {{ service.code }}</p>
                                <h2 class="mt-1 break-words text-lg font-black leading-6 text-slate-950">{{ service.name }}</h2>
                            </div>
                        </div>

                        <p class="mt-4 min-h-12 whitespace-pre-line break-words text-sm leading-6 text-slate-600">{{ service.description || 'Información descriptiva no disponible.' }}</p>
                        <p v-if="service.estimated_duration_minutes" class="mt-3 inline-flex items-center gap-2 text-sm text-slate-600">
                            <i class="pi pi-clock text-blue-700" aria-hidden="true"></i>
                            <span>Duración estimada: {{ service.estimated_duration_minutes }} min</span>
                        </p>

                        <div class="mt-auto flex flex-wrap items-end justify-between gap-3 border-t border-slate-100 pt-5">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Precio final</p>
                                <p class="mt-1 text-2xl font-black text-slate-950">{{ formatPen(service.price) }}</p>
                            </div>
                            <button type="button" class="btn-primary min-h-11 justify-center" :aria-label="`Agregar ${service.name} al carrito`" @click="addService(service)">
                                <i class="pi pi-shopping-cart" aria-hidden="true"></i> Agregar al carrito
                            </button>
                        </div>
                    </li>
                </ul>

                <section class="mt-5 flex min-h-14 flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm" aria-label="Paginación inferior de servicios">
                    <p class="text-sm font-semibold text-slate-700">{{ resultsSummary }}</p>
                    <CatalogPagination :current-page="meta.current_page" :last-page="meta.last_page" @page="setPage" />
                </section>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppLayout from '@/layouts/AppLayout.vue';
import CatalogPagination from '@/components/CatalogPagination.vue';
import { useCartStore } from '@/stores/cart';
import { formatPen } from '@/utils/productPresentation';
import api from '@/api';

const route = useRoute();
const router = useRouter();
const cartStore = useCartStore();
const services = ref([]);
const searchDraft = ref('');
const loading = ref(true);
const loadError = ref('');
const notice = ref('');
const meta = ref({ current_page: 1, last_page: 1, per_page: 20, total: 0 });
let requestController;
let requestId = 0;

const firstString = value => Array.isArray(value) ? String(value[0] || '') : String(value || '');
const filters = computed(() => ({
    search: firstString(route.query.search).trim(),
    page: Math.max(1, Number.parseInt(firstString(route.query.page), 10) || 1),
}));
const resultsSummary = computed(() => {
    if (loading.value) return 'Buscando servicios…';
    if (loadError.value) return 'Resultados no disponibles';
    const total = meta.value.total;
    if (!total) return '0 servicios';
    const from = (meta.value.current_page - 1) * meta.value.per_page + 1;
    const to = Math.min(total, from + services.value.length - 1);
    return `${from}–${to} de ${total} ${total === 1 ? 'servicio' : 'servicios'}`;
});

const cleanQuery = query => Object.fromEntries(Object.entries(query).filter(([, value]) => value !== undefined && value !== null && String(value).trim() !== ''));

function submitSearch() {
    const search = searchDraft.value.trim();
    notice.value = '';
    router.push({ path: '/services', query: cleanQuery({ search: search || undefined }) });
}

function clearSearch() {
    searchDraft.value = '';
    router.push({ path: '/services' });
}

function setPage(page) {
    if (page < 1 || page > meta.value.last_page || page === meta.value.current_page) return;
    router.push({ path: '/services', query: cleanQuery({ search: filters.value.search || undefined, page: page === 1 ? undefined : String(page) }) });
}

function addService(service) {
    if (!cartStore.addService(service)) return;
    notice.value = `${service.name} se agregó al carrito.`;
}

async function loadServices() {
    requestController?.abort();
    const controller = new AbortController();
    requestController = controller;
    const currentRequest = ++requestId;
    loading.value = true;
    loadError.value = '';
    services.value = [];
    try {
        const response = await api.get('/services', {
            params: cleanQuery({ search: filters.value.search || undefined, page: filters.value.page, per_page: 20 }),
            signal: controller.signal,
        });
        if (currentRequest !== requestId) return;
        const body = response.data;
        if (!Array.isArray(body?.data) || !body?.meta) throw new Error('Invalid service catalog response');
        services.value = body.data;
        meta.value = {
            current_page: Number(body.meta.current_page) || 1,
            last_page: Math.max(1, Number(body.meta.last_page) || 1),
            per_page: Number(body.meta.per_page) || 20,
            total: Math.max(0, Number(body.meta.total) || 0),
        };
        if (filters.value.page > meta.value.last_page && meta.value.total > 0) {
            router.replace({ path: '/services', query: cleanQuery({ search: filters.value.search || undefined, page: String(meta.value.last_page) }) });
        }
    } catch (error) {
        if (error.code === 'ERR_CANCELED' || currentRequest !== requestId) return;
        loadError.value = 'Revisa tu conexión e inténtalo nuevamente.';
    } finally {
        if (currentRequest === requestId) loading.value = false;
    }
}

watch(() => filters.value.search, value => { searchDraft.value = value; }, { immediate: true });
watch(() => `${filters.value.search}|${filters.value.page}`, () => { notice.value = ''; void loadServices(); }, { immediate: true });
onBeforeUnmount(() => { requestId++; requestController?.abort(); });
</script>
