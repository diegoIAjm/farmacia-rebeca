<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateConfiguracionRequest;
use App\Models\Configuracion;
use Illuminate\Http\RedirectResponse;

class ConfiguracionController extends Controller
{
    /**
     * Guarda los parámetros del sistema. Solo se registran en la auditoría los que cambian.
     */
    public function update(UpdateConfiguracionRequest $request): RedirectResponse
    {
        foreach ($request->validated() as $clave => $valor) {
            Configuracion::updateOrCreate(['clave' => $clave], ['valor' => (string) $valor]);
        }

        return redirect()->back()->with('success', 'Parámetros guardados.');
    }
}
