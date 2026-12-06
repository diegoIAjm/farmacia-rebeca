<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Auditable, HasFactory, Notifiable;

    protected string $etiquetaAuditoria = 'usuario';

    /**
     * @var array<int, string>
     */
    protected array $excluirDeAuditoria = ['ultimo_acceso'];

    protected $fillable = [
        'nombre',
        'username',
        'email',
        'password',
        'role_id',
        'sucursal_id',
        'activo',
        'ultimo_acceso',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'es_usuario_tecnico_migracion' => 'boolean',
            'ultimo_acceso' => 'datetime',
        ];
    }

    /* ---------- Relaciones ---------- */

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function ventas()
    {
        return $this->hasMany(Venta::class, 'user_id');
    }

    /* ---------- Helpers de permisos ---------- */

    /**
     * Lista de nombres de permisos del rol del usuario.
     */
    public function permisos(): array
    {
        if ($this->es_usuario_tecnico_migracion) {
            return [];
        }

        if (! $this->relationLoaded('role')) {
            $this->load('role.permissions');
        }

        if (! $this->role) {
            return [];
        }

        return $this->role->permissions->pluck('nombre')->all();
    }

    public function tienePermiso(string $permiso): bool
    {
        if (! $this->activo || $this->es_usuario_tecnico_migracion) {
            return false;
        }

        if ($this->esSuperadmin()) {
            return true;
        }

        return in_array($permiso, $this->permisos(), true);
    }

    public function esSuperadmin(): bool
    {
        return ! $this->es_usuario_tecnico_migracion && $this->role?->nombre === 'superadmin';
    }

    /**
     * El superadmin opera sobre todas las sucursales; el resto solo sobre la suya.
     */
    public function perteneceASucursal(?int $sucursalId): bool
    {
        return $this->esSuperadmin() || ($sucursalId !== null && $this->sucursal_id === $sucursalId);
    }
}
