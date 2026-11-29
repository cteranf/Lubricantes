<template>
    <nav v-if="lastPage > 1" class="flex min-w-0 flex-wrap items-center justify-center gap-1.5 sm:gap-2" aria-label="Paginación del catálogo">
        <button type="button" class="pagination-button" :disabled="currentPage <= 1" aria-label="Página anterior" @click="$emit('page', currentPage - 1)">
            <i class="pi pi-chevron-left" aria-hidden="true"></i><span class="hidden sm:inline">Anterior</span>
        </button>
        <div class="hidden items-center gap-1.5 sm:flex">
            <template v-for="item in items" :key="item.key">
                <span v-if="item.type === 'ellipsis'" class="px-1 text-slate-500" aria-hidden="true">…</span>
                <button v-else type="button" class="pagination-page" :class="item.page === currentPage && 'pagination-page-active'" :aria-current="item.page === currentPage ? 'page' : undefined" :aria-label="`Ir a la página ${item.page}`" :disabled="item.page === currentPage" @click="$emit('page', item.page)">{{ item.page }}</button>
            </template>
        </div>
        <span class="min-h-11 px-2 py-2.5 text-sm font-bold text-slate-700 sm:hidden" aria-live="polite">{{ currentPage }} / {{ lastPage }}</span>
        <button type="button" class="pagination-button" :disabled="currentPage >= lastPage" aria-label="Página siguiente" @click="$emit('page', currentPage + 1)">
            <span class="hidden sm:inline">Siguiente</span><i class="pi pi-chevron-right" aria-hidden="true"></i>
        </button>
    </nav>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    currentPage: { type: Number, required: true },
    lastPage: { type: Number, required: true },
});

defineEmits(['page']);

const items = computed(() => {
    const last = Math.max(1, props.lastPage);
    const current = Math.min(Math.max(1, props.currentPage), last);
    if (last <= 5) return Array.from({ length: last }, (_, index) => ({ type: 'page', page: index + 1, key: `page-${index + 1}` }));

    let start = Math.max(2, current - 1);
    let end = Math.min(last - 1, current + 1);
    if (current <= 3) end = 4;
    if (current >= last - 2) start = last - 3;

    const pages = [{ type: 'page', page: 1, key: 'page-1' }];
    if (start > 2) pages.push({ type: 'ellipsis', key: 'ellipsis-start' });
    for (let page = start; page <= end; page += 1) pages.push({ type: 'page', page, key: `page-${page}` });
    if (end < last - 1) pages.push({ type: 'ellipsis', key: 'ellipsis-end' });
    pages.push({ type: 'page', page: last, key: `page-${last}` });

    return pages;
});
</script>

<style scoped>
.pagination-button, .pagination-page { display: inline-flex; min-height: 44px; min-width: 44px; align-items: center; justify-content: center; gap: .4rem; border: 1px solid #cbd5e1; border-radius: .75rem; background: white; padding: .6rem .8rem; color: #334155; font-size: .875rem; font-weight: 800; }
.pagination-button:hover:not(:disabled), .pagination-page:hover:not(:disabled) { border-color: #93c5fd; background: #eff6ff; color: #1d4ed8; }
.pagination-button:focus-visible, .pagination-page:focus-visible { outline: 2px solid #1d4ed8; outline-offset: 2px; }
.pagination-button:disabled, .pagination-page:disabled { cursor: not-allowed; opacity: .55; }
.pagination-page-active { border-color: #1d4ed8; background: #1d4ed8; color: white; }
</style>
