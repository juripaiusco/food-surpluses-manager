<?php

namespace App\Http\Controllers;

use App\Services\CustomerLockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CustomerLock extends Controller
{
    private const MODULE_ROUTES = [
        'jobs_listen' => 'jobs_listen.edit',
        'customers' => 'customers.edit',
    ];

    /**
     * Ping periodico dal form aperto: tiene vivo il lock.
     */
    public function heartbeat(Request $request, string $id)
    {
        $ok = CustomerLockService::heartbeat((int) $id, $request->input('token'));

        return response()->json([
            'ok' => $ok,
            'holder' => $ok ? null : CustomerLockService::holderFor((int) $id),
        ]);
    }

    /**
     * Rilascio all'uscita dal form (navigazione o chiusura pagina via sendBeacon).
     */
    public function release(Request $request, string $id)
    {
        CustomerLockService::release((int) $id, $request->input('token'));

        return response()->noContent();
    }

    /**
     * Sblocco forzato: toglie il lock a chi lo detiene e riapre la scheda
     * per l'utente corrente.
     */
    public function force(Request $request, string $id)
    {
        $module = $request->input('module');
        $route = self::MODULE_ROUTES[$module] ?? 'jobs_listen.edit';

        CustomerLockService::forceRelease((int) $id);

        \Illuminate\Support\Facades\Log::info('Sblocco forzato scheda assistito', [
            'customer_id' => (int) $id,
            'user_id' => Auth::id(),
            'module' => $module,
        ]);

        return to_route($route, array_filter([
            'id' => $id,
            'saveRedirectURL' => $request->input('saveRedirect'),
        ]));
    }
}
