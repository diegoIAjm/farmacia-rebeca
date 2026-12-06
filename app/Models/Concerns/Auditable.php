<?php

namespace App\Models\Concerns;

use App\Models\Auditoria;
use Illuminate\Support\Str;

/**
 * Registra automáticamente en la auditoría la creación, edición y eliminación del modelo.
 *
 * El modelo puede definir:
 *  - $etiquetaAuditoria: nombre legible de la entidad (ej. 'usuario').
 *  - $excluirDeAuditoria: atributos que no se registran.
 */
trait Auditable
{
    /**
     * Atributos que nunca se guardan en la auditoría.
     *
     * @var array<int, string>
     */
    private static array $atributosIgnorados = ['created_at', 'updated_at', 'remember_token'];

    public static function bootAuditable(): void
    {
        static::created(function (self $model): void {
            $model->auditar('CREAR', 'Creó', null, $model->datosAuditables($model->getAttributes()));
        });

        static::updated(function (self $model): void {
            $cambios = $model->datosAuditables($model->getChanges());

            if ($cambios === []) {
                return;
            }

            $anteriores = $model->datosAuditables(array_intersect_key($model->getOriginal(), $cambios));
            $model->auditar('ACTUALIZAR', 'Actualizó', $anteriores, $cambios);
        });

        static::deleted(function (self $model): void {
            $model->auditar('ELIMINAR', 'Eliminó', $model->datosAuditables($model->getAttributes()), null);
        });
    }

    public function etiquetaAuditoria(): string
    {
        return property_exists($this, 'etiquetaAuditoria')
            ? $this->etiquetaAuditoria
            : Str::snake(class_basename($this), ' ');
    }

    /**
     * @param  array<string, mixed>|null  $anteriores
     * @param  array<string, mixed>|null  $nuevos
     */
    protected function auditar(string $accion, string $verbo, ?array $anteriores, ?array $nuevos): void
    {
        $etiqueta = $this->etiquetaAuditoria();
        $nombre = method_exists($this, 'nombreAuditoria') ? $this->nombreAuditoria() : $this->getAttribute('nombre');
        $descripcion = trim("{$verbo} {$etiqueta} #{$this->getKey()}".($nombre ? " «{$nombre}»" : ''));

        Auditoria::registrar(
            accion: $accion.'_'.Str::upper(Str::snake($etiqueta)),
            descripcion: $descripcion,
            entidad: $this,
            datosAnteriores: $anteriores,
            datosNuevos: $nuevos,
        );
    }

    /**
     * Quita atributos ignorados y oculta los valores de los atributos $hidden (ej. contraseñas).
     *
     * @param  array<string, mixed>  $atributos
     * @return array<string, mixed>
     */
    protected function datosAuditables(array $atributos): array
    {
        $excluidos = array_merge(
            self::$atributosIgnorados,
            property_exists($this, 'excluirDeAuditoria') ? $this->excluirDeAuditoria : [],
        );

        $datos = array_diff_key($atributos, array_flip($excluidos));

        foreach ($this->getHidden() as $oculto) {
            if (array_key_exists($oculto, $datos)) {
                $datos[$oculto] = '[oculto]';
            }
        }

        return $datos;
    }
}
