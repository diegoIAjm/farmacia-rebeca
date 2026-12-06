<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    /**
     * Display a listing of users.
     */
    public function index(Request $request): Response
    {
        $query = User::with(['role', 'sucursal']);

        if (! $request->user()->esSuperadmin()) {
            $query->where('sucursal_id', $request->user()->sucursal_id);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search): void {
                $q->whereLike('nombre', "%{$search}%")
                    ->orWhereLike('username', "%{$search}%");
            });
        }

        $query->when($request->filled('sucursal_id'), fn ($q) => $q->where('sucursal_id', $request->integer('sucursal_id')))
            ->when($request->filled('role_id'), fn ($q) => $q->where('role_id', $request->integer('role_id')));

        $usuarios = $query->orderBy('id', 'desc')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'nombre' => $user->nombre,
                'username' => $user->username,
                'email' => $user->email,
                'role_id' => $user->role_id,
                'rol' => $user->role?->nombre,
                'rol_etiqueta' => $user->role?->etiqueta,
                'sucursal_id' => $user->sucursal_id,
                'sucursal' => $user->sucursal?->nombre,
                'activo' => $user->activo,
                'ultimo_acceso' => $user->ultimo_acceso?->toIso8601String(),
            ]);

        $roles = Role::query()
            ->when(! $request->user()->esSuperadmin(), fn ($q) => $q->whereIn('nombre', ['cajero', 'farmaceutico']))
            ->orderBy('id')
            ->get(['id', 'nombre', 'etiqueta']);

        return Inertia::render('Admin/Usuarios', [
            'usuarios' => $usuarios,
            'roles' => $roles,
            'sucursales' => Sucursal::activas()->orderBy('id')->get(['id', 'nombre']),
            'filters' => $request->only(['search', 'sucursal_id', 'role_id']),
            'puede' => [
                'crear' => $request->user()->tienePermiso('crear_usuarios'),
                'editar' => $request->user()->tienePermiso('editar_usuarios'),
                'desactivar' => $request->user()->tienePermiso('eliminar_usuarios'),
            ],
        ]);
    }

    /**
     * Store a newly created user in storage.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $data['password'] = Hash::make($data['password']);

        if (! $request->user()->esSuperadmin()) {
            $data['sucursal_id'] = $request->user()->sucursal_id;
        }

        $data['activo'] = true;

        User::create($data);

        return redirect()->back()->with('success', 'Usuario creado');
    }

    /**
     * Update the specified user in storage.
     */
    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        if ($user->es_usuario_tecnico_migracion) {
            return redirect()->back()->with('error', 'La cuenta técnica de migración no se puede modificar.');
        }
        if (! $request->user()->esSuperadmin() && $user->sucursal_id !== $request->user()->sucursal_id) {
            abort(403, 'No tienes permiso para gestionar usuarios de otra sucursal.');
        }

        $data = $request->validated();

        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        if (! $request->user()->esSuperadmin()) {
            $data['sucursal_id'] = $request->user()->sucursal_id;
        }

        $user->update($data);

        return redirect()->back()->with('success', 'Usuario actualizado');
    }

    /**
     * Soft delete (deactivate) the specified user.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        if (! $request->user()->esSuperadmin() && $user->sucursal_id !== $request->user()->sucursal_id) {
            abort(403, 'No tienes permiso para gestionar usuarios de otra sucursal.');
        }

        if ($user->is($request->user())) {
            return redirect()->back()->with('error', 'No puedes desactivar tu propio usuario.');
        }

        $user->update(['activo' => false]);

        return redirect()->back()->with('success', 'Usuario desactivado');
    }

    /**
     * Reactivate a previously deactivated user.
     */
    public function activate(Request $request, User $user): RedirectResponse
    {
        if ($user->es_usuario_tecnico_migracion) {
            return redirect()->back()->with('error', 'La cuenta técnica de migración no puede activarse.');
        }
        if (! $request->user()->esSuperadmin() && $user->sucursal_id !== $request->user()->sucursal_id) {
            abort(403, 'No tienes permiso para gestionar usuarios de otra sucursal.');
        }

        $user->update(['activo' => true]);

        return redirect()->back()->with('success', 'Usuario activado');
    }

    /**
     * Reset the user password to a random temporary one.
     */
    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        if ($user->es_usuario_tecnico_migracion) {
            return redirect()->back()->with('error', 'La cuenta técnica de migración no admite inicio de sesión.');
        }
        if (! $request->user()->esSuperadmin() && $user->sucursal_id !== $request->user()->sucursal_id) {
            abort(403, 'No tienes permiso para gestionar usuarios de otra sucursal.');
        }

        $passwordTemporal = Str::random(8);

        $user->update([
            'password' => Hash::make($passwordTemporal),
        ]);

        return redirect()->back()->with('success', "Nueva contraseña: {$passwordTemporal}");
    }
}
