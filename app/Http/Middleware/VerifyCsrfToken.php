<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array<int, string>
     */
    protected $except = [
        // Rilascio lock scheda assistito via navigator.sendBeacon (non può
        // inviare header X-XSRF-TOKEN). Agisce solo col token UUID del lock.
        'customers/*/lock/release',
    ];
}
