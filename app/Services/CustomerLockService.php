<?php

namespace App\Services;

use App\Models\CustomerLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lock della scheda assistito, condiviso fra i moduli Ascolto (jobs_listen)
 * e Assistiti (customers). Il form aperto tiene vivo il lock con un
 * heartbeat periodico: se il browser viene chiuso o il PC spento, il lock
 * scade da solo dopo TTL secondi senza heartbeat.
 *
 * Ogni apertura genera un token nuovo: release/heartbeat agiscono solo se
 * il token combacia, così un vecchio tab (o un beacon di release in ritardo)
 * non può toccare il lock acquisito da un'apertura successiva.
 */
class CustomerLockService
{
    public const TTL = 120;

    public const MODULE_LABELS = [
        'jobs_listen' => 'Ascolto',
        'customers' => 'Assistiti',
    ];

    /**
     * Tenta di acquisire il lock. Riesce se non c'è un lock attivo, se è
     * scaduto o se è già dello stesso utente (es. riapertura / "Aggiorna").
     *
     * @return array{ok: bool, token?: string, holder?: array}
     */
    public static function acquire(int $customerId, int $userId, string $module): array
    {
        return DB::transaction(function () use ($customerId, $userId, $module) {
            $lock = CustomerLock::with('user:id,name')
                ->where('customer_id', $customerId)
                ->lockForUpdate()
                ->first();

            if ($lock && self::isActive($lock) && $lock->user_id !== $userId) {
                return ['ok' => false, 'holder' => self::holder($lock)];
            }

            $token = (string) Str::uuid();
            $now = Carbon::now();

            CustomerLock::updateOrCreate(
                ['customer_id' => $customerId],
                [
                    'user_id' => $userId,
                    'token' => $token,
                    'module' => $module,
                    'locked_at' => $now,
                    'heartbeat_at' => $now,
                ]
            );

            return ['ok' => true, 'token' => $token];
        });
    }

    /**
     * Rinnova il lock. False se il lock non è più di questo token
     * (sblocco forzato da un altro utente, oppure scaduto e ripreso).
     */
    public static function heartbeat(int $customerId, ?string $token): bool
    {
        if (!$token) {
            return false;
        }

        $query = CustomerLock::query()
            ->where('customer_id', $customerId)
            ->where('token', $token);

        // update() non basta come esito: MariaDB conta 0 righe "modificate"
        // se heartbeat_at non cambia (ping nello stesso secondo)
        if (!$query->exists()) {
            return false;
        }

        $query->update(['heartbeat_at' => Carbon::now()]);

        return true;
    }

    public static function release(int $customerId, ?string $token): void
    {
        if (!$token) {
            return;
        }

        CustomerLock::query()
            ->where('customer_id', $customerId)
            ->where('token', $token)
            ->delete();
    }

    /**
     * Sblocco forzato: elimina il lock di chiunque lo detenga.
     */
    public static function forceRelease(int $customerId): void
    {
        CustomerLock::query()->where('customer_id', $customerId)->delete();
    }

    /**
     * Verifica al salvataggio. Ritorna:
     * - 'owned'   → il lock è di questo token: si può salvare;
     * - 'free'    → il lock è scaduto/assente e nessun altro l'ha preso:
     *               si può salvare previo controllo di versione;
     * - 'taken'   → il lock è attivo e di un altro (sblocco forzato).
     */
    public static function check(int $customerId, ?string $token): string
    {
        $lock = CustomerLock::query()->where('customer_id', $customerId)->first();

        if ($lock && $token && $lock->token === $token) {
            return 'owned';
        }

        if (!$lock || !self::isActive($lock)) {
            return 'free';
        }

        return 'taken';
    }

    public static function holderFor(int $customerId): ?array
    {
        $lock = CustomerLock::with('user:id,name')->where('customer_id', $customerId)->first();

        return $lock && self::isActive($lock) ? self::holder($lock) : null;
    }

    private static function isActive(CustomerLock $lock): bool
    {
        return $lock->heartbeat_at->gt(Carbon::now()->subSeconds(self::TTL));
    }

    private static function holder(CustomerLock $lock): array
    {
        return [
            'user' => optional($lock->user)->name ?? 'utente sconosciuto',
            'module' => self::MODULE_LABELS[$lock->module] ?? $lock->module,
            'since' => $lock->locked_at->format('d/m/Y H:i'),
        ];
    }
}
