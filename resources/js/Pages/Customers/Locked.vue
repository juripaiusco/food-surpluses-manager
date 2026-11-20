<script setup>

import {Head, Link, router} from "@inertiajs/vue3";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import ApplicationHeader from "@/Components/ApplicationHeader.vue";
import ApplicationContainer from "@/Components/ApplicationContainer.vue";
import {ref} from "vue";

const props = defineProps({
    customer: Object,
    holder: Object,
    module: String,
    backUrl: String,
    error: String,
});

const editRoutes = {
    jobs_listen: 'jobs_listen.edit',
    customers: 'customers.edit',
};

const forcing = ref(false);

function retry() {
    router.get(route(editRoutes[props.module] ?? 'jobs_listen.edit', props.customer.id));
}

function forceUnlock() {
    if (!confirm(
        'Sbloccare la scheda?\n\n' +
        props.holder.user + ' non potrà più salvare le modifiche che sta facendo su questa scheda.'
    )) {
        return;
    }

    forcing.value = true;
    router.post(route('customers.lock.force', props.customer.id), {
        module: props.module,
        saveRedirect: props.backUrl,
    }, {
        onFinish: () => forcing.value = false,
    });
}

</script>

<template>

    <Head title="Scheda in uso" />

    <AuthenticatedLayout>

        <template #header>

            <ApplicationHeader :breadcrumb-array="['Assistiti', customer.surname + ' ' + customer.name]" />

        </template>

        <ApplicationContainer>

            <div v-if="error" class="alert alert-danger text-center !text-lg !font-bold !p-4 !border-2 !border-red-600 !mb-6">
                {{ error }}
            </div>

            <div class="alert alert-warning !p-6 !border-2 !border-yellow-500">

                <h2 class="text-2xl font-bold mb-3">Scheda assistito in uso</h2>

                <p class="text-lg mb-1">
                    La scheda di <strong>{{ customer.surname }} {{ customer.name }}</strong>
                    (n. {{ customer.number }}) è aperta da <strong>{{ holder.user }}</strong>
                    nel modulo <strong>{{ holder.module }}</strong> dalle <strong>{{ holder.since }}</strong>.
                </p>

                <p class="mb-0">
                    Per non perdere dati non è possibile modificarla finché l'altro utente non la salva o la chiude.
                    Se il browser dell'altro utente viene chiuso, la scheda si sblocca da sola entro 2 minuti.
                </p>

            </div>

            <div class="text-right mt-6">

                <Link v-if="backUrl"
                      :href="backUrl"
                      class="btn btn-secondary">
                    Torna indietro
                </Link>

                <button type="button"
                        @click="retry"
                        class="btn btn-primary ml-2">
                    Riprova
                </button>

                <button type="button"
                        :disabled="forcing"
                        @click="forceUnlock"
                        class="btn btn-danger ml-2">
                    Forza sblocco
                </button>

            </div>

        </ApplicationContainer>

    </AuthenticatedLayout>

</template>
