<?php

namespace App\Http\Middleware;

use App\Support\ObservabilityAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Horizon dan Log Viewer berjalan di luar panel Filament, jadi
 * canAccessPanel() tidak ikut diperiksa. Sesi yang dibuat sebelum akun
 * dinonaktifkan ditolak di sini, sebelum gate mana pun (termasuk Gate::before
 * milik Super Admin) dijalankan.
 */
class RejectDeactivatedObservabilitySession
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(ObservabilityAccess::isDeactivated($request->user()), 403);

        return $next($request);
    }
}
