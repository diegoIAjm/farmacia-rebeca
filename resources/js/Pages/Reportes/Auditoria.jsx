import { Fragment, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { Filter, ChevronRight, History } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Paginacion from '@/Components/Paginacion';

const fechaHora = (iso) => new Date(iso).toLocaleString('es-BO', { timeZone: 'America/La_Paz', hour12: false });
const inputClass = 'mt-1.5 block w-full rounded-lg border-gray-200 text-sm text-gray-600 focus:border-teal-500 focus:ring-teal-500';
const colorAccion = (accion) => {
    if (/ELIMINAR|BAJA|CANCELAR|RECHAZAR|FALLIDO|DIFERENCIAS/.test(accion)) return 'bg-red-50 text-red-600';
    if (/SESION/.test(accion)) return 'bg-gray-100 text-gray-600';
    if (/CREAR|INGRESO|RECIBIR|APROBAR|ENVIAR/.test(accion)) return 'bg-emerald-50 text-emerald-700';
    return 'bg-blue-50 text-blue-600';
};
const valor = (dato) => (dato === null || dato === undefined ? '—' : typeof dato === 'object' ? JSON.stringify(dato) : String(dato));

function Cambios({ anteriores, nuevos }) {
    const campos = [...new Set([...Object.keys(anteriores ?? {}), ...Object.keys(nuevos ?? {})])];
    if (!campos.length) return <p className="text-gray-400">Sin datos adicionales.</p>;

    return (
        <table className="w-full text-xs">
            <thead><tr className="text-left text-gray-400"><th className="py-1 pr-4 font-medium">Campo</th><th className="pr-4 font-medium">Antes</th><th className="font-medium">Después</th></tr></thead>
            <tbody>{campos.map((campo) => <tr key={campo} className="border-t border-gray-100 align-top"><td className="py-1 pr-4 font-semibold text-gray-600">{campo}</td><td className="break-all pr-4 text-red-600">{valor(anteriores?.[campo])}</td><td className="break-all text-emerald-700">{valor(nuevos?.[campo])}</td></tr>)}</tbody>
        </table>
    );
}

export default function Auditoria({ registros, acciones, usuarios, sucursales, filters }) {
    const [filtros, setFiltros] = useState(filters);
    const [abiertos, setAbiertos] = useState({});
    const fechasInvalidas = filtros.desde && filtros.hasta && filtros.desde > filtros.hasta;
    const cambiar = (event) => setFiltros((actual) => ({ ...actual, [event.target.name]: event.target.value }));
    const aplicar = (event) => {
        event.preventDefault();
        if (fechasInvalidas) return;
        router.get(route('reportes.auditoria'), Object.fromEntries(Object.entries(filtros).filter(([, v]) => v !== '' && v !== null)), { preserveState: true, preserveScroll: true });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Auditoría" />
            <div className="mx-auto max-w-screen-2xl space-y-6">
                <header>
                    <h1 className="text-2xl font-bold tracking-tight text-gray-800">Auditoría del sistema</h1>
                    <p className="mt-1 text-sm text-gray-500">Registro inalterable de quién hizo qué y cuándo: sesiones, inventario, precios, solicitudes, transferencias y usuarios.</p>
                </header>

                <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6">
                    <form onSubmit={aplicar} className="grid gap-4 rounded-xl bg-gray-50 p-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(5,minmax(0,1fr))_auto] lg:items-end">
                        <label className="text-xs font-medium text-gray-500">Buscar<input name="search" type="search" value={filtros.search} onChange={cambiar} placeholder="Texto o usuario…" className={inputClass} /></label>
                        <label className="text-xs font-medium text-gray-500">Acción<select name="accion" value={filtros.accion} onChange={cambiar} className={inputClass}><option value="">Todas</option>{acciones.map((accion) => <option key={accion} value={accion}>{accion}</option>)}</select></label>
                        <label className="text-xs font-medium text-gray-500">Usuario<select name="user_id" value={filtros.user_id} onChange={cambiar} className={inputClass}><option value="">Todos</option>{usuarios.map((user) => <option key={user.id} value={user.id}>{user.nombre}</option>)}</select></label>
                        <label className="text-xs font-medium text-gray-500">Sucursal<select name="sucursal_id" value={filtros.sucursal_id} onChange={cambiar} className={inputClass}><option value="">Todas</option>{sucursales.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}</select></label>
                        <label className="text-xs font-medium text-gray-500">Desde<input name="desde" type="date" value={filtros.desde} onChange={cambiar} max={filtros.hasta || undefined} className={inputClass} /></label>
                        <label className="text-xs font-medium text-gray-500">Hasta<input name="hasta" type="date" value={filtros.hasta} onChange={cambiar} min={filtros.desde || undefined} aria-invalid={Boolean(fechasInvalidas)} className={inputClass} /></label>
                        <button type="submit" className="inline-flex items-center justify-center gap-2 rounded-lg bg-teal-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-700"><Filter size={16} aria-hidden="true" />Filtrar</button>
                        {fechasInvalidas && <p role="alert" className="text-sm text-red-600 sm:col-span-full">La fecha Desde debe ser anterior o igual a Hasta.</p>}
                    </form>

                    <div className="mt-5 overflow-x-auto rounded-lg border border-gray-100">
                        <table className="w-full min-w-[1000px] text-left text-xs">
                            <thead className="bg-gray-50 text-gray-500"><tr>{['', 'Fecha/Hora', 'Usuario', 'Sucursal', 'Acción', 'Detalle', 'IP'].map((label) => <th key={label} scope="col" className="px-3 py-3 font-semibold">{label}</th>)}</tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {registros.data.map((registro) => {
                                    const abierto = Boolean(abiertos[registro.id]);
                                    const tieneDatos = registro.datos_anteriores || registro.datos_nuevos;
                                    return <Fragment key={registro.id}>
                                        <tr className="align-top hover:bg-gray-50/60">
                                            <td className="px-3 py-3">{tieneDatos && <button type="button" onClick={() => setAbiertos((actual) => ({ ...actual, [registro.id]: !abierto }))} aria-expanded={abierto} aria-label={`${abierto ? 'Ocultar' : 'Ver'} cambios del registro ${registro.id}`} className="rounded p-0.5 text-gray-400 hover:bg-gray-100"><ChevronRight size={16} className={`transition-transform ${abierto ? 'rotate-90' : ''}`} /></button>}</td>
                                            <td className="whitespace-nowrap px-3 py-3 text-gray-500">{fechaHora(registro.fecha)}</td>
                                            <td className="whitespace-nowrap px-3 py-3 font-semibold text-gray-700">{registro.usuario}</td>
                                            <td className="whitespace-nowrap px-3 py-3 text-gray-500">{registro.sucursal ?? 'Global'}</td>
                                            <td className="px-3 py-3"><span className={`whitespace-nowrap rounded-md px-2 py-1 text-[10px] font-semibold ${colorAccion(registro.accion)}`}>{registro.accion}</span></td>
                                            <td className="min-w-72 px-3 py-3 leading-relaxed text-gray-600">{registro.descripcion}{registro.entidad && <span className="ml-1 text-gray-400">({registro.entidad})</span>}</td>
                                            <td className="whitespace-nowrap px-3 py-3 text-gray-400">{registro.ip ?? '—'}</td>
                                        </tr>
                                        {abierto && <tr className="bg-gray-50/70"><td /><td colSpan={6} className="px-3 py-3"><Cambios anteriores={registro.datos_anteriores} nuevos={registro.datos_nuevos} /></td></tr>}
                                    </Fragment>;
                                })}
                                {!registros.data.length && <tr><td colSpan={7} className="py-16 text-center text-gray-400"><History size={30} className="mx-auto mb-3" aria-hidden="true" />No hay registros para los filtros seleccionados.</td></tr>}
                            </tbody>
                        </table>
                    </div>
                    <div className="mt-4"><Paginacion paginador={registros} etiqueta="registros" /></div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
