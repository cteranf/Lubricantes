<template>
  <AdminLayout>
    <main class="mx-auto w-full min-w-0 max-w-7xl space-y-6" aria-labelledby="billing-title">
      <header class="rounded-2xl bg-slate-900 p-4 text-white shadow-sm sm:p-5">
        <p class="text-xs font-bold uppercase tracking-[.16em] text-blue-300">VENTAS</p>
        <h1 id="billing-title" class="mt-1 text-2xl font-black">Facturación</h1>
        <p class="mt-1 text-sm text-slate-300">Consulta documentos, solicitudes y resúmenes desde sus registros históricos.</p>
      </header>
      <p v-if="receiptLocalOnly" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm font-semibold text-amber-950" role="status">QA local-only: generación y resúmenes simulados sin transmisión ni aceptación SUNAT. Los documentos de prueba no tienen validez tributaria.</p>
      <nav class="grid min-w-0 grid-cols-1 gap-1 border-b border-slate-200 sm:grid-cols-3" aria-label="Secciones de facturación">
        <button v-for="tab in billingTabs" :key="tab.value" type="button" class="min-w-0 rounded-t-lg px-3 py-3 text-center text-sm font-bold focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-600" :class="activeTab === tab.value ? 'border-b-2 border-blue-700 bg-white text-blue-800' : 'text-slate-600 hover:bg-slate-50'" :aria-current="activeTab === tab.value ? 'page' : undefined" @click="selectTab(tab.value)">{{ tab.label }}</button>
      </nav>
      <details class="rounded-xl border border-slate-200 bg-white p-3 text-sm text-slate-700"><summary class="cursor-pointer font-semibold">Alcance técnico y comunicación</summary><p class="mt-2">Las boletas se generan y firman individualmente. Los resúmenes LOCAL-SIM son simulaciones y nunca acreditan aceptación SUNAT. El transporte Beta requiere habilitación explícita y una respuesta documental validada. Las solicitudes del cliente no son documentos emitidos.</p></details>

      <section v-if="activeTab === 'documents'" class="space-y-4" aria-label="Comprobantes electrónicos">
        <form class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Filtros de comprobantes" @submit.prevent="loadDocuments(1)">
          <label class="text-sm font-semibold">Buscar<input v-model.trim="documentFilters.search" class="field mt-1" placeholder="Serie, número, cliente o pedido"></label>
          <label class="text-sm font-semibold">Tipo<select v-model="documentFilters.document_type" class="field mt-1"><option value="">Todos</option><option value="boleta">Boleta</option><option value="factura">Factura</option></select></label>
          <label class="text-sm font-semibold">Estado<select v-model="documentFilters.status" class="field mt-1"><option value="">Todos</option><option v-for="state in documentStates" :key="state.value" :value="state.value">{{ state.label }}</option></select></label>
          <label class="text-sm font-semibold">Ambiente<select v-model="documentFilters.environment" class="field mt-1"><option value="">Todos</option><option value="testing">Pruebas</option><option value="production">Producción histórica</option><option value="unspecified">No especificado</option></select></label>
          <label class="text-sm font-semibold">Contexto<select v-model="documentFilters.context" class="field mt-1"><option value="">Todos</option><option value="synthetic_qa">Sintético QA</option><option value="unspecified">No especificado</option></select></label>
          <label class="text-sm font-semibold">Desde<input v-model="documentFilters.date_from" type="date" class="field mt-1"></label>
          <label class="text-sm font-semibold">Hasta<input v-model="documentFilters.date_to" type="date" class="field mt-1"></label>
          <div class="flex flex-wrap items-end gap-2"><Button type="submit" label="Aplicar" :disabled="documentsLoading" /><Button type="button" label="Limpiar" severity="secondary" outlined :disabled="documentsLoading" @click="clearDocuments" /></div>
        </form>
        <p v-if="documentsError" class="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ documentsError }}</p>
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white" aria-label="Listado de comprobantes">
          <p v-if="documentsLoading" class="p-8 text-center" role="status">Cargando comprobantes…</p>
          <p v-else-if="!documents.length" class="p-8 text-center text-slate-600">No hay comprobantes para estos filtros.</p>
          <div v-else class="max-w-full overflow-x-auto" tabindex="0" aria-label="Tabla de comprobantes; desplázate dentro de la tabla para ver más columnas">
            <table class="w-full min-w-[1050px] text-left text-sm">
              <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="p-3">Fecha</th><th class="p-3">Tipo</th><th class="p-3">Serie / número</th><th class="p-3">Cliente y receptor</th><th class="p-3">Pedido</th><th class="p-3 text-right">Total histórico</th><th class="p-3">Estado documental</th><th class="p-3">Resultado de comunicación</th><th class="p-3">Acciones</th></tr></thead>
              <tbody><tr v-for="item in documents" :key="item.id" class="border-t">
                <td class="p-3">{{ formatDate(item.confirmed_at || item.prepared_at) }}<small class="block text-slate-500">{{ item.confirmed_at ? 'Generado' : 'Preparado' }}</small></td>
                <td class="p-3">{{ receiptLabel(item.document_type) }}</td>
                <td class="whitespace-nowrap p-3 font-semibold">{{ item.series && item.document_number ? `${item.series}-${String(item.document_number).padStart(8, '0')}` : 'Borrador · No emitido' }}</td>
                <td class="p-3">{{ item.customer_name }}<small class="block text-slate-500">Receptor: {{ item.recipient_name }}</small></td>
                <td class="whitespace-nowrap p-3">{{ item.order_number }}</td>
                <td class="p-3 text-right">{{ item.currency || 'PEN' }} {{ item.total == null ? 'No disponible' : money(item.total) }}</td>
                <td class="p-3"><Tag :severity="statusSeverity(item.status)" :value="item.status_label" /></td>
                <td class="p-3">{{ resultCodeLabel(item.result_code) }}<small class="block text-slate-500">{{ environmentLabel(item.environment) }} · {{ contextLabel(item.context) }}</small></td>
                <td class="p-3"><div class="flex flex-wrap gap-2"><Button label="Ver detalle" size="small" outlined @click="openDocumentFromList(item)" /><Button v-if="item.summary_id" label="Ver resumen" size="small" severity="secondary" outlined @click="openLinkedSummary(item.summary_id)" /></div></td>
              </tr></tbody>
            </table>
          </div>
          <footer v-if="documentPagination.total" class="flex flex-wrap items-center justify-between gap-3 border-t p-3 text-sm"><span>{{ documentPagination.from }}–{{ documentPagination.to }} de {{ documentPagination.total }}</span><div class="flex gap-2"><Button label="Anterior" size="small" outlined :disabled="documentsLoading || documentPagination.current_page <= 1" @click="loadDocuments(documentPagination.current_page - 1)" /><Button label="Siguiente" size="small" outlined :disabled="documentsLoading || documentPagination.current_page >= documentPagination.last_page" @click="loadDocuments(documentPagination.current_page + 1)" /></div></footer>
        </section>
      </section>

      <section v-if="activeTab === 'summaries'" class="space-y-4 rounded-2xl border border-amber-300 bg-amber-50 p-4 shadow-sm sm:p-5" aria-labelledby="receipt-summary-title">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div><p class="text-xs font-bold uppercase tracking-wide text-amber-800">BOLETAS · QA</p><h2 id="receipt-summary-title" class="mt-1 text-xl font-black text-slate-900">Resúmenes diarios</h2><p class="mt-1 max-w-3xl text-sm text-slate-700">Consulta el historial o prepara un resumen con boletas ya firmadas y numeradas. {{ receiptCommunicationMode === 'sunat_beta' ? 'Una respuesta HTTP o un ticket no significan aceptación.' : 'La simulación local no representa aceptación SUNAT.' }}</p></div>
          <div class="flex flex-wrap gap-2"><Button label="Preparar resumen" icon="pi pi-plus" size="small" :disabled="summaryBusy" @click="showSummarySelection = !showSummarySelection; refreshReceiptSummaries()" /><Button label="Actualizar" icon="pi pi-refresh" severity="secondary" outlined size="small" :disabled="summaryBusy" @click="refreshReceiptSummaries()" /></div>
        </div>
        <p v-if="summaryError" class="rounded-lg border border-red-200 bg-white p-3 text-sm text-red-800" role="alert">{{ summaryError }}</p>
        <div v-if="showSummarySelection" class="space-y-3 rounded-xl border border-amber-200 bg-white p-3" aria-label="Selección de boletas para resumen">
        <p v-if="summarySetupReasons.length" class="rounded-lg border border-amber-200 bg-white p-3 text-sm text-amber-900" role="status"><b>Preparación no disponible:</b> {{ summarySetupReasons.map(blockingReasonLabel).join(' · ') }}</p>
        <div v-if="eligibleReceipts.length" class="overflow-x-auto rounded-xl border border-amber-200 bg-white">
          <table class="w-full min-w-[700px] text-left text-sm"><thead class="bg-white text-xs uppercase text-slate-500"><tr><th class="p-3">Seleccionar</th><th class="p-3">Pedido</th><th class="p-3">Documento firmado</th><th class="p-3 text-right">Total histórico</th><th class="p-3">Generado</th></tr></thead>
            <tbody><tr v-for="receipt in eligibleReceipts" :key="receipt.id" class="border-t border-slate-100"><td class="p-3"><input v-model="selectedReceiptIds" type="checkbox" :value="receipt.id" :aria-label="`Incluir boleta ${receipt.series}-${receipt.document_number} de ${receipt.order_number}`" :disabled="summaryBusy || !receipt.eligible || selectedReceiptIds.length >= 500 && !selectedReceiptIds.includes(receipt.id)" class="h-5 w-5 accent-blue-700" /></td><td class="p-3 font-semibold">{{ receipt.order_number }}<small v-if="receipt.synthetic_tax_profile_context_label" class="block font-normal text-amber-800">{{ receipt.synthetic_tax_profile_context_label }} · solo LOCAL-SIM</small><small v-if="!receipt.eligible" class="block font-normal text-amber-800">{{ (receipt.blocking_reasons || []).map(blockingReasonLabel).join(' · ') }}</small></td><td class="whitespace-nowrap p-3">{{ receipt.series }}-{{ String(receipt.document_number).padStart(8, '0') }} · v{{ receipt.version }}</td><td class="p-3 text-right">S/ {{ money(receipt.total) }}</td><td class="p-3">{{ formatDate(receipt.prepared_at) }}</td></tr></tbody>
          </table>
        </div>
        <p v-else class="rounded-xl border border-amber-200 bg-white p-4 text-sm text-slate-700" role="status">{{ summaryLoading ? 'Buscando boletas firmadas…' : 'No hay boletas firmadas disponibles para seleccionar.' }}</p>
        <div class="flex flex-wrap items-center justify-between gap-3"><p class="text-sm text-slate-700">Seleccionadas: {{ selectedReceiptIds.length }} / 500</p><Button :label="receiptCommunicationMode === 'sunat_beta' ? 'Confirmar para envío Beta' : 'Incluir en resumen simulado'" icon="pi pi-file-edit" :disabled="summaryBusy || !electronicEnabled || !summarySetupAvailable || selectedReceiptIds.length === 0" @click="confirmReceiptSummary" /></div>
        <p v-if="!electronicEnabled" class="text-sm text-amber-900" role="status">El módulo está deshabilitado. Puedes consultar resúmenes existentes, pero no preparar uno nuevo.</p>
        </div>
        <div class="space-y-4">
          <section class="overflow-hidden rounded-xl border border-amber-200 bg-white" aria-label="Historial de resúmenes diarios">
            <p v-if="summaryLoading" class="p-6 text-center" role="status">Cargando resúmenes…</p>
            <p v-else-if="!receiptSummaries.length" class="p-6 text-center text-slate-600">No hay resúmenes disponibles.</p>
            <div v-else class="overflow-x-auto"><table class="w-full min-w-[950px] text-left text-sm"><thead class="bg-amber-50 text-xs uppercase text-slate-600"><tr><th class="p-3">Identificador</th><th class="p-3">Fecha</th><th class="p-3">Boletas</th><th class="p-3 text-right">Total histórico</th><th class="p-3">Modo y contexto</th><th class="p-3">Estado documental</th><th class="p-3">Comunicación</th><th class="p-3">Acción</th></tr></thead><tbody><tr v-for="summary in receiptSummaries" :key="summary.id" class="border-t"><td class="whitespace-nowrap p-3 font-semibold">{{ summary.document_id }}</td><td class="p-3">{{ formatDate(summary.confirmed_at) }}</td><td class="p-3">{{ summary.document_count }}</td><td class="p-3 text-right">S/ {{ money(summary.total) }}</td><td class="p-3">{{ communicationModeLabel(summary.communication_mode) }}<small v-if="summary.synthetic_tax_profile_context_label" class="block text-amber-800">{{ summary.synthetic_tax_profile_context_label }}</small></td><td class="p-3">{{ summary.status_label }}</td><td class="p-3">{{ communicationLabel(summary.communication_status, summary.communication_mode) }}</td><td class="p-3"><Button label="Ver detalle" size="small" outlined :disabled="summaryBusy" @click="openReceiptSummary(summary.id)" /></td></tr></tbody></table></div>
            <footer v-if="summaryPagination.total" class="flex flex-wrap items-center justify-between gap-3 border-t p-3 text-sm"><span>{{ summaryPagination.from }}–{{ summaryPagination.to }} de {{ summaryPagination.total }}</span><div class="flex gap-2"><Button label="Anterior" size="small" outlined :disabled="summaryLoading || summaryPagination.current_page <= 1" @click="refreshReceiptSummaries(summaryPagination.current_page - 1)" /><Button label="Siguiente" size="small" outlined :disabled="summaryLoading || summaryPagination.current_page >= summaryPagination.last_page" @click="refreshReceiptSummaries(summaryPagination.current_page + 1)" /></div></footer>
          </section>
          <section v-if="selectedReceiptSummary" class="space-y-3 rounded-xl border border-amber-200 bg-white p-3" aria-label="Detalle del resumen diario"><div><h3 class="truncate font-bold" :title="selectedReceiptSummary.document_id">{{ selectedReceiptSummary.document_id }}</h3><p class="text-sm text-slate-600">Estado documental: {{ selectedReceiptSummary.status_label }}</p><p v-if="selectedReceiptSummary.synthetic_tax_profile_context_label" class="mt-2 rounded border border-amber-300 bg-amber-50 p-2 text-sm font-semibold text-amber-950" role="status">{{ selectedReceiptSummary.synthetic_tax_profile_context_label }} · resumen exclusivamente LOCAL-SIM; no se transmite ni se consulta SUNAT.</p></div><dl class="grid gap-2 rounded bg-amber-50 p-3 text-sm sm:grid-cols-2"><div><dt class="font-semibold">Estado de comunicación</dt><dd>{{ communicationLabel(selectedReceiptSummary.communication_status, selectedReceiptSummary.communication_mode) }}</dd></div><div><dt class="font-semibold">Ticket externo SUNAT Beta</dt><dd class="truncate" :title="selectedReceiptSummary.external_ticket || undefined">{{ selectedReceiptSummary.external_ticket || 'No hay ticket externo persistido' }}</dd></div></dl><p v-if="selectedReceiptSummary.local_simulation_id" class="max-w-full truncate rounded bg-slate-50 p-2 font-mono text-xs" :title="selectedReceiptSummary.local_simulation_id">Identificador LOCAL-SIM (solo local): {{ selectedReceiptSummary.local_simulation_id }}</p><p v-if="selectedReceiptSummary.result_message" class="text-sm" role="status">{{ displayResultMessage(selectedReceiptSummary.result_message) }}</p><ul class="divide-y rounded border"><li v-for="item in selectedReceiptSummary.items || []" :key="item.line_number" class="flex justify-between gap-2 p-2 text-sm"><span>Línea {{ item.line_number }} · {{ item.document?.order_number }} · {{ item.document?.series }}-{{ String(item.document?.document_number || '').padStart(8, '0') }}</span><span>{{ summaryItemLabel(item.result_status) }}</span></li></ul><div class="flex flex-wrap gap-2"><Button v-if="canQueryReceiptSummary" :label="selectedReceiptSummary.communication_mode === 'sunat_beta' ? 'Consultar ticket Beta' : 'Consultar estado simulado'" icon="pi pi-refresh" size="small" severity="secondary" outlined :disabled="summaryBusy || !electronicEnabled" @click="queryReceiptSummary" /><Button v-if="selectedReceiptSummary.files?.xml" :label="selectedReceiptSummary.simulated ? 'XML simulado' : 'XML de prueba'" icon="pi pi-download" size="small" severity="secondary" outlined :disabled="summaryBusy" @click="downloadReceiptSummary('xml')" /><Button v-if="selectedReceiptSummary.files?.archive" :label="selectedReceiptSummary.simulated ? 'ZIP simulado' : 'ZIP de prueba'" icon="pi pi-download" size="small" severity="secondary" outlined :disabled="summaryBusy" @click="downloadReceiptSummary('archive')" /><Button v-if="selectedReceiptSummary.files?.cdr" label="CDR SUNAT Beta" icon="pi pi-download" size="small" severity="secondary" outlined :disabled="summaryBusy" @click="downloadReceiptSummary('cdr')" /></div><p v-if="selectedReceiptSummary.simulated" class="text-xs text-slate-500">No hay CDR auténtica en este modo simulado; no se fabrica ningún resultado descargable.</p><p v-else class="text-xs text-amber-800">Ambiente de pruebas SUNAT Beta. Ticket y HTTP 200 no equivalen a aceptación; el resultado documental se muestra solo tras validar una CDR correspondiente.</p><ol v-if="selectedReceiptSummary.history?.length" class="space-y-1 border-t pt-3 text-xs text-slate-600" aria-label="Historial del resumen"><li v-for="(event, index) in selectedReceiptSummary.history" :key="index">{{ summaryEventLabel(event.event_type) }} · {{ formatDate(event.created_at) }}</li></ol></section>
        </div>
      </section>

      <section v-if="activeTab === 'requests'" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" aria-label="Filtros de solicitudes pendientes">
        <form class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6" @submit.prevent="load(1)">
          <label class="text-sm font-semibold text-slate-700 lg:col-span-2">
            Número de pedido o cliente
            <input v-model.trim="filters.search" class="field mt-1" placeholder="Número o nombre" />
          </label>
          <label class="text-sm font-semibold text-slate-700">
            Tipo solicitado
            <select v-model="filters.receipt_type" class="field mt-1"><option value="">Todos</option><option value="boleta">Boleta</option><option value="factura">Factura</option></select>
          </label>
          <label class="text-sm font-semibold text-slate-700">Desde<input v-model="filters.date_from" type="date" class="field mt-1" /></label>
          <label class="text-sm font-semibold text-slate-700">Hasta<input v-model="filters.date_to" type="date" class="field mt-1" /></label>
          <label class="flex items-end gap-2 pb-2 text-sm font-semibold text-slate-700"><input v-model="filters.missing_data" type="checkbox" class="h-4 w-4 accent-blue-700" />Datos faltantes</label>
          <div class="flex gap-2 sm:col-span-2 lg:col-span-6">
            <Button type="submit" label="Aplicar filtros" icon="pi pi-filter" :disabled="loading" />
            <Button type="button" label="Limpiar" severity="secondary" outlined :disabled="loading" @click="clear" />
          </div>
        </form>
      </section>

      <p v-if="activeTab === 'requests' && error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">{{ error }}</p>
      <section v-if="activeTab === 'requests'" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="Solicitudes pendientes de facturación">
        <p class="border-b p-4 text-sm text-slate-600">«Datos registrados» describe la solicitud guardada del cliente. Los bloqueos de generación se consultan en el borrador.</p>
        <div v-if="loading" class="p-10 text-center text-slate-600" role="status"><i class="pi pi-spin pi-spinner mr-2" aria-hidden="true"></i>Cargando pedidos…</div>
        <div v-else-if="!rows.length" class="p-10 text-center text-slate-600"><i class="pi pi-file text-3xl text-slate-300" aria-hidden="true"></i><p class="mt-2 font-semibold">No hay pedidos para estos filtros</p><p class="mt-1 text-sm">Prueba otro rango de fechas o tipo de comprobante.</p></div>
        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[1050px] text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr>
              <th class="p-4">Pedido / fecha</th><th class="p-4">Cliente</th><th class="p-4">Solicitud del cliente</th><th class="p-4">Receptor</th><th class="p-4 text-right">Total</th><th class="p-4">Pago</th><th class="p-4">Documento electrónico</th><th class="p-4">Datos de solicitud</th><th class="p-4"></th>
            </tr></thead>
            <tbody>
              <tr v-for="row in rows" :key="row.id" class="border-t border-slate-100 hover:bg-slate-50">
                <td class="p-4"><b>{{ row.order_number }}</b><span class="mt-1 block text-xs text-slate-500">{{ formatDate(row.created_at) }}</span></td>
                <td class="p-4">{{ row.customer_name }}</td>
                <td class="p-4"><Tag :severity="row.requested_receipt_type ? 'info' : 'secondary'" :value="row.requested_receipt_type ? receiptLabel(row.requested_receipt_type) : 'Sin solicitud'" /><small v-if="row.requested_receipt_type" class="mt-1 block text-slate-500">Solicitud del cliente · revisar estado del documento</small></td>
                <td class="p-4"><span>{{ row.requested_recipient_name || 'No registrado' }}</span><small v-if="row.requested_identity_number" class="block text-slate-500">{{ row.requested_identity_type }} · {{ row.requested_identity_number }}</small></td>
                <td class="p-4 text-right font-semibold">S/ {{ money(row.total) }}</td>
                <td class="p-4">{{ paymentLabel(row.payment_status) }}</td>
                <td class="p-4"><template v-if="row.electronic_documents?.length"><div v-for="document in row.electronic_documents" :key="document.id" class="mb-1 last:mb-0"><Tag :severity="statusSeverity(document.status)" :value="document.status_label" /><small class="mt-1 block text-slate-500">{{ receiptLabel(document.document_type) }} · v{{ document.version }}</small></div></template><span v-else class="text-slate-500">Aún no preparado</span></td>
                <td class="p-4"><Tag :severity="row.receipt_data_missing ? 'warn' : 'success'" :value="row.receipt_data_missing ? 'Datos pendientes' : 'Datos registrados'" /></td>
                <td class="p-4 text-right"><Button label="Consultar pedido" icon="pi pi-eye" size="small" outlined @click="openDetail(row)" /></td>
              </tr>
            </tbody>
          </table>
        </div>
        <footer v-if="pagination.total" class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 p-4 text-sm">
          <span>Mostrando {{ pagination.from }}–{{ pagination.to }} de {{ pagination.total }}</span>
          <div class="flex gap-2"><Button label="Anterior" severity="secondary" outlined size="small" :disabled="loading || pagination.current_page <= 1" @click="load(pagination.current_page - 1)" /><Button label="Siguiente" severity="secondary" outlined size="small" :disabled="loading || pagination.current_page >= pagination.last_page" @click="load(pagination.current_page + 1)" /></div>
        </footer>
      </section>

      <div v-if="detailOpen" class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/60 p-3" role="presentation" @click.self="closeDetail" @keydown.esc="closeDetail">
        <section class="max-h-[92vh] w-full min-w-0 max-w-4xl overflow-x-hidden overflow-y-auto rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="detail-title">
          <header class="sticky top-0 z-10 flex items-start justify-between gap-3 border-b bg-white p-5">
            <div><p class="text-xs font-bold uppercase tracking-wide text-blue-700">Pedido y documentos</p><h2 id="detail-title" class="mt-1 text-2xl font-black">{{ detail?.order_number || 'Pedido' }}</h2></div>
            <Button icon="pi pi-times" severity="secondary" text aria-label="Cerrar detalle" @click="closeDetail" />
          </header>
          <div v-if="detailLoading" class="p-8 text-center" role="status">Cargando detalle…</div>
          <p v-else-if="detailError && !detail" class="m-5 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">{{ detailError }}</p>
          <div v-else-if="detail" class="min-w-0 space-y-5 p-4 sm:p-5">
            <p class="rounded-lg bg-blue-50 p-3 text-sm text-blue-900">{{ detail.receipt_status === 'requested_not_issued' ? 'Solicitud del cliente registrada. Revisa abajo el estado de los documentos electrónicos.' : 'Este pedido no tiene una solicitud de comprobante registrada.' }}</p>
            <p v-if="detail.requested_receipt_type === 'boleta'" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">La boleta se genera, firma y valida individualmente en QA local antes de numerarse. Luego puede incluirse en un resumen diario simulado; no hay comunicación real con SUNAT.</p>
            <div class="flex flex-wrap items-center gap-2 text-sm"><span class="font-semibold">Datos de la solicitud:</span><Tag :severity="detail.receipt_data_missing ? 'warn' : 'success'" :value="detail.receipt_data_missing ? 'Datos pendientes' : 'Datos registrados'" /><span class="text-slate-600">Los bloqueos de generación se muestran en cada borrador según el backend.</span></div>
            <dl class="grid gap-3 sm:grid-cols-2">
              <div><dt class="label">Cliente</dt><dd>{{ detail.customer_name }}</dd></div><div><dt class="label">Fecha del pedido</dt><dd>{{ formatDate(detail.created_at) }}</dd></div>
              <div><dt class="label">Solicitud del cliente</dt><dd>{{ receiptLabel(detail.requested_receipt_type) }} <span v-if="detail.requested_receipt_type" class="text-slate-500">· solicitud registrada</span></dd></div><div><dt class="label">Estado de pago</dt><dd>{{ paymentLabel(detail.payment_status) }}</dd></div>
              <div><dt class="label">Receptor solicitado</dt><dd>{{ detail.requested_recipient_name || 'No registrado' }}</dd></div><div><dt class="label">Documento del receptor</dt><dd>{{ detail.requested_identity_type && detail.requested_identity_number ? `${detail.requested_identity_type} · ${detail.requested_identity_number}` : 'No registrado' }}</dd></div>
              <div><dt class="label">Correo</dt><dd>{{ detail.requested_receipt_email || 'No registrado' }}</dd></div><div><dt class="label">Dirección de facturación</dt><dd>{{ detail.requested_billing_address || 'No registrada' }}</dd></div>
              <div><dt class="label">Total del pedido</dt><dd class="font-bold">S/ {{ money(detail.total) }}</dd></div>
            </dl>
            <section aria-label="Productos del pedido"><h3 class="mb-2 font-bold">Productos del pedido</h3><ul class="divide-y rounded-lg border"><li v-for="(item, index) in detail.items || []" :key="index" class="flex justify-between gap-3 p-3 text-sm"><span>{{ item.quantity }} × {{ item.product_name }}</span><span>S/ {{ money(item.subtotal) }}</span></li></ul></section>
            <CommercialOrderDocuments :order-id="detail.id" scope="billing" />

            <section class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/50 p-4" aria-labelledby="documents-title">
              <div class="flex flex-wrap items-center justify-between gap-2"><div><h3 id="documents-title" class="font-bold">Documentos electrónicos</h3><p class="text-sm text-slate-600">La solicitud del pedido no es un documento emitido.</p></div><Button label="Preparar borrador" icon="pi pi-file-edit" size="small" :disabled="documentBusy || !electronicEnabled || !detail.requested_receipt_type" @click="confirmPrepareDraft" /></div>
              <p v-if="!electronicEnabled" class="text-sm text-amber-800" role="status">Módulo no habilitado. Puedes consultar la solicitud y los documentos históricos; no se permiten nuevas preparaciones ni modificaciones.</p>
              <p v-else-if="!detail.requested_receipt_type" class="text-sm text-slate-700" role="status">Este pedido no tiene solicitud de boleta o factura registrada.</p>
              <p v-if="documentError" class="text-sm text-red-700" role="alert">{{ documentError }}</p>
              <Button v-if="versionConflict && draft" label="Cargar versión vigente y conservar mis cambios" icon="pi pi-refresh" size="small" severity="secondary" outlined :disabled="documentBusy" @click="loadCurrentDraft" />
              <div v-if="detail.electronic_documents?.length" class="space-y-2" aria-label="Documentos del pedido">
                <button v-for="document in detail.electronic_documents" :key="document.id" type="button" class="flex w-full items-center justify-between gap-3 rounded-lg border bg-white p-3 text-left hover:border-blue-400 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700" :disabled="documentBusy" @click="openDraft(document.id)">
                  <span><b>{{ receiptLabel(document.document_type) }}</b><small class="block text-slate-500">{{ document.status_label }} · versión {{ document.version }}</small></span><i class="pi pi-chevron-right" aria-hidden="true"></i>
                </button>
              </div>
              <p v-else class="text-sm text-slate-600">Todavía no se ha preparado un documento electrónico para esta solicitud.</p>

              <div v-if="draft" class="space-y-4 rounded-lg border bg-white p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                  <div class="min-w-0"><p class="text-xs font-bold uppercase text-slate-500">Documento electrónico · {{ receiptLabel(draft.document_type) }}</p><h4 class="mt-1 font-bold">Estado documental: {{ draft.status_label }}</h4><p class="text-sm text-slate-600">{{ taxCalculationLabel(draft.tax_calculation_status) }}</p><p v-if="draft.draft_reference && !draft.document_number" class="mt-1 truncate text-xs text-slate-500" :title="draft.draft_reference">Referencia del borrador: <span class="font-mono">{{ draft.draft_reference }}</span></p></div>
                  <div class="flex flex-wrap items-center gap-2"><Tag :value="draft.status_label" :severity="statusSeverity(draft.status)" /></div>
                </div>
                <p v-if="draft.series && draft.document_number" class="rounded bg-blue-50 p-3 text-sm font-semibold text-blue-950">Numeración de prueba: <span class="whitespace-nowrap">{{ draft.series }}-{{ String(draft.document_number).padStart(8, '0') }}</span></p>
                <Button v-if="draft.receipt_summary_id" label="Abrir resumen asociado" size="small" severity="secondary" outlined @click="openLinkedSummary(draft.receipt_summary_id)" />
                <div v-if="draft.result_code || draft.result_message" class="rounded bg-slate-50 p-3 text-sm text-slate-800" role="status"><b>Resultado de comunicación:</b> {{ resultCodeLabel(draft.result_code) }}<p v-if="draft.result_message" class="mt-1">{{ displayResultMessage(draft.result_message) }}</p></div>
                <section v-if="draft.files?.pdf && draft.files?.xml" class="space-y-3 rounded border border-cyan-200 bg-cyan-50 p-3">
                  <h5 class="font-bold">Correo de comprobante de prueba</h5>
                  <p class="text-sm">Solo QA local. Incluye el PDF de prueba y el XML individual; no incluye CDR ni resumen diario.</p>
                  <p v-if="!qaEmailEnabled" class="text-sm text-amber-900" role="status">Envío deshabilitado o sin configuración QA.</p>
                  <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="requestQaEmail">
                    <label class="min-w-[220px] flex-1 text-sm font-semibold">Destinatario autorizado<select v-model="qaEmailRecipient" class="field mt-1" required><option value="">Selecciona destinatario</option><option v-for="address in qaEmailRecipients" :key="address" :value="address">{{ address }}</option></select></label>
                    <label class="flex items-start gap-2 text-sm"><input v-model="qaEmailConfirmed" type="checkbox" class="mt-1"><span>{{ qaEmailLatestDispatchId ? 'Confirmo solicitar un nuevo envío al destino indicado:' : 'Confirmo enviar al destino indicado:' }} <b>{{ qaEmailRecipient || 'ninguno' }}</b>.</span></label>
                    <Button type="submit" :label="qaEmailLatestDispatchId ? 'Confirmar reenvío de prueba' : 'Enviar correo de prueba'" :disabled="documentBusy || qaEmailBusy || !qaEmailConfirmed || !qaEmailRecipient || ['pending', 'processing'].includes(qaEmailLatestStatus)" />
                  </form>
                  <Button label="Actualizar historial" size="small" outlined :disabled="qaEmailBusy" @click="loadQaEmailHistory(1)" />
                  <p v-if="qaEmailError" role="alert" class="text-sm text-red-800">{{ qaEmailError }}</p>
                  <ol class="space-y-2"><li v-for="entry in qaEmailHistory" :key="entry.id" class="rounded bg-white p-2 text-sm"><b>{{ qaStatusLabel(entry.status) }}</b> · {{ entry.recipient }} · {{ formatDate(entry.created_at) }}<p v-if="entry.resend_of_id">Reenvío confirmado del envío #{{ entry.resend_of_id }}.</p><p v-if="entry.safe_error">{{ entry.safe_error }}</p></li></ol>
                  <nav v-if="qaEmailHistoryMeta.last_page > 1" class="flex items-center justify-between text-sm" aria-label="Paginación del historial de correos QA">
                    <Button label="Anterior" size="small" text :disabled="qaEmailBusy || qaEmailHistoryMeta.current_page <= 1" @click="loadQaEmailHistory(qaEmailHistoryMeta.current_page - 1)" />
                    <span>Página {{ qaEmailHistoryMeta.current_page }} de {{ qaEmailHistoryMeta.last_page }} · {{ qaEmailHistoryMeta.total }} envíos</span>
                    <Button label="Siguiente" size="small" text :disabled="qaEmailBusy || qaEmailHistoryMeta.current_page >= qaEmailHistoryMeta.last_page" @click="loadQaEmailHistory(qaEmailHistoryMeta.current_page + 1)" />
                  </nav>
                </section>
                <p v-if="draft.amounts?.tax_profile_snapshot?.profile_context_label" class="rounded border border-amber-300 bg-amber-50 p-3 text-sm font-bold text-amber-950" role="status">{{ draft.amounts.tax_profile_snapshot.profile_context_label }} · generación permitida únicamente en staging con local-only; nunca transmitir ni consultar externamente.</p>
                <p v-if="['uncertain', 'submitted'].includes(draft.status)" class="rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">Beta no ofrece una consulta de estado para este envío síncrono. No se enviará otra solicitud desde esta pantalla; conserva la numeración y revisa el resultado por el canal Beta autorizado.</p>
                <p v-if="draft.document_type === 'boleta'" class="rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">La generación individual asigna y congela la numeración solo después de validar, firmar y almacenar el XML. Luego podrás incluir esta boleta en un resumen simulado. No hay comunicación externa ni CDR.</p>
                <p v-if="draft.amounts?.tax_profile_snapshot?.eligibility_status === 'pending_review'" class="rounded border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900" role="status">La elegibilidad tributaria del régimen declarado aún no ha sido revisada. Es información administrativa y no constituye por sí sola un bloqueo; siguen aplicando los requisitos documentales y técnicos indicados abajo.</p>
                <div v-if="emissionReadiness && !emissionReadiness.ready" class="rounded bg-amber-50 p-3 text-sm text-amber-900" role="status"><b>{{ serviceLines.length ? 'Bloqueos del transporte y resúmenes de servicios:' : 'Bloqueos de generación:' }}</b><ul class="mt-2 list-inside list-disc"><li v-for="reason in emissionReadiness.blocking_reasons" :key="reason">{{ blockingReasonLabel(reason) }}</li></ul></div>
                <div v-if="serviceLines.length && localServiceReadiness && !localServiceReadiness.ready" class="rounded bg-amber-50 p-3 text-sm text-amber-900" role="status"><b>Generación UBL local para servicios no disponible:</b><ul class="mt-2 list-inside list-disc"><li v-for="reason in localServiceReadiness.blocking_reasons" :key="reason">{{ blockingReasonLabel(reason) }}</li></ul></div>
                <div v-if="draft.document_type === 'factura' && !serviceLines.length && emissionReadiness?.local_only && localProductInvoiceReadiness && !localProductInvoiceReadiness.ready" class="rounded bg-amber-50 p-3 text-sm text-amber-900" role="status"><b>Generación local de factura de productos no disponible:</b><ul class="mt-2 list-inside list-disc"><li v-for="reason in localProductInvoiceReadiness.blocking_reasons" :key="reason">{{ blockingReasonLabel(reason) }}</li></ul></div>
                <p v-if="draft.status === 'locally_generated'" class="rounded border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900" role="status">XML UBL firmado y validado localmente desde snapshots. No fue transmitido ni aceptado por SUNAT; no se creó intento, outbox ni resumen.</p>
                <p v-if="draft.amounts?.missing_fields?.length" class="rounded bg-amber-50 p-3 text-sm text-amber-900"><b>Datos pendientes en el snapshot:</b> {{ draft.amounts.missing_fields.map(missingFieldLabel).join(' · ') }}</p>

                <section class="rounded-lg border bg-slate-50 p-3" aria-label="Snapshots del documento">
                  <h5 class="font-bold">Snapshots utilizados por el documento</h5>
                  <p class="mt-1 text-xs text-slate-500">Vendedor: {{ sourceLabel(draft.seller?.source) }} · Receptor y productos: {{ sourceLabel(draft.recipient?.source) }}, {{ sourceLabel(draft.lines?.source) }}</p>
                  <dl class="mt-3 grid gap-3 sm:grid-cols-2"><div><dt class="label">Emisor</dt><dd>{{ draft.seller?.commercial_name || 'Pendiente' }} · {{ draft.seller?.legal_name || 'Razón social pendiente' }} · {{ draft.seller?.tax_id_number || 'Identificación pendiente' }} · {{ draft.seller?.fiscal_address || 'Dirección pendiente' }}</dd></div><div><dt class="label">Receptor</dt><dd>{{ draft.recipient?.name || 'Pendiente' }} · {{ draft.recipient?.document_type || 'Tipo pendiente' }} {{ draft.recipient?.document_number || '' }} · {{ draft.recipient?.billing_address || 'Dirección pendiente' }} · {{ draft.recipient?.email || 'Correo pendiente' }}</dd></div></dl>
                </section>

                <section v-if="canRecordSpot && serviceLines.length" class="space-y-3 rounded-lg border border-violet-200 bg-violet-50/50 p-3" aria-label="Evaluación declarada de SPOT">
                  <div><h5 class="font-bold text-slate-900">Declaraciones SPOT por línea de servicio</h5><p class="mt-1 text-sm text-slate-700">Cada declaración corresponde solo a la línea indicada y conserva el snapshot completo del documento. No se agregan automáticamente para obtener una conclusión global. Es un registro interno de Facturación, no una aprobación de SUNAT ni un cálculo de detracciones. La generación UBL local de servicios requiere una evaluación global vigente y los demás requisitos; no permite transmitir ni implica aceptación de SUNAT.</p></div>
                  <p v-if="spotError" class="rounded border border-red-200 bg-white p-3 text-sm text-red-800" role="alert">{{ spotError }}</p>
                  <article v-for="line in serviceLines" :key="line.order_item_id" class="space-y-3 rounded-lg border bg-white p-3">
                    <div class="flex flex-wrap items-start justify-between gap-2"><div><b>{{ line.name || 'Servicio histórico' }}</b><p class="text-xs text-slate-600">Cantidad {{ line.quantity }} · unidad {{ line.service_unit_code || 'pendiente' }} · {{ quantityNatureLabel(line.service_quantity_nature) }}</p></div><Tag :value="latestSpot(line.order_item_id)?.applicable_to_current_snapshot ? spotOutcomeLabel(latestSpot(line.order_item_id).outcome) : latestSpot(line.order_item_id) ? 'Evaluación anterior · requiere reevaluar' : 'Pendiente de evaluar'" :severity="latestSpot(line.order_item_id)?.applicable_to_current_snapshot ? 'info' : 'warn'" /></div>
                    <div v-if="draft.status === 'draft' && electronicEnabled" class="grid gap-3 sm:grid-cols-2">
                      <label class="text-sm font-semibold">Resultado declarado<select v-model="spotForms[line.order_item_id].outcome" class="field mt-1" :disabled="spotBusy[line.order_item_id]"><option value="indeterminate">Indeterminado</option><option value="subject">Sujeto</option><option value="not_subject">No sujeto sustentado</option></select></label>
                      <label class="text-sm font-semibold">Referencia de evidencia (opcional)<input v-model.trim="spotForms[line.order_item_id].evidence_reference" class="field mt-1" maxlength="255" placeholder="Referencia interna del sustento" :disabled="spotBusy[line.order_item_id]"></label>
                      <label class="text-sm font-semibold sm:col-span-2">Fundamento<textarea v-model.trim="spotForms[line.order_item_id].rationale" class="field mt-1" rows="3" maxlength="4000" placeholder="Explica el criterio aplicado a esta operación" :disabled="spotBusy[line.order_item_id]"></textarea><small v-if="spotErrors[line.order_item_id]" class="mt-1 block font-normal text-red-700" role="alert">{{ spotErrors[line.order_item_id] }}</small></label>
                      <div class="flex justify-end sm:col-span-2"><Button label="Registrar nueva versión" icon="pi pi-history" size="small" severity="help" :loading="Boolean(spotBusy[line.order_item_id])" :disabled="documentBusy || spotBusy[line.order_item_id] || !spotForms[line.order_item_id].rationale.trim()" @click="saveSpotAssessment(line)" /></div>
                    </div>
                    <ol v-if="spotHistory(line.order_item_id).length" class="space-y-2 border-t pt-2 text-sm" aria-label="Historial de evaluación SPOT"><li v-for="assessment in spotHistory(line.order_item_id)" :key="assessment.id" class="rounded bg-slate-50 p-2"><div class="flex flex-wrap justify-between gap-2"><b>v{{ assessment.version }} · {{ spotOutcomeLabel(assessment.outcome) }}<span v-if="!assessment.applicable_to_current_snapshot"> · no aplica al snapshot actual</span></b><time class="text-xs text-slate-500">{{ formatDate(assessment.created_at) }}</time></div><p class="mt-1">{{ assessment.rationale }}</p><p v-if="assessment.evidence_reference" class="mt-1 text-xs text-slate-600">Referencia: {{ assessment.evidence_reference }}</p><p class="mt-1 text-xs text-slate-500">Registrado por {{ assessment.actor?.name || 'Facturación' }}</p></li></ol>
                  </article>
                </section>

                <section v-if="canRecordSpot" class="space-y-3 rounded-lg border border-fuchsia-200 bg-fuchsia-50/50 p-3" aria-label="Evaluación SPOT de la operación completa">
                  <div><h5 class="font-bold text-slate-900">Evaluación declarada de la operación completa</h5><p class="mt-1 text-sm text-slate-700">La evaluación expresa el criterio declarado por Facturación sobre este snapshot íntegro. No es una determinación de SUNAT ni aprobación contable, no calcula detracciones y no habilita la emisión. Las declaraciones por línea solo se registran como referencias de sustento; no se agregan para formar esta conclusión.</p></div>
                  <p class="rounded bg-white p-2 text-sm" role="status">Estado: <b>{{ documentSpotStatusLabel }}</b></p>
                  <p v-if="documentSpotError" class="rounded border border-red-200 bg-white p-3 text-sm text-red-800" role="alert">{{ documentSpotError }}</p>
                  <div v-if="draft.status === 'draft' && electronicEnabled" class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-semibold">Resultado declarado<select v-model="documentSpotForm.outcome" class="field mt-1" :disabled="documentSpotBusy"><option value="indeterminate">Indeterminado</option><option value="subject">Sujeto</option><option value="not_subject">No sujeto sustentado</option></select></label>
                    <label class="text-sm font-semibold">Referencia de evidencia (opcional)<input v-model.trim="documentSpotForm.evidence_reference" class="field mt-1" maxlength="255" placeholder="Referencia interna del sustento" :disabled="documentSpotBusy"></label>
                    <label class="text-sm font-semibold sm:col-span-2">Hechos considerados<textarea v-model.trim="documentSpotForm.facts_considered" class="field mt-1" rows="3" maxlength="4000" placeholder="Describe los hechos que consideraste para esta operación completa" :disabled="documentSpotBusy"></textarea><small v-if="documentSpotFieldErrors.facts_considered" class="mt-1 block font-normal text-red-700">{{ documentSpotFieldErrors.facts_considered[0] }}</small></label>
                    <label class="text-sm font-semibold sm:col-span-2">Fundamento<textarea v-model.trim="documentSpotForm.rationale" class="field mt-1" rows="3" maxlength="4000" placeholder="Explica la justificación de la declaración; no existe un checklist universal" :disabled="documentSpotBusy"></textarea><small v-if="documentSpotFieldErrors.rationale" class="mt-1 block font-normal text-red-700">{{ documentSpotFieldErrors.rationale[0] }}</small></label>
                    <div class="flex justify-end sm:col-span-2"><Button label="Registrar evaluación del documento" icon="pi pi-history" size="small" severity="help" :loading="documentSpotBusy" :disabled="documentBusy || documentSpotBusy || !documentSpotForm.facts_considered.trim() || !documentSpotForm.rationale.trim()" @click="saveDocumentSpotAssessment" /></div>
                  </div>
                  <ol v-if="documentSpotHistory.length" class="space-y-2 border-t pt-2 text-sm" aria-label="Historial SPOT de la operación">
                    <li v-for="assessment in documentSpotHistory" :key="assessment.id" class="rounded bg-white p-3"><div class="flex flex-wrap justify-between gap-2"><b>v{{ assessment.version }} · {{ spotOutcomeLabel(assessment.outcome) }}<span v-if="!assessment.applicable_to_current_snapshot"> · obsoleta para el snapshot actual</span></b><time class="text-xs text-slate-500">{{ formatDate(assessment.created_at) }}</time></div><p class="mt-1"><b>Hechos:</b> {{ assessment.facts_considered }}</p><p class="mt-1"><b>Fundamento:</b> {{ assessment.rationale }}</p><p v-if="assessment.evidence_reference" class="mt-1 text-xs text-slate-600">Referencia privada: {{ assessment.evidence_reference }}</p><p class="mt-1 text-xs text-slate-500">Registró {{ assessment.actor?.name || 'Facturación' }} · versión del borrador v{{ assessment.document_version }}</p><div class="mt-1 text-xs text-slate-600"><p>Referencias SPOT por línea consultadas (sustento relacionado, sin agregación):</p><ul v-if="assessment.line_assessment_references?.length" class="list-inside list-disc"><li v-for="reference in assessment.line_assessment_references" :key="reference.order_item_id">Línea {{ reference.order_item_id }} · {{ reference.assessment_id ? `v${reference.version} · ${spotOutcomeLabel(reference.outcome)}` : 'sin declaración' }} · {{ reference.assessment_id ? reference.applicable_to_current_snapshot ? 'vigente cuando se registró esta evaluación' : 'obsoleta cuando se registró esta evaluación' : 'sin versión' }}</li></ul><span v-else>El snapshot no contiene líneas de servicio.</span></div></li>
                  </ol>
                  <p class="text-xs text-slate-600">El resultado “No sujeto sustentado” no autoriza por sí solo numerar ni emitir. El bloqueo fiscal de servicios y cualquier otro bloqueo vigente permanecen.</p>
                </section>

                <section v-if="draft.amounts?.tax_snapshot" class="rounded-lg border bg-slate-50 p-3 text-sm" aria-label="Desglose tributario guardado">
                  <h5 class="font-bold">Snapshot tributario del pedido</h5><p class="mt-1">Estado: {{ taxCalculationLabel(draft.tax_calculation_status) }}</p>
                  <ul class="mt-2 space-y-2"><li v-for="(item, index) in draft.lines?.items || []" :key="`tax-${index}`"><span class="font-medium">{{ item.name || 'Nombre histórico no disponible' }}</span><span v-if="item.tax?.tax_affectation"> — {{ item.tax.tax_affectation.label }}, base S/ {{ money(item.tax.base) }}, impuesto S/ {{ money(item.tax.tax) }}</span><span v-else> — afectación y cálculo pendientes</span></li></ul>
                  <p class="mt-2">IGV: S/ {{ money(draft.amounts.tax_snapshot.totals?.igv_minor) }} · IPM: S/ {{ money(draft.amounts.tax_snapshot.totals?.ipm_minor) }} · Envío: S/ {{ money(draft.amounts.tax_snapshot.shipping?.gross) }}</p>
                  <p v-if="draft.amounts.tax_snapshot.missing_fields?.includes('shipping_mixed_affectations')" class="mt-2 text-amber-900">El costo de envío de un pedido con afectaciones mixtas está pendiente de revisión contable; no se debe emitir hasta resolverlo.</p>
                </section>
                <p class="text-sm font-semibold">Total histórico del pedido: {{ draft.currency }} {{ draft.amounts?.total ?? 'No disponible' }}</p>

                <div v-if="draft.status === 'draft'" class="grid gap-3 sm:grid-cols-2">
                  <label v-for="field in sellerFields" :key="`s-${field.key}`" class="text-sm font-semibold">{{ field.label }}<input v-model="draft.seller[field.key]" class="field mt-1" :aria-label="field.label" :aria-invalid="Boolean(fieldError(`seller.${field.key}`))" @input="onDraftFieldInput(`seller.${field.key}`)" /><small v-if="fieldError(`seller.${field.key}`)" class="mt-1 block font-normal text-red-700">{{ fieldError(`seller.${field.key}`) }}</small></label>
                  <label v-for="field in recipientFields" :key="`r-${field.key}`" class="text-sm font-semibold">{{ field.label }}<input v-model="draft.recipient[field.key]" class="field mt-1" :aria-label="field.label" :aria-invalid="Boolean(fieldError(`recipient.${field.key}`))" @input="onDraftFieldInput(`recipient.${field.key}`)" /><small v-if="fieldError(`recipient.${field.key}`)" class="mt-1 block font-normal text-red-700">{{ fieldError(`recipient.${field.key}`) }}</small></label>
                  <div class="flex flex-wrap justify-end gap-2 sm:col-span-2"><Button label="Guardar correcciones" icon="pi pi-save" size="small" :disabled="documentBusy || !electronicEnabled" @click="saveDraft" /><Button v-if="serviceLines.length && ['factura', 'boleta'].includes(draft.document_type)" label="Generar UBL local para servicios" icon="pi pi-file-check" size="small" severity="help" :loading="documentBusy" :disabled="documentBusy || !localServiceReadiness?.ready || !electronicEnabled" @click="confirmGenerateServicesLocally" /><Button v-if="draft.document_type === 'factura' && !serviceLines.length && emissionReadiness?.local_only" label="Generar factura local de prueba" icon="pi pi-file-check" size="small" severity="help" :loading="documentBusy" :disabled="documentBusy || !localProductInvoiceReadiness?.ready || !electronicEnabled" @click="confirmGenerateProductInvoiceLocally" /><Button v-if="!serviceLines.length && ['factura', 'boleta'].includes(draft.document_type) && !(draft.document_type === 'factura' && emissionReadiness?.local_only)" :label="draft.document_type === 'boleta' ? 'Generar boleta de prueba' : 'Confirmar emisión de prueba'" :icon="draft.document_type === 'boleta' ? 'pi pi-file-check' : 'pi pi-send'" size="small" :disabled="documentBusy || !emissionReadiness?.ready || !electronicEnabled" @click="confirmIssue" /></div>
                </div>
                <p v-if="draft.status === 'draft' && !electronicEnabled" class="text-sm text-amber-800" role="status">El borrador es consultable, pero el módulo deshabilitado bloquea su preparación y modificación.</p>
                <ul class="divide-y rounded border"><li v-for="(item, index) in draft.lines?.items || []" :key="index" class="flex justify-between gap-3 p-2 text-sm"><span>{{ item.quantity }} × {{ item.name || 'Nombre histórico no disponible' }}</span><span>{{ item.subtotal ?? 'Importe no disponible' }}</span></li></ul>
                <div class="flex flex-wrap gap-2"><Button v-if="draft.files?.xml" label="Descargar XML" icon="pi pi-download" size="small" severity="secondary" outlined :disabled="documentBusy" @click="downloadXml" /><Button v-if="draft.files?.archive" label="Descargar ZIP" icon="pi pi-download" size="small" severity="secondary" outlined :disabled="documentBusy" @click="downloadArchive" /><Button v-if="draft.files?.cdr" label="Descargar CDR" icon="pi pi-download" size="small" severity="secondary" outlined :disabled="documentBusy" @click="downloadCdr" /><Button v-if="draft.files?.pdf" label="Representación PDF de prueba" icon="pi pi-file-pdf" size="small" severity="secondary" outlined :disabled="documentBusy" @click="downloadPdf" /></div>
                <ol v-if="draft.history?.length" class="space-y-1 border-t pt-3 text-xs text-slate-600" aria-label="Historial del documento"><li v-for="(event, index) in draft.history" :key="index">{{ eventLabel(event.event_type) }} · {{ event.actor_name }} · {{ formatDate(event.created_at) }} · versión {{ event.version_to }}</li></ol>
              </div>
            </section>
            <p v-if="detailError" class="text-sm text-red-700" role="alert">{{ detailError }}</p>
          </div>
        </section>
      </div>
    </main>
  </AdminLayout>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from 'primevue/usetoast';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import AdminLayout from '@/layouts/AdminLayout.vue';
import CommercialOrderDocuments from '@/components/CommercialOrderDocuments.vue';
import Button from 'primevue/button';
import Tag from 'primevue/tag';
import { useAuthStore } from '@/stores/auth';

const toast = useToast();
const confirm = useConfirm();
const authStore = useAuthStore();
const route = useRoute(), router = useRouter();
const billingTabs = [{ value: 'documents', label: 'Comprobantes' }, { value: 'requests', label: 'Solicitudes pendientes' }, { value: 'summaries', label: 'Resúmenes diarios' }];
const activeTab = ref('documents');
const documentStates = Object.entries({ draft: 'Borrador · No emitido', ready_for_summary: 'Boleta lista para resumen', locally_generated: 'Generado localmente', summary_pending: 'Resumen pendiente', summary_uncertain: 'Resumen incierto', summary_failed: 'Falló simulación', reported: 'Informado en simulación', summary_rejected: 'Resumen rechazado', queued: 'En cola', processing: 'Procesando', submitted: 'Enviado; pendiente', uncertain: 'Resultado incierto', accepted: 'Aceptado en pruebas', accepted_observed: 'Aceptado con observaciones', rejected: 'Rechazado', sunat_exception: 'Excepción SUNAT', transmission_blocked: 'Transmisión bloqueada' }).map(([value, label]) => ({ value, label }));
const documentFilters = reactive({ search: '', document_type: '', status: '', environment: '', context: '', date_from: '', date_to: '' });
const documents = ref([]), documentPagination = ref({}), documentsLoading = ref(false), documentsError = ref('');
const summaryPagination = ref({}), showSummarySelection = ref(false);
const documentPage = ref(1), requestPage = ref(1), summaryPage = ref(1);
const filters = reactive({ search: '', receipt_type: '', date_from: '', date_to: '', missing_data: false });
const rows = ref([]), pagination = ref({}), loading = ref(false), error = ref('');
const detailOpen = ref(false), detailLoading = ref(false), detail = ref(null), detailError = ref('');
const electronicEnabled = ref(false), documentBusy = ref(false), documentError = ref(''), draft = ref(null);
const qaEmailEnabled = ref(false), qaEmailRecipients = ref([]), qaEmailRecipient = ref(''), qaEmailConfirmed = ref(false), qaEmailBusy = ref(false), qaEmailError = ref(''), qaEmailHistory = ref([]), qaEmailHistoryMeta = ref({ current_page: 1, last_page: 1, total: 0 }), qaEmailLatestDispatchId = ref(null), qaEmailLatestStatus = ref(null);
const draftErrors = ref({}), draftBase = ref(null), emissionReadiness = ref(null), versionConflict = ref(false), conflictEdits = ref(null);
const preparationKey = ref('');
const pendingPreparationKeys = new Map();
const eligibleReceipts = ref([]), receiptSummaries = ref([]), selectedReceiptIds = ref([]), selectedReceiptSummary = ref(null);
const summarySetupAvailable = ref(false), summarySetupReasons = ref([]), receiptCommunicationMode = ref('local_simulation'), receiptLocalOnly = ref(false);
const summaryLoading = ref(false), summaryBusy = ref(false), summaryError = ref('');
const spotAssessments = ref({}), spotForms = ref({}), spotErrors = ref({}), spotBusy = ref({}), spotError = ref('');
const spotIdempotencyKeys = new Map();
const documentSpotAssessment = ref({ status: 'absent', latest: null, history: [] });
const documentSpotForm = reactive({ outcome: 'indeterminate', facts_considered: '', rationale: '', evidence_reference: '' });
const documentSpotFieldErrors = ref({}), documentSpotError = ref(''), documentSpotBusy = ref(false);
let documentSpotIdempotencyKey = '';
const documentSpotHistory = computed(() => documentSpotAssessment.value.history || []);
const documentSpotStatusLabel = computed(() => ({ absent: 'Ausente', current: 'Vigente para el snapshot actual', stale: 'Obsoleta; requiere una nueva versión' })[documentSpotAssessment.value.status] || 'No disponible');
const canRecordSpot = computed(() => Boolean(authStore.isBilling));
const serviceLines = computed(() => (draft.value?.lines?.items || []).filter(line => line.line_type === 'service' && line.order_item_id));
const localServiceReadiness = computed(() => emissionReadiness.value?.local_service_generation ?? null);
const localProductInvoiceReadiness = computed(() => emissionReadiness.value?.local_product_invoice_generation ?? null);
const canQueryReceiptSummary = computed(() => {
  const summary = selectedReceiptSummary.value;
  if (!summary || !['ticket_pending', 'uncertain'].includes(summary.communication_status)) return false;
  if (receiptLocalOnly.value && summary.communication_mode === 'sunat_beta') return false;
  return summary.communication_mode === 'sunat_beta'
    ? Boolean(summary.external_ticket)
    : Boolean(summary.local_simulation_id);
});
let listRequestSequence = 0;
let detailRequestSequence = 0;
let documentRequestSequence = 0, summaryRequestSequence = 0, urlWritePending = false;
const sellerFields = [{ key: 'commercial_name', label: 'Nombre comercial' }, { key: 'legal_name', label: 'Razón social' }, { key: 'tax_id_type', label: 'Tipo de identificación' }, { key: 'tax_id_number', label: 'Número tributario' }, { key: 'country_code', label: 'País' }, { key: 'fiscal_address', label: 'Dirección fiscal' }];
const recipientFields = [{ key: 'document_type', label: 'Tipo de documento' }, { key: 'document_number', label: 'Número de documento' }, { key: 'name', label: 'Receptor' }, { key: 'billing_address', label: 'Dirección de facturación' }, { key: 'email', label: 'Correo' }];

function money(value) { return Number(value || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function formatDate(value) { return value ? new Intl.DateTimeFormat('es-PE', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/Lima' }).format(new Date(value)) : '—'; }
function receiptLabel(value) { return value === 'boleta' ? 'Boleta de venta' : value === 'factura' ? 'Factura' : 'No registrado'; }
function paymentLabel(value) { return ({ pending: 'Pendiente', partial: 'Parcial', approved: 'Aprobado', rejected: 'Rechazado', refunded: 'Reembolsado' })[value] || 'Sin estado'; }
function statusSeverity(value) { return ({ accepted: 'success', accepted_observed: 'info', locally_generated: 'info', transmission_blocked: 'warn', rejected: 'danger', sunat_exception: 'danger', uncertain: 'warn', submitted: 'warn', processing: 'info', queued: 'info', draft: 'secondary' })[value] || 'secondary'; }
function environmentLabel(value) { return ({ testing: 'Pruebas', production: 'Producción histórica' })[value] || 'Ambiente no especificado'; }
function contextLabel(value) { return value === 'synthetic_qa' ? 'Escenario sintético QA' : 'Contexto no especificado'; }
function resultCodeLabel(value) {
  if (!value) return 'Sin comunicación registrada';
  const labels = {
    SIMULATED_ACCEPTED: 'Aceptación simulada', SIMULATED_ACCEPTED_DUPLICATE: 'Aceptación simulada repetida', SIMULATED_ACCEPTED_WITH_OBSERVATIONS: 'Aceptación simulada con observaciones', SIMULATED_REJECTED: 'Rechazo simulado',
    SIMULATED_RESULT: 'Resultado simulado', SIMULATED_SOAP_FAULT: 'Falla SOAP simulada', SIMULATED_HTTP_503: 'Error HTTP simulado', SIMULATED_TIMEOUT_BEFORE_TICKET: 'Tiempo de espera agotado antes del identificador local', SIMULATED_TIMEOUT_AFTER_TICKET: 'Tiempo de espera agotado después del identificador local', SIMULATED_PROCESSING_PENDING: 'Procesamiento simulado pendiente', SIMULATED_QUERY_SOAP_FAULT: 'Falla SOAP simulada en consulta', SIMULATED_QUERY_HTTP_ERROR: 'Error HTTP simulado en consulta',
    LOCAL_SIM_TICKET_CREATED: 'Identificador local creado', LOCAL_XML_SIGNED_XSD_VALIDATED: 'Validación local; sin comunicación SUNAT', LOCAL_SERVICE_XML_SIGNED_XSD_VALIDATED: 'Validación local de servicios; sin comunicación SUNAT', SYNTHETIC_QA_EXTERNAL_TRANSPORT_BLOCKED: 'Transporte externo bloqueado para escenario sintético', SYNTHETIC_QA_SUMMARY_BLOCKED: 'Resumen externo bloqueado para escenario sintético',
  };
  if (labels[value]) return labels[value];
  if (/^\d{3,5}$/.test(String(value))) return `Código de respuesta ${value}`;
  return 'Resultado registrado';
}
function displayResultMessage(value) { return String(value || '').replaceAll('synthetic_qa', 'escenario sintético QA').replace(/SIMULATED_[A-Z_0-9]+/g, code => resultCodeLabel(code)); }
function summaryEventLabel(value) { return ({ confirmed_for_local_simulation: 'Confirmado para simulación local', confirmed_for_sunat_beta: 'Confirmado para Beta', simulated_submission_result: 'Resultado de envío simulado', simulated_query_requested: 'Consulta simulada solicitada', simulated_query_result: 'Resultado de consulta simulada', simulated_late_response_ignored: 'Respuesta simulada tardía ignorada', beta_query_requested: 'Consulta Beta solicitada', beta_submission_result: 'Resultado de envío Beta', beta_query_result: 'Resultado de consulta Beta', beta_late_response_ignored: 'Respuesta Beta tardía ignorada', local_simulation_ticket_recovered: 'Identificador local recuperado', beta_ticket_recovered: 'Ticket Beta recuperado', beta_transmission_uncertain_after_interruption: 'Transmisión Beta incierta tras interrupción', local_preparation_interrupted: 'Preparación local interrumpida', synthetic_qa_summary_blocked: 'Resumen externo sintético bloqueado' })[value] || 'Evento registrado'; }
function communicationModeLabel(value) { return value === 'sunat_beta' ? 'Transporte SUNAT Beta · pruebas' : 'Simulación local · sin comunicación SUNAT'; }
function communicationLabel(value, mode = 'local_simulation') {
  const labels = mode === 'sunat_beta'
    ? { not_started: 'Sin comunicación', not_sent: 'No enviado; falló una validación local', ticket_pending: 'Ticket Beta pendiente', accepted: 'Resultado aceptado por Beta', accepted_observed: 'Aceptado con observaciones por Beta', rejected: 'Rechazado por Beta', soap_fault: 'SOAP Fault Beta', http_error: 'Error HTTP Beta', uncertain: 'Resultado Beta incierto' }
    : { not_started: 'Sin resultado', not_sent: 'No enviado', ticket_pending: 'Pendiente (LOCAL-SIM)', accepted: 'Aceptación simulada', accepted_observed: 'Aceptación con observaciones simulada', rejected: 'Rechazo simulado', soap_fault: 'SOAP Fault simulado', http_error: 'Error HTTP simulado', uncertain: 'Incierto simulado' };
  return labels[value] || 'No disponible';
}
function summaryItemLabel(value) { return ({ queued: 'En cola local', simulated_ticket: 'Identificador local; pendiente', simulated_pending: 'Pendiente simulado', simulated_accepted: 'Aceptación simulada', simulated_accepted_observed: 'Aceptación con observaciones simulada', simulated_rejected: 'Rechazo simulado', simulated_soap_fault: 'SOAP Fault simulado', simulated_http_error: 'Error HTTP simulado', simulated_timeout: 'Timeout simulado', beta_ticket_pending: 'Ticket externo Beta pendiente', beta_accepted: 'CDR Beta aceptada y validada', beta_accepted_observed: 'CDR Beta aceptada con observaciones', beta_rejected: 'CDR Beta rechazada y validada', beta_uncertain: 'Resultado Beta incierto', beta_not_sent: 'Resumen no enviado; validación local fallida', local_preparation_interrupted: 'Preparación local interrumpida' })[value] || 'Estado no disponible'; }
function taxCalculationLabel(value) { return ({ complete: 'Cálculo tributario completo', pending_configuration: 'Pendiente de configuración o clasificación', review_required: 'Requiere revisión contable', pending_definition: 'Pedido histórico sin cálculo tributario registrado' })[value] || 'Cálculo tributario no disponible'; }
function blockingReasonLabel(value) {
  return ({
    tax_snapshot_incomplete: 'El cálculo tributario está incompleto o requiere revisión.', seller_snapshot_incomplete: 'Faltan datos históricos requeridos del emisor.', document_lines_snapshot_incomplete: 'Faltan líneas o importes históricos requeridos del pedido.', shipping_mixed_affectations: 'El envío de un pedido con afectaciones mixtas requiere revisión contable.', shipping_treatment_unresolved: 'El tratamiento tributario del envío está pendiente.',
    tax_profile_snapshot_missing_legacy: 'Esta venta histórica no tiene snapshot del perfil tributario. No se aplica el régimen actual a la venta.', business_tax_profile_unconfigured: 'La venta se creó sin un perfil tributario configurado. La venta comercial no se altera, pero el documento fiscal queda bloqueado.', business_tax_profile_withdrawn: 'El perfil tributario estaba retirado para la fecha de la operación.', nrus_factura_not_permitted: 'El Nuevo RUS no permite emitir factura para esta operación.',
    lines_missing: 'El pedido no tiene líneas de producto o servicio.', line_snapshot_unsupported: 'Una línea no tiene datos tributarios compatibles.', line_description_missing: 'Una línea no conserva una descripción histórica para el documento.', service_line_not_supported: 'Esta operación no admite líneas de servicio en el transporte ni en resúmenes; usa la acción de generación UBL local si cumple sus requisitos.', service_line_required: 'El recorrido local requiere al menos una línea de servicio.', product_invoice_document_type_required: 'La generación local de productos solo admite facturas.', product_invoice_products_only: 'Esta acción solo admite documentos compuestos exclusivamente por productos.', staging_local_only_required: 'La factura local de productos requiere APP_ENV=staging y ELECTRONIC_INVOICING_LOCAL_ONLY=true.', service_shipping_not_supported: 'No se admite envío cobrado junto con servicios.', service_price_invalid: 'Todas las líneas requieren un precio histórico positivo; no se admiten gratuidades.', service_amounts_inconsistent: 'Los importes de líneas y totales históricos no coinciden.', local_service_generation_testing_configuration_required: 'La generación local requiere configuración de pruebas.', document_spot_assessment_required: 'Registra una evaluación SPOT global vigente con resultado “No sujeto sustentado”.', document_spot_treatment_unresolved: 'La evaluación SPOT global sigue indeterminada.', document_spot_subject_not_supported: 'La operación fue declarada sujeta a SPOT, que aún no está soportado.', service_unit_snapshot_missing: 'El snapshot del servicio no contiene una unidad o naturaleza de cantidad válida.', service_spot_assessment_required: 'Facturación debe registrar una evaluación SPOT aplicable a este snapshot.', service_spot_assessment_stale: 'El borrador cambió después de la evaluación SPOT; requiere una nueva versión.', service_spot_subject_not_supported: 'La operación fue declarada sujeta a SPOT, que aún no está soportado por el sistema.', seller_ruc_invalid: 'El RUC del emisor no tiene el formato requerido.', seller_commercial_name_missing: 'Falta el nombre comercial del emisor.', seller_legal_name_missing: 'Falta la razón social del emisor.', seller_country_unsupported: 'El país del emisor no está soportado.', operation_type_unsupported: 'El tipo de operación no está soportado.',
    payment_form_unsupported: 'El pedido requiere pago completo aprobado; anticipos y pagos parciales están pendientes de tratamiento.', invoice_recipient_ruc_required: 'La factura requiere un receptor identificado con RUC.', receipt_recipient_identity_required: 'La boleta requiere identificar al receptor según la solicitud guardada o el importe.', receipt_recipient_identity_incomplete: 'La identificación de la boleta está incompleta. Indica tipo, número y nombre, o retira la identificación voluntaria.', receipt_recipient_identity_type_unsupported: 'El tipo de identificación del receptor no es compatible con el resumen diario.', receipt_recipient_snapshot_incomplete: 'Faltan datos requeridos del receptor para el documento solicitado.', document_type_unsupported: 'El tipo de documento no está soportado.', currency_unsupported: 'Solo se admite moneda PEN en este alcance.', daily_summary_selection_required: 'Selecciona la boleta en el resumen diario para preparar su paquete local.', official_summary_schema_missing_or_invalid: 'Falta configurar el conjunto oficial completo de esquemas del resumen diario.', local_qa_only: 'La preparación simulada está habilitada únicamente en QA local o staging local-only.', beta_transport_qa_only: 'El transporte Beta está bloqueado fuera de QA local.', external_transport_blocked_local_only: 'El modo local-only impide cualquier envío o consulta fiscal externa.', beta_cdr_trust_pin_missing: 'Falta fijar el SHA-256 del certificado de firma CDR de SUNAT Beta; el procesamiento terminal queda bloqueado.', beta_cdr_schema_missing: 'Falta el esquema local ApplicationResponse para validar CDR de Beta.', testing_direct_mode_required: 'Selecciona el ambiente de pruebas y el modo directo de QA.', durable_queue_connection_mismatch: 'La cola debe usar la misma base transaccional de la aplicación.', requested_document_type_mismatch: 'El documento no coincide con el tipo solicitado en el pedido.', advance_treatment_pending: 'El tratamiento de pagos parciales o anticipos está pendiente.',
    provider_adapter_unavailable: 'El proveedor configurado no está disponible.', test_environment_only: 'Esta fase permite únicamente el ambiente de pruebas.', signing_certificate_missing_or_expired: 'Falta un certificado de firma vigente en almacenamiento privado.', php_zip_extension_missing: 'PHP no tiene habilitada la extensión ZIP.', php_xml_or_openssl_extension_missing: 'El runtime PHP no tiene XML u OpenSSL disponible.', durable_queue_unavailable: 'No está disponible la cola durable de procesamiento.', official_ubl_schema_missing_or_invalid: 'Falta el conjunto local de esquemas UBL requerido.', commercial_module_disabled: 'El módulo está deshabilitado comercialmente.',
  })[value] || 'Hay una condición pendiente de revisión antes de emitir.';
}
function missingFieldLabel(value) {
  const labels = { 'order.items': 'productos del pedido', 'seller.commercial_name': 'nombre comercial del emisor', 'seller.legal_name': 'razón social del emisor', 'seller.tax_id_type': 'tipo de identificación del emisor', 'seller.tax_id_number': 'identificación del emisor', 'seller.country_code': 'país del emisor', 'seller.fiscal_address': 'dirección fiscal del emisor', 'recipient.document_type': 'tipo de documento del receptor', 'recipient.document_number': 'número de documento del receptor', 'recipient.name': 'nombre del receptor', 'recipient.email': 'correo del receptor', 'lines.name': 'nombre histórico de producto', 'lines.amount': 'importes históricos de productos' };
  if (/^lines\.\d+\.name$/.test(value)) return 'nombre histórico de producto';
  if (/^lines\.\d+\.amount$/.test(value)) return 'importe histórico de producto';
  return labels[value] || value.replaceAll('_', ' ');
}
function sourceLabel(value) { return ({ current_business_profile: 'perfil vigente del negocio', order_checkout_snapshot: 'solicitud guardada al comprar', order_item_snapshots: 'líneas históricas del pedido' })[value] || 'snapshot guardado'; }
function eventLabel(value) { return ({ prepared: 'Borrador preparado', updated: 'Borrador corregido', confirmed: 'Confirmado para procesamiento', status_queried: 'Resultado consultado', processed: 'Procesamiento actualizado', document_spot_assessed: 'Evaluación SPOT de operación registrada', numbered_and_frozen: 'Numeración local asignada y snapshots congelados', local_service_ubl_generated: 'UBL de servicios generado localmente', service_transmission_blocked: 'Transmisión bloqueada para líneas de servicio' })[value] || 'Evento del documento'; }
function fieldError(path) { return draftErrors.value[path]?.[0] || ''; }
function clearFieldError(path) { delete draftErrors.value[path]; }
function onDraftFieldInput(path) { clearFieldError(path); emissionReadiness.value = null; }
function formChanges(current, baseline, fields) {
  return Object.fromEntries(fields.filter(({ key }) => (current?.[key] ?? null) !== (baseline?.[key] ?? null)).map(({ key }) => [key, current?.[key] ?? null]));
}
function setDraft(document) { draft.value = document; emissionReadiness.value = document?.readiness ?? null; draftBase.value = { seller: { ...(document.seller || {}) }, recipient: { ...(document.recipient || {}) } }; (document?.lines?.items || []).filter(line => line.line_type === 'service' && line.order_item_id).forEach(line => { spotForms.value[line.order_item_id] ||= { outcome: 'indeterminate', rationale: '', evidence_reference: '' }; }); }
function latestSpot(lineId) { return spotHistory(lineId)[0] || null; }
function spotHistory(lineId) { return spotAssessments.value[lineId] || []; }
function spotOutcomeLabel(value) { return ({ indeterminate: 'Indeterminado', subject: 'Sujeto', not_subject: 'No sujeto sustentado' })[value] || 'Sin evaluación'; }
function quantityNatureLabel(value) { return value === 'quantifiable' ? 'Cuantificable' : value === 'non_quantifiable' ? 'No cuantificable' : 'Naturaleza pendiente'; }
function queryValue(value) { return typeof value === 'string' ? value : ''; }
function pageValue(value) { const page = Number.parseInt(queryValue(value), 10); return Number.isInteger(page) && page > 0 ? page : 1; }
function writeUrl() {
  const query = { tab: activeTab.value === 'documents' ? undefined : activeTab.value };
  Object.entries(documentFilters).forEach(([key, value]) => { if (value) query[`document_${key}`] = value; });
  Object.entries(filters).forEach(([key, value]) => { if (value) query[`request_${key}`] = value === true ? '1' : value; });
  if (documentPage.value > 1) query.document_page = String(documentPage.value);
  if (requestPage.value > 1) query.request_page = String(requestPage.value);
  if (summaryPage.value > 1) query.summary_page = String(summaryPage.value);
  urlWritePending = true;
  router.replace({ path: route.path, query }).finally(() => { urlWritePending = false; });
}
function selectTab(tab) {
  if (activeTab.value === tab) return;
  activeTab.value = tab; writeUrl();
  if (tab === 'documents') loadDocuments(documentPage.value);
  if (tab === 'requests') load(requestPage.value);
  if (tab === 'summaries') refreshReceiptSummaries(summaryPage.value);
}
async function loadDocuments(page = 1) {
  const requestId = ++documentRequestSequence;
  documentsLoading.value = true; documentsError.value = '';
  try {
    const params = Object.fromEntries(Object.entries({ ...documentFilters, page }).filter(([, value]) => value !== ''));
    const response = (await api.get('/billing/electronic-documents', { params })).data;
    if (requestId !== documentRequestSequence) return;
    documents.value = response.data || []; documentPagination.value = response.meta || {};
    documentPage.value = response.meta?.current_page || 1;
    if (activeTab.value === 'documents') writeUrl();
  } catch (exception) { if (requestId === documentRequestSequence) documentsError.value = exception.response?.data?.message || 'No se pudo cargar el listado de comprobantes.'; }
  finally { if (requestId === documentRequestSequence) documentsLoading.value = false; }
}
function clearDocuments() { Object.assign(documentFilters, { search: '', document_type: '', status: '', environment: '', context: '', date_from: '', date_to: '' }); loadDocuments(1); }
async function openDocumentFromList(item) { await openDetail({ id: item.order_id }); if (detail.value) await openDraft(item.id); }
async function openLinkedSummary(id) { if (detailOpen.value) closeDetail(); selectTab('summaries'); await openReceiptSummary(id); }
function restoreUrl() {
  const tab = queryValue(route.query.tab);
  activeTab.value = billingTabs.some(item => item.value === tab) ? tab : 'documents';
  Object.keys(documentFilters).forEach(key => { documentFilters[key] = queryValue(route.query[`document_${key}`]); });
  Object.keys(filters).forEach(key => { filters[key] = key === 'missing_data' ? route.query.request_missing_data === '1' : queryValue(route.query[`request_${key}`]); });
  documentPage.value = pageValue(route.query.document_page); requestPage.value = pageValue(route.query.request_page); summaryPage.value = pageValue(route.query.summary_page);
  if (activeTab.value === 'documents') loadDocuments(documentPage.value);
  if (activeTab.value === 'requests') load(requestPage.value);
  if (activeTab.value === 'summaries') refreshReceiptSummaries(summaryPage.value);
}
async function loadSpotAssessments(id) {
  spotError.value = ''; spotAssessments.value = {}; spotErrors.value = {};
  serviceLines.value.forEach(line => { spotForms.value[line.order_item_id] ||= { outcome: 'indeterminate', rationale: '', evidence_reference: '' }; });
  if (!canRecordSpot.value || !id) return;
  try {
    const { data } = await api.get(`/billing/electronic-documents/${id}/service-spot-assessments`);
    spotAssessments.value = (data.data || []).reduce((result, item) => { (result[item.order_item_id] ||= []).unshift(item); return result; }, {});
  } catch (exception) { spotError.value = exception.response?.data?.message || 'No se pudo cargar el historial SPOT privado.'; }
}
async function loadDocumentSpotAssessments(id) {
  documentSpotError.value = ''; documentSpotAssessment.value = { status: 'absent', latest: null, history: [] }; documentSpotFieldErrors.value = {};
  if (!canRecordSpot.value || !id) return;
  try { documentSpotAssessment.value = (await api.get(`/billing/electronic-documents/${id}/document-spot-assessments`)).data.data; }
  catch (exception) { documentSpotError.value = exception.response?.data?.message || 'No se pudo cargar el historial SPOT privado del documento.'; }
}
async function saveDocumentSpotAssessment() {
  if (!draft.value || documentSpotBusy.value || documentBusy.value || !documentSpotForm.facts_considered.trim() || !documentSpotForm.rationale.trim()) return;
  documentSpotBusy.value = true; documentSpotError.value = ''; documentSpotFieldErrors.value = {};
  if (!documentSpotIdempotencyKey) documentSpotIdempotencyKey = randomKey();
  try {
    await api.post(`/billing/electronic-documents/${draft.value.id}/document-spot-assessments`, {
      document_version: draft.value.version, idempotency_key: documentSpotIdempotencyKey, outcome: documentSpotForm.outcome,
      facts_considered: documentSpotForm.facts_considered, rationale: documentSpotForm.rationale, evidence_reference: documentSpotForm.evidence_reference || null,
    });
    documentSpotIdempotencyKey = '';
    Object.assign(documentSpotForm, { outcome: 'indeterminate', facts_considered: '', rationale: '', evidence_reference: '' });
    const documentId = draft.value.id;
    await loadDocumentSpotAssessments(documentId);
    emissionReadiness.value = null;
    try {
      emissionReadiness.value = (await api.get(`/billing/electronic-documents/${documentId}/readiness`)).data.data;
    } catch {
      documentSpotError.value = 'La evaluación se guardó, pero no se pudo actualizar la elegibilidad. Recarga el borrador antes de generar el documento.';
    }
  } catch (exception) {
    if ([409, 422].includes(exception.response?.status)) documentSpotIdempotencyKey = '';
    documentSpotFieldErrors.value = exception.response?.data?.errors || {};
    documentSpotError.value = exception.response?.data?.message || 'No se guardó la evaluación; los datos permanecen para reintentar.';
  } finally { documentSpotBusy.value = false; }
}
async function saveSpotAssessment(line) {
  const lineId = line.order_item_id, form = spotForms.value[lineId];
  if (!draft.value || !form?.rationale.trim() || spotBusy.value[lineId] || documentBusy.value) return;
  spotBusy.value[lineId] = true; spotErrors.value[lineId] = '';
  if (!spotIdempotencyKeys.has(lineId)) spotIdempotencyKeys.set(lineId, randomKey());
  try {
    await api.post(`/billing/electronic-documents/${draft.value.id}/service-lines/${lineId}/spot-assessments`, { document_version: draft.value.version, idempotency_key: spotIdempotencyKeys.get(lineId), outcome: form.outcome, rationale: form.rationale, evidence_reference: form.evidence_reference || null });
    spotIdempotencyKeys.delete(lineId);
    spotForms.value[lineId] = { outcome: 'indeterminate', rationale: '', evidence_reference: '' };
    await loadSpotAssessments(draft.value.id);
    await loadDocumentSpotAssessments(draft.value.id);
    const refreshed = await fetchDraft(draft.value.id); setDraft(refreshed.document); emissionReadiness.value = refreshed.readiness;
  } catch (exception) { if ([409, 422].includes(exception.response?.status)) spotIdempotencyKeys.delete(lineId); spotErrors.value[lineId] = exception.response?.data?.message || 'No se guardó la evaluación; los datos permanecen para reintentar.'; }
  finally { spotBusy.value[lineId] = false; }
}

async function loadElectronicStatus() {
  try { const status = (await api.get('/billing/electronic-invoicing/status')).data.data; electronicEnabled.value = Boolean(status.commercial_enabled); receiptLocalOnly.value = Boolean(status.local_only); }
  catch { electronicEnabled.value = false; }
}
async function refreshReceiptSummaries(page = summaryPagination.value.current_page || 1) {
  const requestId = ++summaryRequestSequence;
  summaryLoading.value = true; summaryError.value = '';
  try {
    const [eligibleResponse, summaryResponse] = await Promise.all([
      api.get('/billing/receipt-summaries/eligible'),
      api.get('/billing/receipt-summaries', { params: { page } }),
    ]);
    if (requestId !== summaryRequestSequence) return;
    eligibleReceipts.value = eligibleResponse.data.data || [];
    summarySetupAvailable.value = Boolean(eligibleResponse.data.meta?.preparation_available);
    summarySetupReasons.value = eligibleResponse.data.meta?.blocking_reasons || [];
    receiptCommunicationMode.value = eligibleResponse.data.meta?.communication_mode || 'local_simulation';
    receiptLocalOnly.value = Boolean(eligibleResponse.data.meta?.local_only);
    receiptSummaries.value = summaryResponse.data.data || [];
    summaryPagination.value = summaryResponse.data.meta || {};
    summaryPage.value = summaryResponse.data.meta?.current_page || 1;
    selectedReceiptIds.value = selectedReceiptIds.value.filter(id => eligibleReceipts.value.some(receipt => receipt.id === id));
    if (activeTab.value === 'summaries') writeUrl();
  } catch (exception) { if (requestId === summaryRequestSequence) summaryError.value = exception.response?.data?.message || 'No se pudieron cargar las boletas elegibles o los resúmenes.'; }
  finally { if (requestId === summaryRequestSequence) summaryLoading.value = false; }
}
function confirmReceiptSummary() {
  if (summaryBusy.value || !electronicEnabled.value || !summarySetupAvailable.value || selectedReceiptIds.value.length === 0) return;
  confirm.require({
    header: receiptCommunicationMode.value === 'sunat_beta' ? 'Confirmar resumen para SUNAT Beta' : 'Preparar resumen diario local',
    message: receiptCommunicationMode.value === 'sunat_beta'
      ? 'Se enviará una vez el ZIP firmado al ambiente de pruebas SUNAT Beta mediante el transporte configurado. No se usará producción. Si la respuesta queda incierta, no habrá reenvío automático.'
      : 'Se incluirán las boletas congeladas en un escenario local simulado; no se enviará ni consultará SUNAT y no se fabricará una CDR. ¿Continuar?',
    acceptLabel: receiptCommunicationMode.value === 'sunat_beta' ? 'Confirmar envío Beta' : 'Incluir en resumen simulado', rejectLabel: 'Cancelar',
    accept: prepareReceiptSummary,
  });
}
async function prepareReceiptSummary() {
  if (summaryBusy.value || !electronicEnabled.value || !summarySetupAvailable.value || selectedReceiptIds.value.length === 0) return;
  summaryBusy.value = true; summaryError.value = '';
  const selected = eligibleReceipts.value.filter(receipt => selectedReceiptIds.value.includes(receipt.id)).map(receipt => ({ id: receipt.id, version: receipt.version }));
  try {
    const response = await api.post('/billing/receipt-summaries', { documents: selected });
    selectedReceiptSummary.value = response.data.data;
    selectedReceiptIds.value = [];
    showSummarySelection.value = false;
    await refreshReceiptSummaries();
    await openReceiptSummary(response.data.data.id);
    await Promise.all([load(pagination.value.current_page || 1), loadDocuments(documentPagination.value.current_page || 1)]);
    toast.add({ severity: receiptCommunicationMode.value === 'sunat_beta' ? 'warn' : 'info', summary: receiptCommunicationMode.value === 'sunat_beta' ? 'Resumen confirmado para Beta' : 'Resumen procesado localmente', detail: response.data.message, life: 7000 });
  } catch (exception) { summaryError.value = exception.response?.data?.message || 'No se confirmó la respuesta. Revisa la misma selección antes de reintentar.'; }
  finally { summaryBusy.value = false; }
}
async function openReceiptSummary(id) {
  summaryBusy.value = true; summaryError.value = '';
  try { selectedReceiptSummary.value = (await api.get(`/billing/receipt-summaries/${id}`)).data.data; }
  catch (exception) { summaryError.value = exception.response?.data?.message || 'No se pudo cargar el resumen.'; }
  finally { summaryBusy.value = false; }
}
async function queryReceiptSummary() {
  if (!selectedReceiptSummary.value || !canQueryReceiptSummary.value || summaryBusy.value || !electronicEnabled.value) return;
  summaryBusy.value = true; summaryError.value = '';
  try {
    const id = selectedReceiptSummary.value.id;
    selectedReceiptSummary.value = (await api.post(`/billing/receipt-summaries/${id}/query`, {})).data.data;
    await Promise.all([refreshReceiptSummaries(), loadDocuments(documentPagination.value.current_page || 1)]);
  } catch (exception) { summaryError.value = exception.response?.data?.message || 'No se pudo completar la consulta del resumen.'; }
  finally { summaryBusy.value = false; }
}
async function downloadReceiptSummary(type) {
  if (!selectedReceiptSummary.value || summaryBusy.value) return;
  summaryBusy.value = true;
  try {
    const response = await api.get(`/billing/receipt-summaries/${selectedReceiptSummary.value.id}/files/${type}`, { responseType: 'blob' });
    const url = URL.createObjectURL(response.data); const link = document.createElement('a'); link.href = url;
    link.download = `SIMULACION-${selectedReceiptSummary.value.document_id}.${type === 'archive' ? 'zip' : 'xml'}`; link.click(); setTimeout(() => URL.revokeObjectURL(url), 0);
  } catch { summaryError.value = 'No se pudo descargar el archivo privado del resumen.'; }
  finally { summaryBusy.value = false; }
}

async function load(page = 1) {
  const requestId = ++listRequestSequence;
  loading.value = true;
  error.value = '';
  try {
    const params = Object.fromEntries(Object.entries({ ...filters, page }).filter(([, value]) => value !== '' && value !== false));
    const response = (await api.get('/billing/orders', { params })).data;
    if (requestId !== listRequestSequence) return;
    rows.value = response.data || [];
    pagination.value = response.meta || {};
    requestPage.value = response.meta?.current_page || 1;
    if (activeTab.value === 'requests') writeUrl();
  } catch (exception) {
    if (requestId === listRequestSequence) error.value = exception.response?.data?.message || 'No se pudo cargar la bandeja.';
  } finally {
    if (requestId === listRequestSequence) loading.value = false;
  }
}
function clear() { Object.assign(filters, { search: '', receipt_type: '', date_from: '', date_to: '', missing_data: false }); load(1); }
async function refreshOrder(id) { detail.value = (await api.get(`/billing/orders/${id}`)).data.data; }
function readPreparationKey(orderId) { try { return pendingPreparationKeys.get(orderId) || sessionStorage.getItem(preparationStorageKey(orderId)) || ''; } catch { return pendingPreparationKeys.get(orderId) || ''; } }
function persistPreparationKey(orderId, key) { pendingPreparationKeys.set(orderId, key); try { sessionStorage.setItem(preparationStorageKey(orderId), key); } catch { /* La clave sigue en memoria para reintentos de esta sesión. */ } }
function clearPreparationKey(orderId) { pendingPreparationKeys.delete(orderId); try { sessionStorage.removeItem(preparationStorageKey(orderId)); } catch { /* El almacenamiento de sesión es opcional. */ } }
function preparationStorageKey(orderId) { return `billing.electronic-document.preparation.${orderId}`; }
function closeDetail() { detailOpen.value = false; detailRequestSequence++; }

async function openDetail(row) {
  const requestId = ++detailRequestSequence;
  detail.value = null; draft.value = null; draftBase.value = null; emissionReadiness.value = null; versionConflict.value = false; conflictEdits.value = null; spotAssessments.value = {}; spotForms.value = {}; spotErrors.value = {}; documentSpotAssessment.value = { status: 'absent', latest: null, history: [] }; documentSpotError.value = ''; documentSpotIdempotencyKey = '';
  preparationKey.value = readPreparationKey(row.id); detailError.value = ''; documentError.value = ''; draftErrors.value = {}; electronicEnabled.value = false;
  detailOpen.value = true; detailLoading.value = true;
  try {
    const [orderResponse, status] = await Promise.all([api.get(`/billing/orders/${row.id}`), api.get('/billing/electronic-invoicing/status')]);
    if (requestId === detailRequestSequence) {
      detail.value = orderResponse.data.data;
      electronicEnabled.value = Boolean(status.data.data.commercial_enabled);
    }
  } catch (exception) {
    if (requestId === detailRequestSequence) detailError.value = exception.response?.data?.message || 'No se pudo cargar el pedido o el estado del módulo.';
  } finally { if (requestId === detailRequestSequence) detailLoading.value = false; }
}
function randomKey() { if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID(); const bytes = new Uint8Array(16); globalThis.crypto.getRandomValues(bytes); bytes[6] = (bytes[6] & 0x0f) | 0x40; bytes[8] = (bytes[8] & 0x3f) | 0x80; const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join(''); return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`; }
function confirmPrepareDraft() { if (documentBusy.value || !electronicEnabled.value || !detail.value?.requested_receipt_type) return; confirm.require({ header: 'Preparar borrador', message: 'Se creará un borrador a partir de los snapshots del pedido. No se emitirá ningún comprobante. ¿Deseas continuar?', acceptLabel: 'Preparar borrador', rejectLabel: 'Cancelar', accept: prepareDraft }); }
async function prepareDraft() {
  if (!detail.value || documentBusy.value || !electronicEnabled.value) return;
  documentBusy.value = true; documentError.value = ''; draftErrors.value = {}; emissionReadiness.value = null;
  const orderId = detail.value.id;
  if (!preparationKey.value) { preparationKey.value = randomKey(); persistPreparationKey(orderId, preparationKey.value); }
  try {
    const response = await api.post(`/billing/orders/${orderId}/electronic-documents`, { preparation_key: preparationKey.value });
    setDraft(response.data.data); preparationKey.value = ''; clearPreparationKey(orderId);
    await Promise.all([loadSpotAssessments(response.data.data.id), loadDocumentSpotAssessments(response.data.data.id)]);
    try { await refreshOrder(orderId); } catch { detailError.value = 'El borrador se preparó; no se pudo actualizar la lista del pedido.'; }
    await loadDocuments(documentPage.value);
    toast.add({ severity: 'success', summary: 'Borrador preparado', detail: 'La solicitud sigue sin estar emitida.', life: 4500 });
  } catch (exception) { documentError.value = exception.response?.data?.message || 'No se confirmó la respuesta. Reintenta desde este pedido para recuperar el mismo borrador.'; }
  finally { documentBusy.value = false; }
}
async function fetchDraft(id) {
  const document = (await api.get(`/billing/electronic-documents/${id}`)).data.data;
  return { document, readiness: document.readiness ?? null };
}
async function openDraft(id) {
  documentBusy.value = true; documentError.value = ''; draftErrors.value = {};
  qaEmailEnabled.value = false; qaEmailRecipients.value = []; qaEmailRecipient.value = ''; qaEmailConfirmed.value = false; qaEmailError.value = ''; qaEmailHistory.value = []; qaEmailHistoryMeta.value = { current_page: 1, last_page: 1, total: 0 }; qaEmailLatestDispatchId.value = null; qaEmailLatestStatus.value = null;
  try { const result = await fetchDraft(id); setDraft(result.document); emissionReadiness.value = result.readiness; versionConflict.value = false; conflictEdits.value = null; await Promise.all([loadSpotAssessments(id), loadDocumentSpotAssessments(id), loadQaEmailHistory()]); }
  catch (exception) { documentError.value = exception.response?.data?.message || 'No se pudo cargar el documento.'; }
  finally { documentBusy.value = false; }
}
function qaStatusLabel(value) { return ({ pending: 'Pendiente', processing: 'Procesando', accepted_by_transport: 'Aceptado por transporte; entrega no confirmada', failed: 'Fallido', uncertain: 'Incierto; sin reintento automático' })[value] || 'Estado no disponible'; }
async function loadQaEmailHistory(page = 1) {
  if (!draft.value) return;
  qaEmailError.value = '';
  try { const [status, history] = await Promise.all([api.get('/billing/electronic-invoicing/status'), api.get(`/billing/electronic-documents/${draft.value.id}/qa-email?page=${page}`)]); qaEmailEnabled.value = Boolean(status.data.data.qa_email_enabled); qaEmailRecipients.value = status.data.data.qa_email_recipients || []; qaEmailHistory.value = history.data.data || []; qaEmailHistoryMeta.value = history.data.meta || qaEmailHistoryMeta.value; if (page === 1) { qaEmailLatestDispatchId.value = qaEmailHistory.value[0]?.id ?? null; qaEmailLatestStatus.value = qaEmailHistory.value[0]?.status ?? null; } }
  catch (exception) { qaEmailError.value = exception.response?.data?.message || 'No se pudo cargar el historial QA.'; }
}
async function requestQaEmail() {
  if (!draft.value || qaEmailBusy.value || !qaEmailEnabled.value || !qaEmailConfirmed.value || !qaEmailRecipient.value) return;
  qaEmailBusy.value = true; qaEmailError.value = '';
  qaEmailConfirmed.value = false;
  try { await api.post(`/billing/electronic-documents/${draft.value.id}/qa-email`, { recipient: qaEmailRecipient.value, request_key: randomKey(), resend_of_id: qaEmailLatestDispatchId.value, confirmed: true }); await loadQaEmailHistory(1); }
  catch (exception) { qaEmailError.value = exception.response?.data?.message || 'No se pudo solicitar el correo; actualiza el historial antes de repetir.'; }
  finally { qaEmailBusy.value = false; }
}
async function loadCurrentDraft() {
  if (!draft.value || !versionConflict.value || documentBusy.value) return;
  const id = draft.value.id; const local = conflictEdits.value;
  documentBusy.value = true;
  try {
    const result = await fetchDraft(id);
    setDraft(result.document);
    await loadSpotAssessments(id);
    await loadDocumentSpotAssessments(id);
    draft.value = { ...result.document, seller: { ...result.document.seller, ...(local?.seller || {}) }, recipient: { ...result.document.recipient, ...(local?.recipient || {}) } };
    emissionReadiness.value = result.readiness; versionConflict.value = false; conflictEdits.value = null; documentError.value = 'Se cargó la versión vigente; tus cambios siguen en el formulario. Revísalos antes de guardar.';
  } catch (exception) { documentError.value = exception.response?.data?.message || 'No se pudo cargar la versión vigente; se conservaron tus cambios.'; }
  finally { documentBusy.value = false; }
}
function confirmIssue() {
  if (!draft.value || !['factura', 'boleta'].includes(draft.value.document_type) || documentBusy.value || !electronicEnabled.value || !emissionReadiness.value?.ready) return;
  const isReceipt = draft.value.document_type === 'boleta';
  confirm.require({
    header: isReceipt ? 'Generar boleta local de prueba' : 'Confirmar emisión de prueba',
    message: isReceipt
      ? 'Se asignará numeración y se congelarán los snapshots solo después de firmar, validar y guardar el XML local. Esta acción no incluirá la boleta en un resumen ni llamará a SUNAT.'
      : 'Se congelará este borrador, se asignará numeración de prueba y se enviará a SUNAT Beta. La respuesta definitiva depende de SOAP/CDR; HTTP 200 por sí solo no significa aceptación.',
    acceptLabel: isReceipt ? 'Generar localmente' : 'Confirmar envío de prueba', rejectLabel: 'Cancelar', accept: issueDraft,
  });
}
function confirmGenerateServicesLocally() {
  if (!draft.value || !serviceLines.value.length || documentBusy.value || !electronicEnabled.value || !localServiceReadiness.value?.ready) return;
  confirm.require({
    header: 'Generar UBL localmente',
    message: 'Se asignará numeración de prueba y se congelarán los snapshots al generar, firmar y validar el XML localmente. No se creará un intento, resumen ni envío y no se contactará SUNAT. ¿Deseas continuar?',
    acceptLabel: 'Generar localmente', rejectLabel: 'Cancelar', accept: generateServicesLocally,
  });
}
function confirmGenerateProductInvoiceLocally() {
  if (!draft.value || draft.value.document_type !== 'factura' || serviceLines.value.length || documentBusy.value || !electronicEnabled.value || !localProductInvoiceReadiness.value?.ready) return;
  confirm.require({
    header: 'Generar factura local de prueba',
    message: 'Se asignará numeración y se congelarán los snapshots únicamente después de firmar, validar y guardar el XML. Esta acción es exclusiva de staging local-only: no crea intentos, outbox ni envíos y no comunica con SUNAT. ¿Deseas continuar?',
    acceptLabel: 'Generar factura local', rejectLabel: 'Cancelar', accept: generateProductInvoiceLocally,
  });
}
async function generateProductInvoiceLocally() {
  if (!draft.value || draft.value.document_type !== 'factura' || serviceLines.value.length || documentBusy.value || !electronicEnabled.value || !localProductInvoiceReadiness.value?.ready) return;
  documentBusy.value = true; documentError.value = '';
  const id = draft.value.id; const orderId = detail.value.id;
  try {
    setDraft((await api.post(`/billing/electronic-documents/${id}/generate-local-product-invoice`, { version: draft.value.version })).data.data);
    emissionReadiness.value = (await api.get(`/billing/electronic-documents/${id}/readiness`)).data.data;
    await refreshOrder(orderId);
    await load(pagination.value.current_page || 1);
    await loadDocuments(documentPage.value);
    toast.add({ severity: 'info', summary: 'Factura generada localmente', detail: 'UBL firmado y validado desde snapshots. No se transmitió ni aceptó en SUNAT.', life: 6000 });
  } catch (exception) {
    documentError.value = exception.response?.data?.message || 'No se pudo generar la factura local. No se reintentó automáticamente.';
    try { const result = await fetchDraft(id); setDraft(result.document); emissionReadiness.value = result.readiness; await refreshOrder(orderId); }
    catch { /* Mantener el documento seleccionado para consultar el mismo resultado. */ }
  } finally { documentBusy.value = false; }
}
async function generateServicesLocally() {
  if (!draft.value || !serviceLines.value.length || documentBusy.value || !electronicEnabled.value || !localServiceReadiness.value?.ready) return;
  documentBusy.value = true; documentError.value = '';
  const id = draft.value.id; const orderId = detail.value.id;
  try {
    setDraft((await api.post(`/billing/electronic-documents/${id}/generate-local-services`, { version: draft.value.version })).data.data);
    emissionReadiness.value = (await api.get(`/billing/electronic-documents/${id}/readiness`)).data.data;
    await refreshOrder(orderId);
    await load(pagination.value.current_page || 1);
    await loadDocuments(documentPage.value);
    toast.add({ severity: 'info', summary: 'Documento generado localmente', detail: 'XML firmado y validado desde snapshots. No se transmitió ni aceptó en SUNAT.', life: 6000 });
  } catch (exception) {
    documentError.value = exception.response?.data?.message || 'No se pudo generar el documento local. No se reintentó automáticamente.';
    try { const result = await fetchDraft(id); setDraft(result.document); emissionReadiness.value = result.readiness; await refreshOrder(orderId); }
    catch { /* Mantener el documento seleccionado para que el operador pueda consultar su estado. */ }
  } finally { documentBusy.value = false; }
}
async function issueDraft() {
  if (!draft.value || !['factura', 'boleta'].includes(draft.value.document_type) || documentBusy.value || !electronicEnabled.value || !emissionReadiness.value?.ready) return;
  documentBusy.value = true; documentError.value = '';
  const id = draft.value.id; const orderId = detail.value.id;
  try {
    setDraft((await api.post(`/billing/electronic-documents/${id}/issue`, { version: draft.value.version })).data.data);
    emissionReadiness.value = (await api.get(`/billing/electronic-documents/${id}/readiness`)).data.data;
    await refreshOrder(orderId);
    await load(pagination.value.current_page || 1);
    await refreshReceiptSummaries();
    await loadDocuments(documentPage.value);
    toast.add({ severity: 'info', summary: draft.value.document_type === 'boleta' ? 'Boleta generada localmente' : 'Envío de prueba procesado', detail: draft.value.document_type === 'boleta' ? 'XML firmado y almacenado. Aún no está incluida en un resumen ni comunicada.' : 'Revisa el estado documental y la respuesta recibida; no se infiere aceptación por el HTTP.', life: 6000 });
  } catch (exception) {
    documentError.value = exception.response?.data?.message || 'No se confirmó la respuesta. Se consultará el mismo documento para comprobar si quedó procesado; no se repetirá el envío automáticamente.';
    try { const result = await fetchDraft(id); setDraft(result.document); emissionReadiness.value = result.readiness; await refreshOrder(orderId); }
    catch { /* El mensaje mantiene al operador en el mismo documento para revisión manual. */ }
  } finally { documentBusy.value = false; }
}
async function downloadFile(type) {
  if (!draft.value || documentBusy.value) return;
  documentBusy.value = true; documentError.value = '';
  try { const response = await api.get(`/billing/electronic-documents/${draft.value.id}/files/${type}`, { responseType: 'blob' }); const url = URL.createObjectURL(response.data); const link = document.createElement('a'); link.href = url; link.download = `${draft.value.document_type === 'boleta' ? 'SIMULACION-' : ''}${draft.value.series || 'document'}-${String(draft.value.document_number || '').padStart(8, '0')}-${type === 'pdf' ? 'PRUEBA.pdf' : `${type}.${type === 'archive' ? 'zip' : 'xml'}`}`; link.click(); setTimeout(() => URL.revokeObjectURL(url), 0); }
  catch { documentError.value = 'No se pudo descargar el archivo privado.'; }
  finally { documentBusy.value = false; }
}
function downloadXml() { return downloadFile('xml'); }
function downloadArchive() { return downloadFile('archive'); }
function downloadCdr() { return downloadFile('cdr'); }
function downloadPdf() { return downloadFile('pdf'); }
async function saveDraft() {
  if (!draft.value || documentBusy.value || !electronicEnabled.value) return;
  documentBusy.value = true; documentError.value = ''; draftErrors.value = {}; versionConflict.value = false; conflictEdits.value = null; emissionReadiness.value = null;
  const id = draft.value.id; const orderId = detail.value.id;
  try {
    setDraft((await api.put(`/billing/electronic-documents/${id}`, { version: draft.value.version, seller: Object.fromEntries(sellerFields.map(field => [field.key, draft.value.seller[field.key] || null])), recipient: Object.fromEntries(recipientFields.map(field => [field.key, draft.value.recipient[field.key] || null])) })).data.data);
    await loadSpotAssessments(id);
    await loadDocumentSpotAssessments(id);
    await refreshOrder(orderId); await loadDocuments(documentPage.value); toast.add({ severity: 'success', summary: 'Borrador actualizado', detail: 'Los cambios se guardaron en la versión vigente.', life: 4500 });
  } catch (exception) {
    versionConflict.value = exception.response?.status === 409;
    if (versionConflict.value) conflictEdits.value = { seller: formChanges(draft.value.seller, draftBase.value?.seller, sellerFields), recipient: formChanges(draft.value.recipient, draftBase.value?.recipient, recipientFields) };
    draftErrors.value = exception.response?.data?.errors || {};
    documentError.value = versionConflict.value ? 'El borrador cambió en otra sesión. Carga la versión vigente para revisar tus cambios antes de guardar.' : exception.response?.data?.message || 'No se pudo guardar el borrador. Tus datos permanecen en el formulario.';
  } finally { documentBusy.value = false; }
}
watch(() => route.fullPath, () => { if (!urlWritePending) restoreUrl(); }, { immediate: true });
onMounted(() => { loadElectronicStatus(); if (activeTab.value !== 'summaries') refreshReceiptSummaries(summaryPage.value); });
</script>

<style scoped>
.field{min-height:2.75rem;width:100%;border:1px solid #cbd5e1;border-radius:.625rem;background:#fff;padding:.625rem .75rem;color:#0f172a}.field:focus-visible{outline:2px solid #2563eb;outline-offset:2px}.field[aria-invalid="true"]{border-color:#b91c1c}.label{font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:#64748b}.label+dd{margin-top:.25rem;overflow-wrap:anywhere;color:#0f172a}
</style>
