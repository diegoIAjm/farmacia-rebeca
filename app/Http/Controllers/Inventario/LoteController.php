<?php

namespace App\Http\Controllers\Inventario;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventario\AjustarLoteRequest;
use App\Models\Auditoria;
use App\Models\LoteStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoteController extends Controller
{
    /**
     * Ajusta los datos y la cantidad de un lote, dejando el motivo en el kardex y la auditoría.
     */
    public function update(AjustarLoteRequest $request, LoteStock $lote): RedirectResponse
    {
        $this->autorizarSucursal($request, $lote->sucursal_id);
        $user = $request->user();
        $data = $request->validated();

        DB::transaction(function () use ($lote, $data, $user): void {
            $lote = LoteStock::query()->with('producto')->lockForUpdate()->findOrFail($lote->id);
            $numeroLote = mb_strtoupper(trim($data['lote']));

            $duplicado = LoteStock::query()
                ->where('producto_id', $lote->producto_id)
                ->where('sucursal_id', $lote->sucursal_id)
                ->where('lote', $numeroLote)
                ->whereKeyNot($lote->id)
                ->exists();

            if ($duplicado) {
                throw ValidationException::withMessages(['lote' => "Ya existe otro lote {$numeroLote} de este producto en la sucursal."]);
            }

            $antes = $this->datosLote($lote);

            $lote->update([
                'lote' => $numeroLote,
                'vencimiento' => $data['vencimiento'],
                'precio_compra' => $data['precio_compra'],
                'descuento_porcentaje' => $data['descuento_porcentaje'],
            ]);

            $diferencia = (int) $data['cantidad'] - $lote->cantidad;

            if ($diferencia !== 0) {
                $lote->registrarMovimiento('ajuste', $diferencia, $user, $lote, $data['motivo']);
            }

            $despues = $this->datosLote($lote->refresh());
            $cambios = array_diff_assoc($despues, $antes);

            if ($cambios === []) {
                return;
            }

            Auditoria::registrar(
                accion: 'AJUSTAR_LOTE',
                descripcion: "Ajustó el lote {$lote->lote} de «{$lote->producto->nombre}». Motivo: {$data['motivo']}",
                entidad: $lote,
                datosAnteriores: array_intersect_key($antes, $cambios),
                datosNuevos: $cambios,
                user: $user,
            );
        });

        return redirect()->back()->with('success', 'Lote actualizado.');
    }

    /**
     * Da de baja un lote (vencido, dañado, etc.): su stock pasa a cero. No se borra para conservar el historial.
     */
    public function destroy(Request $request, LoteStock $lote): RedirectResponse
    {
        $this->autorizarSucursal($request, $lote->sucursal_id);
        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'motivo.required' => 'Indica el motivo de la baja; queda registrado en la auditoría.',
        ]);
        $user = $request->user();

        DB::transaction(function () use ($lote, $data, $user): void {
            $lote = LoteStock::query()->with('producto')->lockForUpdate()->findOrFail($lote->id);
            $cantidad = $lote->cantidad;

            if ($cantidad === 0) {
                throw ValidationException::withMessages(['motivo' => 'El lote ya no tiene stock.']);
            }

            $lote->registrarMovimiento('baja', -$cantidad, $user, $lote, $data['motivo']);

            Auditoria::registrar(
                accion: 'BAJA_LOTE',
                descripcion: "Dio de baja {$cantidad} u. del lote {$lote->lote} de «{$lote->producto->nombre}». Motivo: {$data['motivo']}",
                entidad: $lote,
                datosAnteriores: ['cantidad' => $cantidad],
                datosNuevos: ['cantidad' => 0],
                user: $user,
            );
        });

        return redirect()->back()->with('success', 'Lote dado de baja.');
    }

    /**
     * @return array<string, string|int|float>
     */
    private function datosLote(LoteStock $lote): array
    {
        return [
            'lote' => $lote->lote,
            'vencimiento' => $lote->vencimiento->toDateString(),
            'precio_compra' => $lote->precio_compra,
            'cantidad' => $lote->cantidad,
            'descuento_porcentaje' => (float) $lote->descuento_porcentaje,
        ];
    }
}
