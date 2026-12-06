<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SucursalRequest;
use App\Models\Configuracion;
use App\Models\Sucursal;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class SucursalController extends Controller
{
    /**
     * Administración global: sucursales y parámetros del sistema.
     */
    public function index(string $tab = 'sucursales'): Response
    {
        return Inertia::render('Admin/Configuracion', [
            'tab' => $tab,
            'sucursales' => Sucursal::withCount('users')->orderBy('id')->get(['id', 'nombre', 'direccion', 'telefono', 'activa']),
            'parametros' => Configuracion::todos(),
        ]);
    }

    public function store(SucursalRequest $request): RedirectResponse
    {
        Sucursal::create([...$request->validated(), 'activa' => true]);

        return redirect()->back()->with('success', 'Sucursal creada.');
    }

    public function update(SucursalRequest $request, Sucursal $sucursal): RedirectResponse
    {
        $sucursal->update($request->validated());

        return redirect()->back()->with('success', 'Sucursal actualizada.');
    }

    /**
     * Activa o desactiva la sucursal (nunca se borra: tiene ventas e inventario asociados).
     */
    public function toggle(Sucursal $sucursal): RedirectResponse
    {
        $sucursal->update(['activa' => ! $sucursal->activa]);

        return redirect()->back()->with('success', $sucursal->activa ? 'Sucursal activada.' : 'Sucursal desactivada.');
    }
}
