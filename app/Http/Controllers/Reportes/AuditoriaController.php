<?php

namespace App\Http\Controllers\Reportes;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditoriaController extends Controller
{
    /**
     * Bitácora de acciones: quién hizo qué, cuándo, desde dónde y qué cambió.
     */
    public function index(Request $request): Response
    {
        $filtros = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'accion' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer'],
            'sucursal_id' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);

        $registros = Auditoria::query()
            ->with('sucursal:id,nombre')
            ->when($filtros['search'] ?? null, fn ($q, $texto) => $q->where(fn ($q) => $q
                ->whereLike('descripcion', "%{$texto}%")
                ->orWhereLike('user_nombre', "%{$texto}%")))
            ->when($filtros['accion'] ?? null, fn ($q, $accion) => $q->where('accion', $accion))
            ->when($filtros['user_id'] ?? null, fn ($q, $userId) => $q->where('user_id', $userId))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $sucursalId) => $q->where('sucursal_id', $sucursalId))
            ->when($filtros['desde'] ?? null, fn ($q, $desde) => $q->whereDate('created_at', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn ($q, $hasta) => $q->whereDate('created_at', '<=', $hasta))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Auditoria $registro): array => [
                'id' => $registro->id,
                'fecha' => $registro->created_at?->toIso8601String(),
                'usuario' => $registro->user_nombre ?? 'Sistema',
                'sucursal' => $registro->sucursal?->nombre,
                'accion' => $registro->accion,
                'entidad' => $registro->entidad ? trim("{$registro->entidad} #{$registro->entidad_id}") : null,
                'descripcion' => $registro->descripcion,
                'datos_anteriores' => $registro->datos_anteriores,
                'datos_nuevos' => $registro->datos_nuevos,
                'ip' => $registro->ip,
            ]);

        return Inertia::render('Reportes/Auditoria', [
            'registros' => $registros,
            'acciones' => Auditoria::query()->distinct()->orderBy('accion')->pluck('accion'),
            'usuarios' => User::query()->orderBy('nombre')->get(['id', 'nombre']),
            'sucursales' => Sucursal::query()->orderBy('id')->get(['id', 'nombre']),
            'filters' => [
                'search' => $filtros['search'] ?? '',
                'accion' => $filtros['accion'] ?? '',
                'user_id' => $filtros['user_id'] ?? '',
                'sucursal_id' => $filtros['sucursal_id'] ?? '',
                'desde' => $filtros['desde'] ?? '',
                'hasta' => $filtros['hasta'] ?? '',
            ],
        ]);
    }
}
