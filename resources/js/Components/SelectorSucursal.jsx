import { router } from '@inertiajs/react';

/* Selector de sucursal para el superadmin: recarga la página con ?sucursal_id. */
export default function SelectorSucursal({ sucursales, valor, ruta, extra = {} }) {
    if (!sucursales?.length) return null;

    return (
        <label className="flex items-center gap-2 text-sm text-gray-600">
            Sucursal
            <select
                value={valor ?? ''}
                onChange={(event) => router.get(route(ruta), { ...extra, sucursal_id: event.target.value }, { preserveState: false, replace: true })}
                className="rounded-md border-gray-300 py-1.5 text-sm focus:border-teal-500 focus:ring-teal-500"
            >
                {sucursales.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}
            </select>
        </label>
    );
}
