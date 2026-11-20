<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerModJob;
use Illuminate\Http\Request;

/**
 * Protezione da sovrascritture concorrenti della scheda assistito
 * (moduli Ascolto e Assistiti).
 *
 * 1) Lock: il salvataggio è ammesso solo se il lock è ancora di chi salva,
 *    oppure è scaduto e nessun altro l'ha preso (in quel caso si verifica
 *    che i dati non siano stati salvati da altri nel frattempo).
 * 2) Campi "di cassa" (punti, visibilità reception): vengono modificati
 *    anche dalla cassa mentre la scheda è aperta, quindi si scrivono solo
 *    se l'operatore li ha cambiati davvero nel form; se li ha cambiati ma
 *    nel frattempo sono cambiati anche in database → conflitto.
 */
class CustomerSaveGuard
{
    public const CASH_FIELDS = [
        'points' => 'punti rimanenti',
        'view_reception' => 'visibilità in reception',
    ];

    /** Chiavi tecniche inviate dal form, da non salvare mai sul cliente. */
    public const META_FIELDS = ['lock_token', '_original', '_loaded_at'];

    /**
     * Dati da passare al form in edit(): token del lock, snapshot dei campi
     * di cassa e versione della scheda al momento dell'apertura.
     */
    public static function editMeta(Customer $customer, ?CustomerModJob $modJob, string $lockToken): array
    {
        $original = [];
        foreach (array_keys(self::CASH_FIELDS) as $field) {
            $original[$field] = $customer->{$field};
        }

        return [
            'lock_token' => $lockToken,
            '_original' => $original,
            '_loaded_at' => optional(optional($modJob)->updated_at)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return string|null messaggio di errore, null se si può salvare
     */
    public static function check(Request $request, int $customerId): ?string
    {
        $state = CustomerLockService::check($customerId, $request->input('lock_token'));

        if ($state === 'taken') {
            $holder = CustomerLockService::holderFor($customerId);

            return 'Modifiche NON salvate: la scheda è stata sbloccata e ora è aperta da '
                . ($holder['user'] ?? 'un altro utente')
                . (isset($holder['module']) ? ' (modulo ' . $holder['module'] . ')' : '')
                . '. Attendi che finisca e riapri la scheda.';
        }

        if ($state === 'free') {
            $loadedAt = $request->input('_loaded_at');
            $currentAt = optional(optional(
                CustomerModJob::query()->where('customer_id', $customerId)->first()
            )->updated_at)->format('Y-m-d H:i:s');

            if ($currentAt !== null && ($loadedAt === null || $currentAt > $loadedAt)) {
                return 'Modifiche NON salvate: mentre la scheda era aperta un altro utente ha salvato '
                    . 'questo assistito. Ricarica la scheda e reinserisci le modifiche.';
            }
        }

        $customer = Customer::find($customerId);
        $original = (array) $request->input('_original', []);

        foreach (self::CASH_FIELDS as $field => $label) {
            if (!$request->has($field) || !array_key_exists($field, $original)) {
                continue;
            }

            $changedInForm = !self::same($request->input($field), $original[$field]);
            $changedInDb = !self::same($customer->{$field}, $original[$field]);

            if ($changedInForm && $changedInDb) {
                return 'Modifiche NON salvate: il campo "' . $label . '" è stato modificato '
                    . '(es. spesa in cassa) mentre la scheda era aperta. Valore attuale: '
                    . $customer->{$field} . '. Controlla il valore e salva di nuovo.';
            }
        }

        return null;
    }

    /**
     * Attributi del cliente da salvare: esclude le chiavi tecniche e i campi
     * di cassa che l'operatore non ha modificato nel form (così restano i
     * valori correnti in database, es. punti scalati dalla cassa).
     */
    public static function customerAttributes(Request $request, array $except = []): array
    {
        $attributes = $request->except(array_merge($except, self::META_FIELDS));
        $original = (array) $request->input('_original', []);

        foreach (array_keys(self::CASH_FIELDS) as $field) {
            if (array_key_exists($field, $attributes)
                && array_key_exists($field, $original)
                && self::same($attributes[$field], $original[$field])) {
                unset($attributes[$field]);
            }
        }

        return $attributes;
    }

    /** Confronto tollerante ai tipi del form (bool/"1"/1, "100"/100.0). */
    private static function same($a, $b): bool
    {
        $norm = function ($v) {
            if (is_bool($v)) {
                return (string) (int) $v;
            }
            if ($v === null || $v === '') {
                return '';
            }
            if (is_numeric($v)) {
                return (string) ($v + 0);
            }

            return (string) $v;
        };

        return $norm($a) === $norm($b);
    }
}
