<script setup>

import {Head, Link} from "@inertiajs/vue3";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import ApplicationHeader from "@/Components/ApplicationHeader.vue";
import ApplicationContainer from "@/Components/ApplicationContainer.vue";
import {useForm} from "@inertiajs/vue3";
import Table from "@/Components/Table/Table.vue";
import {__} from "@/extComponents/Translations";
import FormModJobs from "@/Components/FormModJobs.vue";
import {useModJobsValidation} from "@/Composables/useModJobsValidation";
import {useCustomerLock} from "@/Composables/useCustomerLock";
import {computed, ref, watch} from "vue";
import {isArray} from "es-toolkit/compat";
import ItemData from "@/PagesComponents/Dashboard/ItemData.vue";

const props = defineProps({

    data: Object,
    error: String,
    saveRedirect: String,

});

const dataForm = Object.fromEntries(Object.entries(props.data).map((v) => {
    return props.data ? v : '';
}));

const form = useForm(dataForm);

let save_redirect = ref(true);

useModJobsValidation(form);

const {lost: lockLost} = useCustomerLock(form, () => props.data);

async function submit() {
    // Verifico se sono stati compilati tutti i campi
    /*if (!await validateHasError()) {

        await form.post(route(
            form.id ? 'jobs_listen.update' : 'jobs_listen.store',
            form.id ? form.id : ''
        ))

    }*/

    form.post(route(
        form.id ? 'jobs_listen.update' : 'jobs_listen.store',
        [
            form.id ? form.id : '',
            { 'redirect': save_redirect.value }
        ]
    ))
}

function safeNumber(value) {
    // accetta anche la virgola decimale (es. "250,50"), come il report Saldo
    const n = parseFloat(String(value ?? '').replace(',', '.'));
    return isNaN(n) ? 0 : n;
}

function calcAge(birthday) {
    if (!birthday) return null;
    const d = new Date(birthday);
    if (isNaN(d)) return null;
    const today = new Date();
    let age = today.getFullYear() - d.getFullYear();
    const m = today.getMonth() - d.getMonth();
    if (m < 0 || (m === 0 && today.getDate() < d.getDate())) age--;
    return age;
}

function formatDate(value) {
    if (!value) return '';
    const d = new Date(value);
    return isNaN(d) ? value : d.toLocaleDateString('it-IT');
}

function capitalizeWords(text) {
    if (!text) return '';
    return String(text)
        .trim()
        .split(/\s+/)
        .map(word => word[0]?.toUpperCase() + word.slice(1).toLowerCase())
        .join(' ');
}

function formatCurrency(value) {
    const number = parseFloat(value);

    return new Intl.NumberFormat('it-IT', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
        useGrouping: true
    }).format(isNaN(number) ? 0 : number);
}

// Soglie saldo mensile della famiglia (entrate - uscite), in euro.
// Sotto "rosso" = uscite > entrate; fino a "ambra" = margine ridotto; oltre = autonomo.
const SALDO_SOGLIE = { rosso: 0, ambra: 500 };

const STATUS = {
    rosso: {
        label: 'Uscite superiori alle entrate',
        badge: 'bg-red-600 text-white',
        text: 'text-red-700',
        row: 'bg-red-100 text-red-900',
    },
    ambra: {
        label: 'Margine ridotto',
        badge: 'bg-amber-500 text-white',
        text: 'text-amber-700',
        row: 'bg-amber-100 text-amber-900',
    },
    verde: {
        label: 'Autonomo',
        badge: 'bg-green-600 text-white',
        text: 'text-green-700',
        row: 'bg-green-100 text-green-900',
    },
};

// Entrate dell'assistito (campi piatti, sezione Documenti)
const INCOME_FIELDS = [
    'mod_jobs_doc_stipendio_importo',
    'mod_jobs_doc_rdi_importo',
    'mod_jobs_doc_invalidita_importo',
    'mod_jobs_doc_indennita_accompagnatoria_importo',
    'mod_jobs_doc_cassa_integrazione_importo',
    'mod_jobs_doc_naspi_importo',
    'mod_jobs_doc_assegno_unico',
];

// Chiavi di un gruppo dinamico (prefix, prefix_1, prefix_2, ...) in ordine
function groupKeys(values, prefix) {
    return Object.keys(values)
        .filter(key => key === prefix || new RegExp('^' + prefix + '_\\d+$').test(key))
        .sort((a, b) => (parseInt(a.slice(prefix.length + 1)) || 0) - (parseInt(b.slice(prefix.length + 1)) || 0))
        .filter(key => values[key] && typeof values[key] === 'object');
}

// Label del campo letta dallo schema (prima occorrenza)
function fieldLabel(schemas, fieldName) {
    const find = (nodes) => {
        for (const item of nodes || []) {
            if (!item || typeof item !== 'object') continue;
            if (item.name === fieldName && item.label) return item.label;
            const found = find(Array.isArray(item.children) ? item.children : [])
                || find(Array.isArray(item.schema) ? item.schema : []);
            if (found) return found;
        }
        return null;
    };

    for (const section of schemas || []) {
        try {
            const label = find(JSON.parse(section.schema));
            if (label) return label;
        } catch (e) { /* schema non valido: ignoro */ }
    }
    return fieldName;
}

function getLastIsee(values) {
    const list = groupKeys(values, 'mod_jobs_isee')
        .map(key => ({
            scadenza: values[key].mod_jobs_isee_data_scadenza,
            value: values[key].mod_jobs_isee_isee,
        }))
        .filter(i => i.scadenza);

    if (list.length === 0) return null;

    list.sort((a, b) => new Date(a.scadenza) - new Date(b.scadenza));
    const last = list[list.length - 1];

    return {
        value: last.value,
        scadenza: last.scadenza,
        scaduto: new Date(last.scadenza) < new Date(new Date().toDateString()),
    };
}

function initials(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) return '?';
    return ((parts[0][0] || '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

function sumValues(list) {
    return list.reduce((s, r) => s + r.value, 0);
}

// Riepilogo economico mensile raggruppato per persona
const economicSummary = computed(() => {
    const values = form.customers_mod_jobs_values || {};
    const schemas = form.customers_mod_jobs_schema || [];

    const people = [];

    // Assistito: entrate dai campi piatti della sezione Documenti
    const assistitoName = capitalizeWords(`${form.name || ''} ${form.surname || ''}`);
    const assistitoIncome = INCOME_FIELDS
        .map(field => ({ voce: fieldLabel(schemas, field), value: safeNumber(values[field]) }))
        .filter(r => r.value > 0);

    people.push({
        name: assistitoName,
        relation: 'Assistito',
        age: calcAge(values.mod_jobs_anagrafica_birthday_data),
        initials: initials(assistitoName),
        main: true,
        income: assistitoIncome,
        outcome: [],
    });

    // Componenti famiglia (gruppo dinamico mod_jobs_famiglia_comp, _1, _2, ...)
    groupKeys(values, 'mod_jobs_famiglia_comp').forEach(key => {
        const obj = values[key];

        const name = capitalizeWords(`${obj.mod_jobs_famiglia_comp_nome || ''} ${obj.mod_jobs_famiglia_comp_cognome || ''}`);
        const age = calcAge(obj.mod_jobs_famiglia_comp_birthday_data);
        const entrata = safeNumber(obj.mod_jobs_famiglia_comp_importo);
        const uscita = safeNumber(obj.mod_jobs_famiglia_comp_spese);

        if (!name && age === null && entrata <= 0 && uscita <= 0) return;

        people.push({
            name,
            relation: obj.mod_jobs_famiglia_comp_relazione || '',
            age,
            initials: initials(name),
            main: false,
            income: entrata > 0
                ? [{ voce: capitalizeWords(obj.mod_jobs_famiglia_comp_tipo_entrate || '') || 'Entrata', value: entrata }]
                : [],
            outcome: uscita > 0
                ? [{ voce: capitalizeWords(obj.mod_jobs_famiglia_comp_tipo_uscite || '') || 'Uscita', value: uscita }]
                : [],
        });
    });

    people.forEach(p => {
        p.totIn = sumValues(p.income);
        p.totOut = sumValues(p.outcome);
    });

    // Spese comuni della famiglia
    const sharedOutcome = [];

    const abitazione = safeNumber(values.mod_jobs_famiglia_abitazione_importo);
    if (abitazione > 0) {
        sharedOutcome.push({ voce: fieldLabel(schemas, 'mod_jobs_famiglia_abitazione_importo'), value: abitazione });
    }

    const spese = safeNumber(values.mod_jobs_famiglia_spese_importo);
    if (spese > 0) {
        sharedOutcome.push({
            voce: 'Spese ricorrenti',
            note: values.mod_jobs_famiglia_spese_tipo || '',
            value: spese,
        });
    }

    const shared = { outcome: sharedOutcome, totOut: sumValues(sharedOutcome) };

    const totIn = people.reduce((s, p) => s + p.totIn, 0);
    const totOut = people.reduce((s, p) => s + p.totOut, 0) + shared.totOut;
    const saldo = totIn - totOut;

    const statusKey = saldo < SALDO_SOGLIE.rosso ? 'rosso'
        : (saldo <= SALDO_SOGLIE.ambra ? 'ambra' : 'verde');

    return {
        people, shared, totIn, totOut, saldo,
        isee: getLastIsee(values),
        status: STATUS[statusKey],
    };
});

</script>

<template>

    <Head title="Mod. Lavoro" />

    <AuthenticatedLayout>

        <template #header>

            <ApplicationHeader :breadcrumb-array="['Mod. Lavoro', data.name !== null ? data.name + ' ' + data.surname : 'nuovo Assistito']" />

        </template>

        <ApplicationContainer>

            <div v-if="error" class="alert alert-danger text-center !text-lg !font-bold !p-4 !border-2 !border-red-600 !mb-6">
                {{ error }}
            </div>

            <div v-if="lockLost" class="alert alert-danger text-center !text-lg !font-bold !p-4 !border-2 !border-red-600 !mb-6">
                Attenzione: la scheda è stata sbloccata<span v-if="lockLost.holder"> ed è ora aperta da {{ lockLost.holder.user }} (modulo {{ lockLost.holder.module }})</span>.
                Le modifiche NON possono essere salvate: annota i dati e riapri la scheda più tardi.
            </div>

            <h2 class="text-3xl mb-2">Dati Assistito</h2>
            <br>

            <form @submit.prevent="submit">

                <ul class="nav nav-tabs" id="customerTab" role="tablist">
                    <li class="nav-item" role="presentation">

                        <button class="nav-link active w-[240px]"
                                id="anagrafica-tab"
                                data-bs-toggle="tab"
                                data-bs-target="#anagrafica"
                                type="button"
                                role="tab"
                                aria-controls="anagrafica-tab"
                                aria-selected="true" >
                            Anagrafica reception
                        </button>

                    </li>
                    <li class="nav-item" role="presentation">

                        <button class="nav-link w-[240px]"
                                id="note-tab"
                                data-bs-toggle="tab"
                                data-bs-target="#note"
                                type="button"
                                role="tab"
                                aria-controls="note-tab"
                                aria-selected="false">
                            <span :class="{'!text-red-500': form.note_alert}">
                                Note
                                <span v-if="form.note_alert">*</span>
                            </span>
                        </button>

                    </li>
                    <li class="nav-item" role="presentation">

                        <button class="nav-link w-[240px]"
                                id="more-tab"
                                data-bs-toggle="tab"
                                data-bs-target="#more"
                                type="button"
                                role="tab"
                                aria-controls="more-tab"
                                aria-selected="false">
                            Dati aggiuntivi
                        </button>

                    </li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active p-4"
                         id="anagrafica"
                         role="tabpanel"
                         aria-labelledby="anagrafica">

                        <!-- ANAGRAFICA -->
                        <div class="row">
                            <div class="col">

                                <label for="surname" class="form-label">Cognome</label>
                                <input name="surname"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.surname" />
                                <div class="text-red-500"
                                     v-if="form.errors.surname">{{ __(form.errors.surname) }}</div>

                            </div>
                            <div class="col">

                                <label for="name" class="form-label">Nome</label>
                                <input name="name"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.name" />
                                <div class="text-red-500"
                                     v-if="form.errors.name">{{ __(form.errors.name) }}</div>

                            </div>
                            <div class="col-2">

                                <label for="family_number" class="form-label">Componenti famiglia</label>
                                <input name="family_number"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.family_number" />
                                <div class="text-red-500"
                                     v-if="form.errors.family_number">{{ __(form.errors.family_number) }}</div>

                            </div>
                        </div>

                        <div class="row">
                            <div class="col-7">

                                <label for="address" class="form-label">Indirizzo residenza</label>
                                <input name="address"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.address" />

                            </div>
                            <div class="col-2">

                                <label for="city" class="form-label">Città</label>
                                <input name="city"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.city" />

                            </div>
                            <div class="col-1">

                                <label for="provincia" class="form-label">Provincia</label>
                                <input name="provincia"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.provincia" />

                            </div>
                            <div class="col-2">

                                <label for="phone" class="form-label">Telefono</label>
                                <input name="phone"
                                       type="tel"
                                       class="form-control mb-4"
                                       v-model="form.phone" />

                            </div>
                        </div>

                        <div class="row">
                            <div class="col">

                                <label for="number" class="form-label">n. Assistito</label>
                                <input name="number"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.number" />
                                <div class="text-red-500"
                                     v-if="form.errors.number">{{ __(form.errors.number) }}</div>

                            </div>
                            <div class="col">

                                <label for="cod" class="form-label">n. Tessera</label>
                                <input name="cod"
                                       type="text"
                                       class="form-control mb-4 !border-gray-500"
                                       v-model="form.cod" />
                                <div class="text-red-500"
                                     v-if="form.errors.cod">{{ __('jobs_listen.cod.' + form.errors.cod) }}</div>

                            </div>
                            <div class="col">

                                <label for="points_renew" class="form-label">Punti da rinnovare a fine mese</label>
                                <input name="points_renew"
                                       type="text"
                                       class="form-control mb-4 !border-green-500"
                                       v-model="form.points_renew" />
                                <div class="text-red-500"
                                     v-if="form.errors.points_renew">{{ __(form.errors.points_renew) }}</div>

                            </div>
                            <div class="col">

                                <label for="points" class="form-label">Punti rimanenti per questo mese</label>
                                <input name="points"
                                       type="text"
                                       class="form-control mb-4 !border-sky-500"
                                       v-model="form.points" />
                                <div class="text-red-500"
                                     v-if="form.errors.points">{{ __(form.errors.points) }}</div>

                            </div>
                        </div>

                        <div class="inline-flex">

                            <div class="form-check mr-10">
                                <input class="form-check-input"
                                       type="checkbox"
                                       name="view_reception"
                                       id="view_reception"
                                       true-value="1"
                                       false-value="0"
                                       v-model="form.view_reception">
                                <label class="form-check-label" for="view_reception">Visto Reception</label>
                            </div>

                            <div class="form-check">
                                <input class="form-check-input"
                                       type="checkbox"
                                       name="active"
                                       id="active"
                                       true-value="1"
                                       false-value="0"
                                       v-model="form.active">
                                <label class="form-check-label" for="active">Attivo</label>
                            </div>

                        </div>

                        <hr class="my-10">

                        <FormModJobs :form="form" />

                        <!-- <h2 class="text-3xl mb-2">Mod. Lavoro</h2>
                        <br>

                        <div v-for="(data, index) in form.job_settings">

                            <h2 class="text-3xl mb-2">{{ data.title }}</h2>
                            <FormKit
                                type="form"
                                v-model="form.customers_mod_jobs_values"
                                :actions="false">
                                <FormKitSchema :schema="JSON.parse(data.schema)" />
                            </FormKit>

                        </div>-->

                        <!-- END - ANAGRAFICA -->

                    </div>
                    <div class="tab-pane fade p-4"
                         id="note"
                         role="tabpanel"
                         aria-labelledby="note">

                        <!-- NOTE -->

                        <div class="row">
                            <div class="col">

                                <label for="note" class="form-label">Note</label>
                                <textarea id="note"
                                          name="note"
                                          class="form-control mb-4 h-[194px]"
                                          v-model="form.note"></textarea>

                            </div>
                            <div class="col">

                                <label for="note_alert"
                                       class="form-label text-red-500">
                                    Note Avviso
                                    <span class="text-xs">
                                        (note di avviso cassa)
                                    </span>
                                </label>
                                <textarea id="note_alert"
                                          name="note_alert"
                                          class="form-control mb-4 h-[194px] border !border-red-500 !text-red-500"
                                          v-model="form.note_alert"></textarea>

                            </div>
                        </div>

                        <!-- END - NOTE -->

                    </div>
                    <div class="tab-pane fade p-4"
                         id="more"
                         role="tabpanel"
                         aria-labelledby="more">

                        <!-- MORE -->

                        <div class="row">
                            <div class="col">

                                <label for="name_delegato" class="form-label">Nome del Delegato</label>
                                <input name="name_delegato"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.name_delegato" />
                                <div class="text-red-500"
                                     v-if="form.errors.name_delegato">{{ __(form.errors.name_delegato) }}</div>

                                <label for="c_group" class="form-label">Gruppo</label>
                                <input name="c_group"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.c_group" />
                                <div class="text-red-500"
                                     v-if="form.errors.c_group">{{ __(form.errors.c_group) }}</div>

                                <label for="channel" class="form-label">Tipo canale</label>
                                <input name="channel"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.channel" />
                                <div class="text-red-500"
                                     v-if="form.errors.channel">{{ __(form.errors.channel) }}</div>

                            </div>
                            <div class="col">

                                <label for="char1" class="form-label">Campo 1</label>
                                <input name="char1"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.char1" />
                                <div class="text-red-500"
                                     v-if="form.errors.char1">{{ __(form.errors.char1) }}</div>

                                <label for="char2" class="form-label">Campo 2</label>
                                <input name="char2"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.char2" />
                                <div class="text-red-500"
                                     v-if="form.errors.char2">{{ __(form.errors.char2) }}</div>

                                <label for="char3" class="form-label">Campo 3</label>
                                <input name="char3"
                                       type="text"
                                       class="form-control mb-4"
                                       v-model="form.char3" />
                                <div class="text-red-500"
                                     v-if="form.errors.char3">{{ __(form.errors.char3) }}</div>

                            </div>
                            <div class="col">

                                <div class="alert alert-secondary !bg-gray-100 !pt-[18px]">

                                    <div class="row">
                                        <div class="col">

                                            <div class="form-check">
                                                <input class="form-check-input"
                                                       type="checkbox"
                                                       v-model="form.b1"
                                                       true-value="1"
                                                       false-value="0"
                                                       name="b1"
                                                       id="b1">
                                                <label class="form-check-label" for="b1">B1</label>
                                            </div>

                                        </div>
                                        <div class="col">

                                            <div class="form-check">
                                                <input class="form-check-input"
                                                       type="checkbox"
                                                       v-model="form.b2"
                                                       true-value="1"
                                                       false-value="0"
                                                       name="b2"
                                                       id="b2">
                                                <label class="form-check-label" for="b2">B2</label>
                                            </div>

                                        </div>
                                        <div class="col">

                                            <div class="form-check">
                                                <input class="form-check-input"
                                                       type="checkbox"
                                                       v-model="form.b3"
                                                       true-value="1"
                                                       false-value="0"
                                                       name="b3"
                                                       id="b3">
                                                <label class="form-check-label" for="b3">B3</label>
                                            </div>

                                        </div>
                                    </div>

                                </div>

                            </div>
                        </div>

                        <!-- END - MORE -->

                    </div>
                </div>

                <div class="text-right mt-8">

                    <Link :href="data.saveRedirect"
                          class="btn btn-secondary w-[100px]">
                        Annulla
                    </Link>
                    <!-- <a href="#"
                       onclick="window.history.back(); return false;"
                       class="btn btn-secondary w-[100px]">Annulla</a> -->

                    <button type="submit"
                            :disabled="!!lockLost"
                            @click="save_redirect = false"
                            class="btn btn-primary ml-2 w-[100px]">Aggiorna</button>

                    <button type="submit"
                            :disabled="!!lockLost"
                            @click="save_redirect = true"
                            class="btn btn-success ml-2 w-[100px]">Salva</button>

                </div>

            </form>

            <hr class="mt-10 mb-10">

            <h2 class="text-3xl mb-3">
                Situazione economica mensile
            </h2>

            <!-- Elenco persone -->
            <div class="space-y-2">

                <div v-for="(p, i) in economicSummary.people" :key="'p' + i"
                     class="rounded-lg border border-gray-200 bg-white shadow-sm px-4 py-2.5">

                    <div class="grid gap-x-6 gap-y-2 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">

                        <!-- Persona -->
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="shrink-0 w-9 h-9 text-sm rounded-full flex items-center justify-center font-bold"
                                 :class="p.main ? 'bg-sky-600 text-white' : 'bg-slate-200 text-slate-700'">
                                {{ p.initials }}
                            </div>
                            <div class="min-w-0">
                                <div class="font-semibold truncate">{{ p.name || 'Senza nome' }}</div>
                                <div class="flex flex-wrap items-center gap-2 mt-0.5 text-xs">
                                    <span v-if="p.relation"
                                          class="rounded-full px-2 py-0.5"
                                          :class="p.main ? 'bg-sky-100 text-sky-800' : 'bg-slate-100 text-slate-700'">
                                        {{ p.relation }}
                                    </span>
                                    <span v-if="p.age !== null" class="text-gray-500">{{ p.age }} anni</span>
                                    <span v-if="p.age !== null && p.age < 18"
                                          class="rounded-full px-2 py-0.5 bg-violet-100 text-violet-800">minore</span>
                                </div>
                            </div>
                        </div>

                        <!-- Entrate -->
                        <div class="border-l-[3px] border-green-400 pl-3">
                            <div class="text-[11px] uppercase tracking-wide text-gray-400">Entrate</div>
                            <template v-if="p.income.length">
                                <div class="text-base font-bold text-green-700">&euro; {{ formatCurrency(p.totIn) }}</div>
                                <ul class="space-y-0 text-xs text-gray-600">
                                    <li v-for="(r, j) in p.income" :key="j" class="flex justify-between gap-3">
                                        <span class="truncate">{{ r.voce }}</span>
                                        <span v-if="p.income.length > 1" class="whitespace-nowrap">&euro; {{ formatCurrency(r.value) }}</span>
                                    </li>
                                </ul>
                            </template>
                            <div v-else class="text-base text-gray-300">&mdash;</div>
                        </div>

                        <!-- Uscite -->
                        <div class="border-l-[3px] border-red-400 pl-3">
                            <div class="text-[11px] uppercase tracking-wide text-gray-400">Uscite</div>
                            <template v-if="p.outcome.length">
                                <div class="text-base font-bold text-red-700">&euro; {{ formatCurrency(p.totOut) }}</div>
                                <ul class="space-y-0 text-xs text-gray-600">
                                    <li v-for="(r, j) in p.outcome" :key="j" class="flex justify-between gap-3">
                                        <span class="truncate">{{ r.voce }}</span>
                                        <span v-if="p.outcome.length > 1" class="whitespace-nowrap">&euro; {{ formatCurrency(r.value) }}</span>
                                    </li>
                                </ul>
                            </template>
                            <div v-else class="text-base text-gray-300">&mdash;</div>
                        </div>

                    </div>
                </div>

                <!-- Spese comuni della famiglia -->
                <div v-if="economicSummary.shared.outcome.length"
                     class="rounded-lg border border-amber-200 bg-amber-50/40 shadow-sm px-4 py-2.5">

                    <div class="grid gap-x-6 gap-y-2 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">

                        <div class="flex items-center gap-3">
                            <div class="shrink-0 w-9 h-9 text-sm rounded-full flex items-center justify-center bg-amber-100 text-amber-700">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5">
                                    <path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>
                                </svg>
                            </div>
                            <div>
                                <div class="font-semibold">Spese della famiglia</div>
                                <div class="text-xs text-gray-500 mt-0.5">casa e spese ricorrenti comuni</div>
                            </div>
                        </div>

                        <div class="border-l-[3px] border-green-400 pl-3">
                            <div class="text-[11px] uppercase tracking-wide text-gray-400">Entrate</div>
                            <div class="text-base text-gray-300">&mdash;</div>
                        </div>

                        <div class="border-l-[3px] border-red-400 pl-3">
                            <div class="text-[11px] uppercase tracking-wide text-gray-400">Uscite</div>
                            <div class="text-base font-bold text-red-700">&euro; {{ formatCurrency(economicSummary.shared.totOut) }}</div>
                            <ul class="space-y-0 text-xs text-gray-600">
                                <li v-for="(r, j) in economicSummary.shared.outcome" :key="j">
                                    <div class="flex justify-between gap-3">
                                        <span class="truncate">{{ r.voce }}</span>
                                        <span v-if="economicSummary.shared.outcome.length > 1" class="whitespace-nowrap">&euro; {{ formatCurrency(r.value) }}</span>
                                    </div>
                                    <div v-if="r.note" class="text-xs text-gray-400 whitespace-break-spaces">{{ r.note }}</div>
                                </li>
                            </ul>
                        </div>

                    </div>
                </div>

                <!-- Totali + saldo + ISEE: fascia unica, colonne entrate/uscite allineate alle card -->
                <div class="rounded-lg bg-gray-100 px-4 py-2.5">
                    <div class="grid gap-x-6 gap-y-2 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)] items-center">

                        <div class="flex flex-wrap items-stretch gap-2">

                            <!-- ISEE -->
                            <div class="flex-1 min-w-[160px] rounded-md bg-blue-50 border border-blue-200 px-3 py-1.5 text-blue-900">
                                <div class="text-[11px] uppercase tracking-wide opacity-70">Ultimo ISEE</div>
                                <div class="flex items-baseline justify-between gap-2">
                                    <span class="text-lg font-bold whitespace-nowrap">
                                        <span v-if="economicSummary.isee">&euro; {{ formatCurrency(economicSummary.isee.value) }}</span>
                                        <span v-else>&mdash;</span>
                                    </span>
                                    <span class="text-xs text-right"
                                          :class="{'text-red-700 font-bold': economicSummary.isee?.scaduto}">
                                        <template v-if="economicSummary.isee">
                                            {{ economicSummary.isee.scaduto ? 'scaduto il' : 'scade il' }}
                                            {{ formatDate(economicSummary.isee.scadenza) }}
                                        </template>
                                        <template v-else>non presente</template>
                                    </span>
                                </div>
                            </div>

                            <!-- Saldo -->
                            <div class="flex-1 min-w-[160px] rounded-md px-3 py-1.5"
                                 :class="economicSummary.status.row">
                                <div class="text-[11px] uppercase tracking-wide opacity-70">Saldo mensile</div>
                                <div class="flex items-baseline justify-between gap-2">
                                    <span class="text-lg font-bold whitespace-nowrap">&euro; {{ formatCurrency(economicSummary.saldo) }}</span>
                                    <span class="text-xs font-semibold text-right">{{ economicSummary.status.label }}</span>
                                </div>
                            </div>

                        </div>

                        <div class="border-l-[3px] border-green-500 pl-3">
                            <div class="text-[11px] uppercase tracking-wide text-gray-500">Totale entrate</div>
                            <div class="text-base font-bold text-green-700">&euro; {{ formatCurrency(economicSummary.totIn) }}</div>
                        </div>

                        <div class="border-l-[3px] border-red-500 pl-3">
                            <div class="text-[11px] uppercase tracking-wide text-gray-500">Totale uscite</div>
                            <div class="text-base font-bold text-red-700">&euro; {{ formatCurrency(economicSummary.totOut) }}</div>
                        </div>

                    </div>
                </div>

            </div>


            <hr class="mt-10 mb-10">

            <h2 class="text-3xl mb-2">
                Ordini eseguiti
                <span class="text-lg">(ultimi 10 ordini)</span>
            </h2>

            <div class="border border-sky-200 rounded-md">

                <Table class="table-striped table-info !mb-0"
                       :data="{
                        filters: '',
                        routeSearch: '',
                        data: data.order,
                        structure: [{
                            class: 'text-left w-[20%]',
                            label: 'Data ordine',
                            field: 'date',
                            order: false,
                        }, {
                            class: 'text-left',
                            label: 'Riferimento',
                            field: 'reference',
                            order: false,
                        }, {
                            class: 'text-right w-[20%]',
                            label: 'Punti',
                            field: 'points',
                            order: false,
                        }],
                    }" />

            </div>

        </ApplicationContainer>

    </AuthenticatedLayout>

</template>
