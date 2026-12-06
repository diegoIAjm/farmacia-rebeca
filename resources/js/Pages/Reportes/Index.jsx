import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Download, Store, Trophy, Filter } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './Reportes.css';

const tabs = [{ id: 'ventas', ruta: 'reportes.ventas', label: 'Ventas', icon: Store }, { id: 'ranking', ruta: 'reportes.ranking', label: 'Ranking', icon: Trophy }];
import { monedaExacta as money, sumarDecimales, promedioCentavos } from '@/Components/monedaExacta';
const fecha = (iso) => iso.split('-').reverse().join('/');
const inputClass = 'mt-1.5 block w-full rounded-lg border-gray-200 text-sm text-gray-600 focus:border-teal-500 focus:ring-teal-500';

export default function Reportes({ tab, filas, sucursales, filters }) {
    const [filtros, setFiltros] = useState({ desde: filters.desde, hasta: filters.hasta, sucursal_id: filters.sucursal_id ?? '' });
    const fechasInvalidas = filtros.desde && filtros.hasta && filtros.desde > filtros.hasta;
    const actual = tabs.find((item) => item.id === tab);
    const actualizar = (event) => setFiltros((valores) => ({ ...valores, [event.target.name]: event.target.value }));
    const filtrar = (event) => {
        event.preventDefault();
        if (!fechasInvalidas) router.get(route(actual.ruta), Object.fromEntries(Object.entries(filtros).filter(([, valor]) => valor !== '')), { preserveState: true, replace: true });
    };
    const totalGeneral = sumarDecimales(filas.map((fila) => fila.total));
    const transacciones = filas.reduce((suma, fila) => suma + fila.transacciones, 0);
    const nombreSucursal = sucursales.find((sucursal) => String(sucursal.id) === String(filters.sucursal_id))?.nombre;

    return (
        <AuthenticatedLayout>
            <Head title="Reportes" />
            <div className="reports-page mx-auto max-w-screen-2xl space-y-6">
                <header className="flex flex-wrap items-center justify-between gap-4"><div><h1 className="text-2xl font-bold tracking-tight text-gray-800">Reportes</h1><p className="reports-no-print mt-1 text-sm text-gray-500">Solo se cuentan ventas completadas (las anuladas no suman).</p></div><button type="button" onClick={() => window.print()} title="Guardar como PDF desde el diálogo de impresión" className="reports-no-print inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700"><Download size={18} aria-hidden="true" />Exportar a PDF</button></header>
                <section className="reports-card overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                    <nav aria-label="Tipos de reporte" className="reports-no-print flex overflow-x-auto border-b border-gray-100 px-5">{tabs.map(({ id, ruta, label, icon: Icon }) => <Link key={id} href={route(ruta)} data={{ desde: filters.desde, hasta: filters.hasta }} aria-current={tab === id ? 'page' : undefined} className={`inline-flex shrink-0 items-center gap-2 border-b-2 px-5 py-5 text-sm font-semibold ${tab === id ? 'border-teal-600 text-teal-600' : 'border-transparent text-gray-400 hover:text-gray-600'}`}><Icon size={18} aria-hidden="true" />{label}</Link>)}</nav>
                    <div className="p-5 sm:p-6">
                        <h2 className="text-lg font-semibold text-gray-800">{tab === 'ventas' ? 'Ventas por sucursal' : 'Ranking de vendedores'}</h2>
                        <form onSubmit={filtrar} className="reports-no-print mt-5 flex flex-wrap items-end gap-4 rounded-xl bg-gray-50 p-4">
                            <label className="min-w-40 text-xs font-medium text-gray-500">Desde<input type="date" name="desde" value={filtros.desde} onChange={actualizar} max={filtros.hasta || undefined} className={inputClass} /></label>
                            <label className="min-w-40 text-xs font-medium text-gray-500">Hasta<input type="date" name="hasta" value={filtros.hasta} onChange={actualizar} min={filtros.desde || undefined} aria-invalid={Boolean(fechasInvalidas)} className={inputClass} /></label>
                            {tab === 'ranking' && sucursales.length > 1 && <label className="min-w-44 text-xs font-medium text-gray-500">Sucursal<select name="sucursal_id" value={filtros.sucursal_id} onChange={actualizar} className={inputClass}><option value="">Todas las sucursales</option>{sucursales.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}</select></label>}
                            <button type="submit" className="inline-flex items-center gap-2 rounded-lg bg-teal-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-700"><Filter size={16} aria-hidden="true" />Filtrar</button>
                            {fechasInvalidas && <p role="alert" className="w-full text-sm text-red-600">La fecha Desde debe ser anterior o igual a Hasta.</p>}
                        </form>
                        <p className="mt-4 text-xs text-gray-400">Período: {fecha(filters.desde)} al {fecha(filters.hasta)}{tab === 'ranking' && ` · ${nombreSucursal ?? 'Todas las sucursales'}`}</p>
                        <div className="reports-table mt-5 overflow-x-auto rounded-lg border border-gray-100">
                            {tab === 'ventas' && <table className="w-full min-w-[550px] text-left text-sm"><thead><tr><th>Sucursal</th><th className="text-right">Total ventas</th><th className="text-right">Transacciones</th><th className="text-right">Ticket promedio</th></tr></thead><tbody>{filas.map((fila) => <tr key={fila.id}><td className="font-semibold">{fila.nombre}</td><td className="text-right font-semibold text-teal-600">{money(fila.total)}</td><td className="text-right">{fila.transacciones}</td><td className="text-right">{money(promedioCentavos(fila.total, fila.transacciones))}</td></tr>)}</tbody><tfoot><tr><th>Total</th><td className="text-right font-bold text-teal-700">{money(totalGeneral)}</td><td className="text-right font-bold">{transacciones}</td><td className="text-right font-bold">{money(promedioCentavos(totalGeneral, transacciones))}</td></tr></tfoot></table>}
                            {tab === 'ranking' && <table className="w-full min-w-[600px] text-left text-sm"><thead><tr><th>Vendedor</th><th>Sucursal</th><th className="text-right">Ventas totales</th><th className="text-right">Transacciones</th></tr></thead><tbody>{filas.map((fila, index) => <tr key={`${fila.id}-${fila.sucursal}`}><td><span className="inline-flex items-center gap-3"><span className={`flex h-7 w-7 items-center justify-center rounded-full text-xs font-semibold ${index === 0 ? 'bg-amber-50 text-amber-600' : 'bg-gray-100 text-gray-400'}`}>{index === 0 ? <Trophy size={15} aria-label="Primer lugar" /> : index + 1}</span><span className="font-semibold">{fila.vendedor}</span></span></td><td>{fila.sucursal}</td><td className="text-right font-semibold text-teal-600">{money(fila.total)}</td><td className="text-right">{fila.transacciones}</td></tr>)}{!filas.length && <tr><td colSpan={4} className="py-12 text-center text-gray-400">No hay ventas en este período.</td></tr>}</tbody></table>}
                        </div>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
