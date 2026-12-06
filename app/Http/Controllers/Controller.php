<?php

namespace App\Http\Controllers;

use App\Models\Sucursal;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Sucursal sobre la que trabaja el usuario: la suya, o la elegida con ?sucursal_id si es superadmin.
     */
    protected function sucursalDeTrabajo(Request $request): ?int
    {
        $user = $request->user();

        if (! $user->esSuperadmin()) {
            return $user->sucursal_id;
        }

        $elegida = $request->integer('sucursal_id');

        return Sucursal::whereKey($elegida)->exists()
            ? $elegida
            : Sucursal::activas()->orderBy('id')->value('id');
    }

    /**
     * Aborta con 403 si el usuario no opera en la sucursal indicada.
     */
    protected function autorizarSucursal(Request $request, ?int $sucursalId, string $mensaje = 'No puedes operar sobre otra sucursal.'): void
    {
        if (! $request->user()->perteneceASucursal($sucursalId)) {
            abort(403, $mensaje);
        }
    }
}
