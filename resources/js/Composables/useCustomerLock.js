import {onMounted, onUnmounted, ref, watch} from "vue";

const HEARTBEAT_MS = 30 * 1000;

/**
 * Protezione da modifiche concorrenti della scheda assistito (vedi
 * App\Services\CustomerLockService e CustomerSaveGuard):
 *
 * - tiene vivo il lock con un heartbeat mentre il form è aperto e lo
 *   rilascia quando l'utente lascia la scheda (navigazione o chiusura);
 * - al submit invia token del lock, snapshot dei campi di cassa e versione
 *   SEMPRE dalle props correnti: dopo un salvataggio rifiutato Inertia
 *   riesegue edit() (nuovo token, nuovi valori) ma mantiene lo stato del form;
 * - se nel frattempo la cassa ha cambiato punti / reception, aggiorna quei
 *   campi nel form al valore attuale.
 *
 * getData: getter che ritorna props.data della pagina.
 */
export function useCustomerLock(form, getData) {
    const lost = ref(null);   // null = lock ok, altrimenti {holder} se perso
    let timer = null;
    let released = false;

    const customerId = () => getData()?.id;
    const token = () => getData()?.lock_token;

    form.transform((data) => {
        const current = getData() ?? {};
        if (!current.lock_token) return data;

        return {
            ...data,
            lock_token: current.lock_token,
            _original: current._original,
            _loaded_at: current._loaded_at,
        };
    });

    watch(() => getData()?._original, (now, before) => {
        if (!now || !before) return;
        for (const field of Object.keys(now)) {
            if (now[field] !== before[field]) {
                form[field] = now[field];
            }
        }
    });

    watch(token, () => {
        // nuovo lock acquisito (es. riapertura dopo errore di salvataggio)
        released = false;
        lost.value = null;
    });

    async function heartbeat() {
        if (!customerId() || !token()) return;

        try {
            const res = await window.axios.post(route('customers.lock.heartbeat', customerId()), {token: token()});
            lost.value = res.data.ok ? null : {holder: res.data.holder};
        } catch (e) {
            // errore di rete temporaneo: si riprova al prossimo giro,
            // il lock lato server scade solo dopo 2 minuti senza ping
        }
    }

    function release() {
        if (released || !customerId() || !token()) return;
        released = true;

        const body = new FormData();
        body.append('token', token());
        navigator.sendBeacon(route('customers.lock.release', customerId()), body);
    }

    function onPageHide() {
        release();
    }

    function onPageShow(event) {
        // pagina ripristinata dalla cache del browser (tasto Indietro):
        // il lock è stato rilasciato in uscita, si ricarica per riacquisirlo
        if (event.persisted) {
            window.location.reload();
        }
    }

    onMounted(() => {
        if (!customerId() || !token()) return;

        timer = setInterval(heartbeat, HEARTBEAT_MS);
        window.addEventListener('pagehide', onPageHide);
        window.addEventListener('pageshow', onPageShow);
    });

    // Uscita dalla scheda all'interno dell'app (link, Annulla, Indietro):
    // il componente viene smontato. Dopo un salvataggio riuscito il server ha
    // già eliminato il lock e questa chiamata non ha effetto.
    onUnmounted(() => {
        clearInterval(timer);
        window.removeEventListener('pagehide', onPageHide);
        window.removeEventListener('pageshow', onPageShow);
        release();
    });

    return {lost};
}
