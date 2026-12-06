import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ReceiptText, Banknote, UserCircle, Eye, Filter, CreditCard, QrCode, Ban } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Paginacion from '@/Components/Paginacion';
import SelectorSucursal from '@/Components/SelectorSucursal';
import AnularVentaModal from './AnularVentaModal';

export const pagos = {
    efectivo: { label: 'Efectivo', icon: Banknote, clase: 'bg-[#d4edda] text-emerald-900' },
    qr: { label: 'QR', icon: QrCode, clase: 'bg-blue-100 text-blue-800' },
    tarjeta: { label: 'Tarjeta', icon: CreditCard, clase: 'bg-gray-100 text-gray-600' },
};
export { monedaExacta as bs } from '@/Components/monedaExacta';
import { monedaExacta as bs } from '@/Components/monedaExacta';
export const fechaHora = (iso) => new Date(iso).toLocaleString('es-BO', { timeZone: 'America/La_Paz', hour12: false });
const inputClass = 'h-10 w-full min-w-0 rounded border-gray-200 bg-white py-2 text-sm text-slate-800 focus:border-blue-500 focus:ring-blue-500';

export function MetodoPago({ metodo }) {
    const pago = pagos[metodo] ?? pagos.efectivo;
    const Icono = pago.icon;
    return <span className={`inline-flex items-center gap-1 rounded-full px-3 py-1 text-sm ${pago.clase}`}><Icono size={16} aria-hidden="true" />{pago.label}</span>;
}

export default function Historial({ ventas, usuarios, sucursal_actual, sucursales, filters, puede }) {
    const [filtros, setFiltros] = useState({ user_id: '', desde: '', hasta: '', metodo_pago: '', estado: '', search: '', ...filters });
    const [anulando, setAnulando] = useState(null);
    const fechasInvalidas = filtros.desde && filtros.hasta && filtros.desde > filtros.hasta;
    const actualizar = (event) => setFiltros((actual) => ({ ...actual, [event.target.name]: event.target.value }));
    const filtrar = (event) => {
        event.preventDefault();
        if (!fechasInvalidas) router.get(route('ventas.historial'), Object.fromEntries(Object.entries(filtros).filter(([, valor]) => valor !== '' && valor !== null)), { preserveState: true, replace: true });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Historial de Ventas" />
            <div className="flex min-h-full flex-col">
                <nav aria-label="Ruta de navegación" className="mb-4 flex flex-wrap items-center gap-3 text-sm text-slate-600"><Link href={route('dashboard')} className="text-blue-600 underline hover:text-blue-800">Inicio</Link><span aria-hidden="true">/</span><span>{sucursal_actual?.nombre ?? 'Sin sucursal'}</span></nav>
                <section aria-labelledby="history-title" className="flex-1 rounded-2xl bg-white p-4 shadow-sm sm:p-8">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <h1 id="history-title" className="text-xl font-normal text-gray-900">Historial de Ventas</h1>
                        <SelectorSucursal sucursales={sucursales} valor={filters.sucursal_id} ruta="ventas.historial" />
                    </div>
                    <form onSubmit={filtrar} className="mb-6 grid gap-3 border-b border-slate-200 pb-5 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
                        <input aria-label="Buscar" type="search" name="search" value={filtros.search} onChange={actualizar} placeholder="Código, cliente o CI" className={`${inputClass} xl:col-span-2`} />
                        {usuarios.length > 0 && <select aria-label="Usuario" name="user_id" value={filtros.user_id} onChange={actualizar} className={inputClass}><option value="">Todos los usuarios</option>{usuarios.map((usuario) => <option key={usuario.id} value={usuario.id}>{usuario.nombre}</option>)}</select>}
                        <input aria-label="Desde" type="date" name="desde" value={filtros.desde} onChange={actualizar} max={filtros.hasta || undefined} className={inputClass} />
                        <input aria-label="Hasta" type="date" name="hasta" value={filtros.hasta} onChange={actualizar} min={filtros.desde || undefined} aria-invalid={Boolean(fechasInvalidas)} className={inputClass} />
                        <select aria-label="Tipo de pago" name="metodo_pago" value={filtros.metodo_pago} onChange={actualizar} className={inputClass}><option value="">Todos los pagos</option>{Object.entries(pagos).map(([id, pago]) => <option key={id} value={id}>{pago.label}</option>)}</select>
                        <select aria-label="Estado" name="estado" value={filtros.estado} onChange={actualizar} className={inputClass}><option value="">Todos los estados</option><option value="completada">Completadas</option><option value="anulada">Anuladas</option></select>
                        <button type="submit" className="inline-flex h-10 items-center justify-center gap-1 rounded bg-blue-600 px-3 text-sm font-medium text-white hover:bg-blue-700"><Filter size={17} aria-hidden="true" />Filtrar</button>
                        {fechasInvalidas && <p role="alert" className="text-sm text-red-600 sm:col-span-full">La fecha Desde debe ser anterior o igual a Hasta.</p>}
                    </form>
                    <p className="sr-only" role="status">{ventas.total} ventas encontradas</p>
                    <div className="space-y-4">
                        {ventas.data.map((venta) => <article key={venta.id} aria-labelledby={`sale-${venta.id}`} className={`rounded-lg border px-4 py-5 shadow-sm sm:px-6 ${venta.estado === 'anulada' ? 'border-red-200 bg-red-50/40' : 'border-gray-200 bg-white'}`}>
                            <div className="flex items-center justify-between gap-4 border-b border-gray-100 pb-4">
                                <h2 id={`sale-${venta.id}`} className="flex min-w-0 items-center gap-2 text-lg font-semibold text-slate-700"><ReceiptText size={22} className="shrink-0" aria-hidden="true" /><span className="break-all">{venta.codigo}</span>{venta.estado === 'anulada' && <span className="rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-semibold text-red-700">ANULADA</span>}{venta.es_historica && <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600" title="Importada del sistema antiguo">HISTÓRICA</span>}</h2>
                                <p className={`shrink-0 text-right text-2xl font-bold ${venta.estado === 'anulada' ? 'text-gray-400 line-through' : 'text-green-600'}`}>{bs(venta.total)}</p>
                            </div>
                            <dl className="grid grid-cols-2 gap-x-6 gap-y-4 py-4 text-sm sm:grid-cols-4">
                                {[['Fecha', fechaHora(venta.fecha)], ['Cliente', venta.cliente_nombre], ['Documento', venta.cliente_documento], ['Tipo de pago', <MetodoPago metodo={venta.metodo_pago} />]].map(([label, valor]) => <div key={label} className="min-w-0"><dt className="mb-1 text-xs text-gray-500">{label}</dt><dd className="break-words text-slate-700">{valor}</dd></div>)}
                            </dl>
                            <div className="flex flex-wrap items-center justify-between gap-4 border-t border-gray-100 pt-4">
                                <p className="flex items-center gap-2 text-sm text-gray-500"><UserCircle size={18} aria-hidden="true" />{venta.usuario}</p>
                                <div className="ml-auto flex gap-2">
                                    <Link href={route('ventas.show', venta.id)} className="inline-flex items-center gap-1 rounded bg-cyan-500 px-4 py-2 text-sm text-black hover:bg-cyan-600"><Eye size={18} aria-hidden="true" />Ver detalle</Link>
                                    {puede.anular && venta.estado === 'completada' && !venta.es_historica && <button type="button" onClick={() => setAnulando(venta)} className="inline-flex items-center gap-1 rounded bg-rose-600 px-3 py-2 text-sm text-white hover:bg-rose-700"><Ban size={17} aria-hidden="true" />Anular</button>}
                                </div>
                            </div>
                        </article>)}
                        {!ventas.data.length && <p className="rounded-lg border border-dashed border-gray-300 p-12 text-center text-sm text-gray-500">No hay ventas que coincidan con los filtros.</p>}
                    </div>
                    <div className="mt-6"><Paginacion paginador={ventas} etiqueta="ventas" /></div>
                </section>
                <footer className="mt-6 py-6 text-center text-sm text-gray-500">Copyright © 2026 MMG DIGITAL SYSTEM</footer>
            </div>
            <AnularVentaModal venta={anulando} onClose={() => setAnulando(null)} />
        </AuthenticatedLayout>
    );
}
