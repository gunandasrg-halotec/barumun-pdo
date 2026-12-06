<?php

namespace App\Http\Middleware;

use App\Models\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDO-ROL-01/02 — peran baca-saja.
 *
 * `INTEGRASI_RKAP` (akun layanan MCP/RKAP) dan `DIREKTUR_OPERASIONAL` (penyetuju
 * RKAP yang di PDO hanya melihat dasbor dan laporan) boleh memanggil seluruh
 * `GET` di `/api/v1/*`; setiap metode lain ditolak 403 ERR-INT-01.
 *
 * Penolakan sengaja dipasang di satu middleware, bukan per controller, supaya
 * endpoint tulis yang ditambahkan nanti otomatis ikut tertolak tanpa harus
 * diingat satu per satu.
 */
class EnsureReadOnlyRole
{
    /** Metode HTTP yang tidak mengubah apa pun. */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Jalur tulis yang tetap diizinkan: tanpa ini akun layanan tidak dapat
     * mengakhiri sesinya sendiri. Login berada di luar grup middleware ini.
     */
    private const ALLOWED_WRITE_PATHS = [
        'api/v1/auth/logout',
        'api/v1/auth/refresh-token',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->hasAnyRole(Role::READ_ONLY_ROLES)) {
            return $next($request);
        }

        if (in_array(strtoupper($request->method()), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        if (in_array(trim($request->path(), '/'), self::ALLOWED_WRITE_PATHS, true)) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'error'   => [
                'code'    => 'ERR-INT-01',
                'message' => 'Peran ' . $user->role?->code . ' hanya boleh membaca; permintaan tulis ditolak.',
            ],
        ], 403);
    }
}
