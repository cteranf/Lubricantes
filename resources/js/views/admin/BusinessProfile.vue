<template>
    <AdminLayout>
        <main class="mx-auto max-w-6xl space-y-6" aria-labelledby="business-profile-title">
            <AdminPageHeader eyebrow="ADMINISTRACIÓN" title="Datos del negocio" title-id="business-profile-title" description="Mantén la identidad del vendedor de esta instalación para futuros documentos comerciales.">
            </AdminPageHeader>

            <div v-if="loading" class="rounded-2xl border border-slate-200 bg-white p-12 text-center text-slate-600" role="status">
                <i class="pi pi-spin pi-spinner mr-2" aria-hidden="true"></i>Cargando datos del negocio…
            </div>
            <section v-else-if="loadError" class="rounded-2xl border border-red-200 bg-red-50 p-5 text-red-900" role="alert">
                <p class="font-bold">No se pudieron cargar los datos del negocio</p>
                <p class="mt-1 text-sm">{{ loadError }}</p>
                <Button class="mt-3" label="Reintentar" severity="secondary" outlined @click="load" />
            </section>
            <form v-else class="space-y-6" @submit.prevent="save">
                <p v-if="formError" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">{{ formError }}</p>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="identity-heading">
                    <div class="mb-5 border-b border-slate-100 pb-4">
                        <h2 id="identity-heading" class="text-lg font-bold text-slate-900">Identidad del negocio</h2>
                        <p class="mt-1 text-sm text-slate-600">Los campos son opcionales durante la configuración progresiva.</p>
                    </div>
                    <div class="grid gap-5 md:grid-cols-2">
                        <FieldInput class="form-control" v-model="form.commercial_name" label="Nombre comercial" :error="fieldError('commercial_name')" autocomplete="organization" />
                        <FieldInput v-model="form.legal_name" label="Razón social o nombre legal" :error="fieldError('legal_name')" autocomplete="organization" />
                        <div>
                            <label for="tax-id-type" class="mb-1.5 block text-sm font-semibold text-slate-700">Tipo de identificación tributaria</label>
                            <select id="tax-id-type" v-model="form.tax_id_type" class="form-control">
                                <option value="">Sin configurar</option><option value="RUC">RUC (Perú)</option>
                            </select>
                            <p v-if="fieldError('tax_id_type')" class="field-error">{{ fieldError('tax_id_type') }}</p>
                        </div>
                        <div>
                            <label for="tax-id-number" class="mb-1.5 block text-sm font-semibold text-slate-700">Número de identificación tributaria</label>
                            <input id="tax-id-number" v-model="form.tax_id_number" type="text" inputmode="numeric" maxlength="32" autocomplete="off" class="form-control" :aria-invalid="Boolean(fieldError('tax_id_number'))">
                            <p class="mt-1 text-xs text-slate-500">El RUC se conserva como texto. La comprobación de formato es local y no consulta SUNAT.</p>
                            <p v-if="fieldError('tax_id_number')" class="field-error">{{ fieldError('tax_id_number') }}</p>
                        </div>
                        <div>
                            <label for="country-code" class="mb-1.5 block text-sm font-semibold text-slate-700">País</label>
                            <select id="country-code" v-model="form.country_code" class="form-control"><option value="PE">Perú</option></select>
                            <p v-if="fieldError('country_code')" class="field-error">{{ fieldError('country_code') }}</p>
                        </div>
                    </div>
                </section>

                <section class="rounded-2xl border border-blue-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="tax-regime-heading">
                    <div class="mb-5 border-b border-slate-100 pb-4">
                        <h2 id="tax-regime-heading" class="text-lg font-bold text-slate-900">Régimen tributario declarado</h2>
                        <p class="mt-1 text-sm text-slate-600">Registra la declaración del negocio y su vigencia. La aplicación no verifica su elegibilidad tributaria.</p>
                    </div>
                    <p v-if="taxProfileMessage" class="mb-4 rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-900" role="status">{{ taxProfileMessage }}</p>
                    <div v-if="taxProfileError" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert">
                        <p>{{ taxProfileError }}</p>
                        <Button type="button" class="mt-3" label="Reintentar" severity="secondary" outlined :disabled="taxProfileSaving" @click="loadTaxProfile()" />
                    </div>
                    <div v-else-if="taxProfileLoading" class="rounded-xl bg-slate-50 p-5 text-sm text-slate-600" role="status">Cargando perfil e historial…</div>
                    <div v-else>
                        <div class="rounded-xl border p-4" :class="taxProfile.effective_profile ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-slate-50'" aria-live="polite">
                            <template v-if="taxProfile.effective_profile">
                                <p class="font-semibold text-slate-900">{{ regimeLabel(taxProfile.effective_profile.regime_code) }} · declarado desde {{ taxProfile.effective_profile.effective_from }}</p>
                                <p v-if="taxProfile.effective_profile.profile_context_label" class="mt-1 text-xs font-bold text-amber-800">{{ taxProfile.effective_profile.profile_context_label }}</p>
                                <p class="mt-1 text-sm font-semibold text-amber-900">Elegibilidad pendiente de revisión contable.</p>
                            </template>
                            <template v-else>
                                <p class="font-semibold text-slate-900">No existe un perfil tributario vigente.</p>
                                <p v-if="taxProfile.upcoming_event" class="mt-1 text-sm text-slate-700">Hay un cambio programado para {{ taxProfile.upcoming_event.effective_from }}.</p>
                                <p v-else class="mt-1 text-sm text-slate-700">No se asigna un régimen automáticamente a instalaciones existentes.</p>
                            </template>
                            <p class="mt-2 text-xs text-slate-700">Registrar un régimen no valida la elegibilidad, no cambia impuestos ni habilita boletas, facturas o emisión electrónica. Zona horaria para fechas: {{ taxProfile.business_timezone }}.</p>
                        </div>

                        <div class="mt-5 grid gap-4 sm:grid-cols-2">
                            <div v-if="taxProfile.current_version > 0">
                                <label for="tax-profile-action" class="mb-1.5 block text-sm font-semibold text-slate-700">Acción</label>
                                <select id="tax-profile-action" v-model="taxProfileForm.action" class="form-control" :disabled="taxProfileSaving">
                                    <option value="declared">Declarar o cambiar régimen</option>
                                    <option value="withdrawn">Registrar retiro de la declaración</option>
                                </select>
                            </div>
                            <div v-else>
                                <label for="tax-profile-regime" class="mb-1.5 block text-sm font-semibold text-slate-700">Régimen declarado</label>
                                <select id="tax-profile-regime" v-model="taxProfileForm.regime_code" class="form-control" :aria-invalid="Boolean(taxProfileFieldError('regime_code'))" :disabled="taxProfileSaving">
                                    <option value="">Selecciona un régimen</option>
                                    <option value="nrus">Nuevo RUS (NRUS)</option>
                                    <option value="rer">Régimen Especial de Renta (RER)</option>
                                    <option value="rmt">Régimen MYPE Tributario (RMT)</option>
                                    <option value="general">Régimen General</option>
                                </select>
                                <p v-if="taxProfileFieldError('regime_code')" class="field-error">{{ taxProfileFieldError('regime_code') }}</p>
                            </div>
                            <div v-if="taxProfile.current_version > 0 && taxProfileForm.action === 'declared'">
                                <label for="tax-profile-regime-change" class="mb-1.5 block text-sm font-semibold text-slate-700">Régimen declarado</label>
                                <select id="tax-profile-regime-change" v-model="taxProfileForm.regime_code" class="form-control" :aria-invalid="Boolean(taxProfileFieldError('regime_code'))" :disabled="taxProfileSaving">
                                    <option value="">Selecciona un régimen</option>
                                    <option value="nrus">Nuevo RUS (NRUS)</option>
                                    <option value="rer">Régimen Especial de Renta (RER)</option>
                                    <option value="rmt">Régimen MYPE Tributario (RMT)</option>
                                    <option value="general">Régimen General</option>
                                </select>
                                <p v-if="taxProfileFieldError('regime_code')" class="field-error">{{ taxProfileFieldError('regime_code') }}</p>
                            </div>
                            <div>
                                <label for="tax-profile-effective-from" class="mb-1.5 block text-sm font-semibold text-slate-700">Fecha efectiva desde</label>
                                <input id="tax-profile-effective-from" v-model="taxProfileForm.effective_from" type="date" class="form-control" :aria-invalid="Boolean(taxProfileFieldError('effective_from'))" :disabled="taxProfileSaving">
                                <p class="mt-1 text-xs text-slate-500">Primera declaración: fecha real indicada por el negocio. Versiones posteriores: hoy o fecha futura, sin retroactividad.</p>
                                <p v-if="taxProfileFieldError('effective_from')" class="field-error">{{ taxProfileFieldError('effective_from') }}</p>
                            </div>
                            <div>
                                <label for="tax-profile-context" class="mb-1.5 block text-sm font-semibold text-slate-700">Contexto del registro</label>
                                <select id="tax-profile-context" v-model="taxProfileForm.profile_context" class="form-control" :aria-invalid="Boolean(taxProfileFieldError('profile_context'))" :disabled="taxProfileSaving">
                                    <option value="">Declaración registrada por el negocio</option>
                                    <option value="synthetic_qa">Escenario sintético de QA</option>
                                </select>
                                <p v-if="taxProfileForm.profile_context === 'synthetic_qa'" class="mt-1 rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs font-semibold text-amber-900">{{ syntheticQaLabel }}. Solo se admite en staging con generación local-only activa; no representa un régimen real.</p>
                                <p v-if="taxProfileFieldError('profile_context')" class="field-error">{{ taxProfileFieldError('profile_context') }}</p>
                            </div>
                            <div v-if="taxProfile.current_version > 0">
                                <label for="tax-profile-reason" class="mb-1.5 block text-sm font-semibold text-slate-700">Motivo del cambio</label>
                                <select id="tax-profile-reason" v-model="taxProfileForm.reason_code" class="form-control" :disabled="taxProfileSaving">
                                    <option v-if="taxProfileForm.action === 'withdrawn'" value="withdrawal">Retiro de declaración</option>
                                    <template v-else>
                                        <option value="regime_change">Cambio declarado</option>
                                        <option value="correction">Corrección prospectiva</option>
                                    </template>
                                </select>
                            </div>
                        </div>
                        <p v-if="taxProfileFormError" class="mt-3 text-sm text-red-700" role="alert">{{ taxProfileFormError }}</p>
                        <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:justify-end">
                            <Button v-if="taxProfileConflict" type="button" label="Recargar versión vigente" severity="secondary" outlined :disabled="taxProfileSaving" @click="reloadTaxProfileAfterConflict" />
                            <Button type="button" :label="taxProfileSaving ? 'Guardando…' : 'Registrar versión'" icon="pi pi-history" :loading="taxProfileSaving" :disabled="taxProfileSaving || taxProfileConfirmationPending || taxProfileLoading || Boolean(taxProfileError)" @click="saveTaxProfileVersion" />
                        </div>

                        <div class="mt-7 border-t border-slate-100 pt-5">
                            <h3 class="font-semibold text-slate-900">Historial de declaraciones</h3>
                            <p v-if="taxProfileHistory.total === 0" class="mt-2 text-sm text-slate-600">Todavía no hay versiones registradas.</p>
                            <ol v-else class="mt-3 space-y-3">
                                <li v-for="item in taxProfileHistory.data" :key="item.id" class="rounded-xl border border-slate-200 p-4">
                                    <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                                        <p class="font-semibold text-slate-900">{{ item.action === 'withdrawn' ? 'Retiro de declaración' : regimeLabel(item.regime_code) }}</p>
                                        <span class="w-fit rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">{{ taxProfileStatusLabel(item.status) }}</span>
                                    </div>
                                    <p class="mt-1 text-sm text-slate-700">Efectiva desde {{ item.effective_from }}<span v-if="item.effective_until"> hasta {{ item.effective_until }}</span> · versión {{ item.version }}</p>
                                    <p v-if="item.profile_context_label" class="mt-1 text-xs font-bold text-amber-800">{{ item.profile_context_label }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ reasonLabel(item.reason_code) }} · Registró {{ item.actor?.name ?? 'Usuario no disponible' }} · {{ formatAuditDate(item.recorded_at) }}</p>
                                    <p v-if="item.eligibility_status === 'pending_review'" class="mt-1 text-xs font-medium text-amber-800">Elegibilidad pendiente de revisión</p>
                                </li>
                            </ol>
                            <div v-if="taxProfileHistory.last_page > 1" class="mt-4 flex items-center justify-between gap-3">
                                <Button type="button" label="Anterior" severity="secondary" outlined size="small" :disabled="taxProfileHistory.current_page <= 1 || taxProfileLoading" @click="loadTaxProfile(taxProfileHistory.current_page - 1, true)" />
                                <span class="text-sm text-slate-600">Página {{ taxProfileHistory.current_page }} de {{ taxProfileHistory.last_page }}</span>
                                <Button type="button" label="Siguiente" severity="secondary" outlined size="small" :disabled="taxProfileHistory.current_page >= taxProfileHistory.last_page || taxProfileLoading" @click="loadTaxProfile(taxProfileHistory.current_page + 1, true)" />
                            </div>
                        </div>
                    </div>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="contact-heading">
                    <div class="mb-5 border-b border-slate-100 pb-4">
                        <h2 id="contact-heading" class="text-lg font-bold text-slate-900">Dirección y contacto</h2>
                    </div>
                    <div class="grid gap-5 md:grid-cols-2">
                        <div class="md:col-span-2"><FieldInput v-model="form.fiscal_address" label="Dirección fiscal" :error="fieldError('fiscal_address')" autocomplete="street-address" /></div>
                        <FieldInput v-model="form.contact_email" label="Correo de contacto" type="email" :error="fieldError('contact_email')" autocomplete="email" />
                        <FieldInput v-model="form.contact_phone" label="Teléfono de contacto" type="tel" :error="fieldError('contact_phone')" autocomplete="tel" />
                    </div>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="logo-heading">
                    <div class="mb-5 border-b border-slate-100 pb-4">
                        <h2 id="logo-heading" class="text-lg font-bold text-slate-900">Logo</h2>
                        <p class="mt-1 text-sm text-slate-600">JPEG, PNG o WebP; máximo {{ logoLimitText }} y dimensiones de hasta {{ logoLimits.max_width }} × {{ logoLimits.max_height }} px. La imagen se guarda en el almacenamiento público para usos de marca.</p>
                    </div>
                    <div class="flex flex-col gap-5 sm:flex-row sm:items-center">
                        <div class="flex h-32 w-48 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <img v-if="previewUrl" :src="previewUrl" alt="Vista previa del logo del negocio" class="max-h-full max-w-full object-contain">
                            <span v-else class="text-sm text-slate-400">Sin logo</span>
                        </div>
                        <div class="space-y-3">
                            <label for="business-logo" class="block text-sm font-semibold text-slate-700">Seleccionar un logo</label>
                            <input id="business-logo" type="file" accept="image/jpeg,image/png,image/webp" class="block w-full max-w-md text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-blue-50 file:px-4 file:py-2 file:font-semibold file:text-blue-800 hover:file:bg-blue-100" @change="selectLogo">
                            <p v-if="fieldError('logo')" class="field-error">{{ fieldError('logo') }}</p>
                            <button v-if="localLogo" type="button" class="text-sm font-semibold text-slate-700 underline" @click="clearLocalLogo">Retirar vista previa nueva</button>
                            <button v-else-if="form.logo_url && !removeLogo" type="button" class="text-sm font-semibold text-red-700 underline" @click="removeSavedLogo">Eliminar logo guardado</button>
                            <p v-if="removeLogo" class="text-sm text-amber-800" role="status">El logo guardado se eliminará al guardar.</p>
                        </div>
                    </div>
                </section>

                <section class="rounded-2xl border border-blue-100 bg-blue-50 p-5 sm:p-7" aria-labelledby="operational-heading">
                    <h2 id="operational-heading" class="text-lg font-bold text-slate-900">Configuración operativa de consulta</h2>
                    <p class="mt-1 text-sm text-slate-600">Estos valores se muestran desde la configuración vigente; no se editan en esta ficha.</p>
                    <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div class="rounded-xl bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Moneda</dt><dd class="mt-1 font-semibold text-slate-900">{{ operational.currency }}</dd><dd class="text-xs text-slate-500">Origen: {{ operational.currency_source }}</dd></div>
                        <div class="rounded-xl bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Zona horaria</dt><dd class="mt-1 font-semibold text-slate-900">{{ operational.timezone }}</dd><dd class="text-xs text-slate-500">Origen: {{ operational.timezone_source }}</dd></div>
                    </dl>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="receipt-settings-heading">
                    <div class="mb-4 border-b border-slate-100 pb-4"><h2 id="receipt-settings-heading" class="text-lg font-bold text-slate-900">Documentos que se pueden solicitar</h2><p class="mt-1 text-sm text-slate-600">Habilitar un documento permite que el cliente lo solicite durante la compra. No significa que se emita automáticamente.</p></div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="flex min-h-14 items-center gap-3 rounded-xl border p-4" :class="receiptSettings.boleta_enabled ? 'border-blue-300 bg-blue-50' : 'border-slate-200'"><input v-model="receiptSettings.boleta_enabled" type="checkbox" :disabled="receiptSettings.boleta_enabled && !receiptSettings.factura_enabled" class="h-5 w-5 accent-blue-700"><span><b>Boleta de venta</b><span class="block text-xs text-slate-500">Habilitada por defecto</span></span></label>
                        <label class="flex min-h-14 items-center gap-3 rounded-xl border p-4" :class="receiptSettings.factura_enabled ? 'border-blue-300 bg-blue-50' : 'border-slate-200'"><input v-model="receiptSettings.factura_enabled" type="checkbox" :disabled="receiptSettings.factura_enabled && !receiptSettings.boleta_enabled" class="h-5 w-5 accent-blue-700"><span><b>Factura</b><span class="block text-xs text-slate-500">Deshabilitada por defecto</span></span></label>
                    </div>
                    <label class="mt-4 block max-w-md text-sm font-semibold text-slate-700">Documento inicial del checkout<select v-model="receiptSettings.default_receipt_type" class="form-control mt-1"><option v-if="receiptSettings.boleta_enabled" value="boleta">Boleta de venta</option><option v-if="receiptSettings.factura_enabled" value="factura">Factura</option></select></label>
                    <p v-if="fieldError('boleta_enabled') || fieldError('default_receipt_type')" class="field-error">{{ fieldError('boleta_enabled') || fieldError('default_receipt_type') }}</p>
                </section>

                <section class="rounded-2xl border border-amber-200 bg-amber-50 p-5" aria-labelledby="pending-heading">
                    <h2 id="pending-heading" class="font-bold text-amber-950">Información pendiente</h2>
                    <p v-if="pendingFields.length === 0" class="mt-1 text-sm text-amber-900">La ficha tiene completos los datos identificados para esta etapa.</p>
                    <ul v-else class="mt-2 grid gap-1 text-sm text-amber-900 sm:grid-cols-2"><li v-for="item in pendingFields" :key="item.field">• {{ item.label }}</li></ul>
                </section>
                <section class="rounded-2xl border border-slate-200 bg-slate-50 p-5" aria-labelledby="electronic-invoice-heading">
                    <h2 id="electronic-invoice-heading" class="text-lg font-bold text-slate-900">Facturación electrónica</h2>
                    <p class="mt-2 text-sm text-slate-700">Módulo comercial: <strong>{{ electronicInvoicing.enabled ? 'habilitado' : 'no habilitado' }}</strong>.</p>
                    <p class="mt-1 text-xs text-slate-600">Esta disponibilidad es informativa y no se puede cambiar desde Datos del negocio. La configuración operativa está en el módulo administrativo.</p>
                    <router-link to="/admin/electronic-invoicing" class="mt-3 inline-flex rounded-lg text-sm font-bold text-blue-700 underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">Abrir configuración operativa</router-link>
                </section>

                <div class="flex justify-end">
                    <Button type="submit" label="Guardar datos del negocio" icon="pi pi-save" :loading="saving" :disabled="saving" class="w-full sm:w-auto" />
                </div>
            </form>
        </main>
    </AdminLayout>
</template>

<script setup>
import { computed, defineComponent, h, onBeforeUnmount, reactive, ref, watch } from 'vue';
import Button from 'primevue/button';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';
import AdminLayout from '@/layouts/AdminLayout.vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import api from '@/api';

const FieldInput = defineComponent({
    inheritAttrs: false,
    props: { modelValue: { type: String, default: '' }, label: { type: String, required: true }, error: { type: String, default: '' }, type: { type: String, default: 'text' }, autocomplete: { type: String, default: 'off' } },
    emits: ['update:modelValue'],
    setup(props, { emit, attrs }) {
        const id = `business-${props.label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
        return () => h('div', [
            h('label', { for: id, class: 'mb-1.5 block text-sm font-semibold text-slate-700' }, props.label),
            h('input', { ...attrs, id, type: props.type, autocomplete: props.autocomplete, value: props.modelValue, class: ['form-control', attrs.class], 'aria-invalid': Boolean(props.error), onInput: event => emit('update:modelValue', event.target.value) }),
            props.error ? h('p', { class: 'field-error' }, props.error) : null,
        ]);
    },
});

const loading = ref(true);
const saving = ref(false);
const confirm = useConfirm();
const toast = useToast();
const loadError = ref('');
const formError = ref('');
const errors = ref({});
const form = reactive({ id: null, commercial_name: '', legal_name: '', tax_id_type: 'RUC', tax_id_number: '', country_code: 'PE', fiscal_address: '', contact_email: '', contact_phone: '', logo_url: null });
const receiptSettings = reactive({ boleta_enabled: true, factura_enabled: false, default_receipt_type: 'boleta' });
const operational = reactive({ currency: 'PEN', currency_source: 'config/payment.php', timezone: 'UTC', timezone_source: 'config/app.php' });
const logoLimits = reactive({ max_kilobytes: 2048, max_width: 4000, max_height: 2500 });
const logoLimitText = computed(() => `${logoLimits.max_kilobytes / 1024} MB`);
const pendingFields = ref([]);
const electronicInvoicing = ref({ enabled: false });
const localLogo = ref(null);
const localObjectUrl = ref('');
const removeLogo = ref(false);
const previewUrl = computed(() => localObjectUrl.value || (removeLogo.value ? '' : form.logo_url) || '');
const taxProfileLoading = ref(true);
const taxProfileSaving = ref(false);
const taxProfileConfirmationPending = ref(false);
const taxProfileError = ref('');
const taxProfileFormError = ref('');
const taxProfileMessage = ref('');
const taxProfileConflict = ref(false);
const taxProfileFieldErrors = ref({});
const taxProfile = reactive({ declaration_status: 'unconfigured', eligibility_status: 'not_assessed', effective_profile: null, effective_event: null, upcoming_event: null, current_version: 0, business_timezone: 'UTC', capabilities: {} });
const taxProfileHistory = reactive({ data: [], current_page: 1, last_page: 1, per_page: 10, total: 0 });
const syntheticQaLabel = 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL';
const taxProfileForm = reactive({ action: 'declared', regime_code: '', effective_from: '', reason_code: 'initial_declaration', profile_context: '', expected_version: 0 });
const taxProfileIdempotencyKey = ref(createIdempotencyKey());

function setPayload(payload) {
    const data = payload?.data ?? {};
    const profile = data.profile ?? {};
    Object.assign(form, { id: profile.id ?? null, commercial_name: profile.commercial_name ?? '', legal_name: profile.legal_name ?? '', tax_id_type: profile.tax_id_type ?? data.defaults?.tax_id_type ?? 'RUC', tax_id_number: profile.tax_id_number ?? '', country_code: profile.country_code ?? data.defaults?.country_code ?? 'PE', fiscal_address: profile.fiscal_address ?? '', contact_email: profile.contact_email ?? '', contact_phone: profile.contact_phone ?? '', logo_url: profile.logo_url ?? null });
    Object.assign(receiptSettings, data.receipt_settings ?? {});
    Object.assign(operational, data.operational_settings ?? {});
    Object.assign(logoLimits, data.logo_limits ?? {});
    pendingFields.value = data.pending_fields ?? [];
    electronicInvoicing.value = data.electronic_invoicing ?? { enabled: false };
    removeLogo.value = false;
}
async function load() {
    loading.value = true; loadError.value = '';
    try { setPayload((await api.get('/admin/business-profile')).data); }
    catch { loadError.value = 'Verifica tu conexión e inténtalo nuevamente.'; }
    finally { loading.value = false; }
}
function businessToday(timezone) {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone: timezone || 'UTC', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
    return `${parts.find(part => part.type === 'year')?.value}-${parts.find(part => part.type === 'month')?.value}-${parts.find(part => part.type === 'day')?.value}`;
}
function createIdempotencyKey() {
    return globalThis.crypto?.randomUUID?.() ?? 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, char => {
        const random = Math.random() * 16 | 0;
        return (char === 'x' ? random : (random & 3 | 8)).toString(16);
    });
}
async function loadTaxProfile(page = 1, preserveForm = false) {
    taxProfileLoading.value = true;
    taxProfileError.value = '';
    try {
        const response = await api.get('/admin/business-tax-profile', { params: { page, per_page: 10 } });
        const data = response.data?.data ?? {};
        Object.assign(taxProfile, data);
        Object.assign(taxProfileHistory, data.history ?? { data: [], current_page: 1, last_page: 1, per_page: 10, total: 0 });
        if (preserveForm) {
            taxProfileForm.expected_version = taxProfile.current_version;
        } else {
            taxProfileForm.action = 'declared';
            taxProfileForm.regime_code = '';
            taxProfileForm.effective_from = businessToday(taxProfile.business_timezone);
            taxProfileForm.reason_code = taxProfile.current_version === 0 ? 'initial_declaration' : 'regime_change';
            taxProfileForm.profile_context = '';
            taxProfileForm.expected_version = taxProfile.current_version;
            taxProfileIdempotencyKey.value = createIdempotencyKey();
        }
    } catch {
        taxProfileError.value = 'No se pudo cargar el perfil tributario. Inténtalo nuevamente.';
    } finally {
        taxProfileLoading.value = false;
    }
}
function taxProfileFieldError(field) { return taxProfileFieldErrors.value[field]?.[0] ?? ''; }
function regimeLabel(code) {
    return ({ nrus: 'Nuevo RUS (NRUS)', rer: 'Régimen Especial de Renta (RER)', rmt: 'Régimen MYPE Tributario (RMT)', general: 'Régimen General' })[code] ?? 'Régimen no disponible';
}
function reasonLabel(code) {
    return ({ initial_declaration: 'Declaración inicial', regime_change: 'Cambio declarado', correction: 'Corrección prospectiva', withdrawal: 'Retiro de declaración' })[code] ?? 'Motivo no disponible';
}
function taxProfileStatusLabel(status) {
    return ({ effective: 'Vigente', scheduled: 'Programado', superseded: 'Reemplazado', withdrawn: 'Retirado' })[status] ?? 'Registrado';
}
function formatAuditDate(value) {
    if (!value) return 'fecha no disponible';
    return new Intl.DateTimeFormat('es-PE', { dateStyle: 'medium', timeStyle: 'short', timeZone: taxProfile.business_timezone }).format(new Date(value));
}
function saveTaxProfileVersion() {
    if (taxProfileSaving.value || taxProfileConfirmationPending.value) return;
    const needsConfirmation = taxProfileForm.action === 'withdrawn' || taxProfileForm.reason_code === 'correction';
    if (!needsConfirmation) {
        void submitTaxProfileVersion();
        return;
    }

    taxProfileConfirmationPending.value = true;
    confirm.require({
        header: 'Confirmar nueva versión tributaria',
        message: taxProfileForm.action === 'withdrawn'
            ? `¿Registrar el retiro de la declaración con vigencia desde ${taxProfileForm.effective_from}? El historial se conservará.`
            : `¿Registrar esta corrección prospectiva con vigencia desde ${taxProfileForm.effective_from}? La versión anterior permanecerá en el historial.`,
        acceptLabel: 'Registrar versión',
        rejectLabel: 'Volver a revisar',
        accept: () => {
            taxProfileConfirmationPending.value = false;
            void submitTaxProfileVersion();
        },
        reject: () => { taxProfileConfirmationPending.value = false; },
        onHide: () => { taxProfileConfirmationPending.value = false; },
    });
}

async function submitTaxProfileVersion() {
    if (taxProfileSaving.value) return;
    taxProfileSaving.value = true;
    taxProfileFormError.value = '';
    taxProfileFieldErrors.value = {};
    taxProfileConflict.value = false;
    taxProfileMessage.value = '';
    const payload = {
        action: taxProfileForm.action,
        regime_code: taxProfileForm.action === 'declared' ? taxProfileForm.regime_code : null,
        effective_from: taxProfileForm.effective_from,
        reason_code: taxProfileForm.reason_code,
        profile_context: taxProfileForm.profile_context || null,
        expected_version: taxProfileForm.expected_version,
        idempotency_key: taxProfileIdempotencyKey.value,
    };
    try {
        const response = await api.post('/admin/business-tax-profile/versions', payload);
        taxProfileMessage.value = response.data?.message ?? 'La declaración tributaria se guardó para revisión.';
        await loadTaxProfile(1, true);
        taxProfileForm.action = 'declared';
        taxProfileForm.regime_code = '';
        taxProfileForm.effective_from = businessToday(taxProfile.business_timezone);
        taxProfileForm.reason_code = 'regime_change';
        taxProfileForm.profile_context = '';
        taxProfileForm.expected_version = taxProfile.current_version;
        taxProfileIdempotencyKey.value = createIdempotencyKey();
    } catch (error) {
        const status = error.response?.status;
        const errors = error.response?.data?.errors;
        if (status === 422 && errors) {
            taxProfileFieldErrors.value = errors;
            taxProfileFormError.value = errors.request?.[0] ?? 'Revisa los campos indicados y vuelve a intentarlo.';
        } else if (status === 409) {
            taxProfileConflict.value = true;
            taxProfileFormError.value = error.response?.data?.message ?? 'El perfil cambió. Recarga la versión vigente antes de volver a guardar.';
        } else {
            taxProfileFormError.value = 'No se pudo guardar la declaración. Puedes reintentar sin perder los datos.';
        }
    } finally {
        taxProfileSaving.value = false;
    }
}
async function reloadTaxProfileAfterConflict() {
    const formSnapshot = { ...taxProfileForm };
    await loadTaxProfile(1, true);
    Object.assign(taxProfileForm, formSnapshot, { expected_version: taxProfile.current_version });
    taxProfileIdempotencyKey.value = createIdempotencyKey();
    taxProfileConflict.value = false;
    taxProfileFormError.value = 'Se cargó la versión vigente. Revisa tu declaración y vuelve a guardarla si corresponde.';
}
function fieldError(field) { return errors.value[field]?.[0] ?? ''; }
function selectLogo(event) {
    const selected = event.target.files?.[0] ?? null;
    revokePreview();
    localLogo.value = selected;
    localObjectUrl.value = selected ? URL.createObjectURL(selected) : '';
    removeLogo.value = false;
    errors.value = { ...errors.value, logo: undefined };
}
function revokePreview() { if (localObjectUrl.value) URL.revokeObjectURL(localObjectUrl.value); localObjectUrl.value = ''; }
function clearLocalLogo() { revokePreview(); localLogo.value = null; const input = document.getElementById('business-logo'); if (input) input.value = ''; }
function removeSavedLogo() { removeLogo.value = true; form.logo_url = null; }
async function save() {
    if (saving.value) return;
    saving.value = true; formError.value = ''; errors.value = {};
    const body = new FormData();
    for (const key of ['commercial_name', 'legal_name', 'tax_id_type', 'tax_id_number', 'country_code', 'fiscal_address', 'contact_email', 'contact_phone']) body.append(key, form[key] ?? '');
    for (const key of ['boleta_enabled', 'factura_enabled']) body.append(key, receiptSettings[key] ? '1' : '0');
    body.append('default_receipt_type', receiptSettings.default_receipt_type);
    if (localLogo.value) body.append('logo', localLogo.value);
    if (removeLogo.value) body.append('remove_logo', '1');
    body.append('_method', 'PUT');
    try {
        const response = await api.post('/admin/business-profile', body);
        setPayload(response.data);
        clearLocalLogo();
        toast.add({ severity: 'success', summary: 'Datos del negocio guardados', detail: response.data.message ?? 'Los cambios se guardaron correctamente.', life: 4000 });
    } catch (error) {
        if (error.response?.status === 422 && error.response.data?.errors) {
            errors.value = error.response.data.errors;
            formError.value = errors.value.request?.[0] ?? '';
        } else formError.value = 'No se pudieron guardar los datos. Revisa tu conexión e inténtalo nuevamente.';
    } finally { saving.value = false; }
}
onBeforeUnmount(revokePreview);
loadTaxProfile();
watch(() => taxProfileForm.action, action => {
    taxProfileForm.reason_code = action === 'withdrawn' ? 'withdrawal' : (taxProfile.current_version === 0 ? 'initial_declaration' : 'regime_change');
});
watch(() => [receiptSettings.boleta_enabled, receiptSettings.factura_enabled], ([boleta, factura]) => {
    if (receiptSettings.default_receipt_type === 'boleta' && !boleta && factura) receiptSettings.default_receipt_type = 'factura';
    if (receiptSettings.default_receipt_type === 'factura' && !factura && boleta) receiptSettings.default_receipt_type = 'boleta';
});
load();
</script>

<style scoped>
:deep(.form-control) { width: 100%; border: 1px solid #cbd5e1; border-radius: .75rem; padding: .7rem .85rem; font-size: .9rem; color: #0f172a; background: white; }
:deep(.form-control:focus) { outline: 2px solid #1d4ed8; outline-offset: 2px; }
.field-error { margin-top: .35rem; color: #b91c1c; font-size: .8rem; }
</style>
