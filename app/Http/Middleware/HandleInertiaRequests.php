<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),

            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'nombre' => $user->nombre,
                    'username' => $user->username,
                    'email' => $user->email,
                    'rol' => $user->role?->nombre,
                    'rol_etiqueta' => $user->role?->etiqueta,
                    'sucursal_id' => $user->sucursal_id,
                    'sucursal_nombre' => $user->sucursal?->nombre,
                    'es_superadmin' => $user->esSuperadmin(),
                ] : null,
                'permisos' => $user ? $user->permisos() : [],
            ],

            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'venta_id' => fn () => $request->session()->get('venta_id'),
            ],
        ];
    }
}
