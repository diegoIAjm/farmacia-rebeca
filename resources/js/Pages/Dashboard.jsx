import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { Store, TrendingUp, AlertTriangle, Trophy, Crown, Globe2, CalendarDays, UserRound } from 'lucide-react';

const colores = ['#0d9488', '#6ee7b7', '#3b82f6', '#f59e0b', '#a855f7', '#ef4444'];
const money = (value) => `Bs ${Number(value).toLocaleString('es-BO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const fechaLocal = (date, options) => date.toLocaleDateString('es-BO', { timeZone: 'America/La_Paz', ...options });
const diaCorto = (iso) => { const [, mes, dia] = iso.split('-'); return `${dia}/${mes}`; };

function SalesChart({ dias, sucursales }) {
    const maximo = Math.max(1, ...dias.flatMap((dia) => Object.values(dia.montos)));
    const escala = 220 / maximo;
    const ancho = Math.min(26, 60 / Math.max(1, sucursales.length));
    const marcas = [0, 0.25, 0.5, 0.75, 1].map((factor) => maximo * factor);

    return (
        <div>
            <div className="mb-4 flex flex-wrap gap-5 text-xs text-gray-500">{sucursales.map((sucursal, index) => <span key={sucursal.id} className="flex items-center gap-2"><span className="h-2.5 w-2.5 rounded-sm" style={{ backgroundColor: colores[index % colores.length] }} />{sucursal.nombre}</span>)}</div>
            <svg viewBox="0 0 680 300" className="w-full" role="img" aria-labelledby="sales-chart-title">
                <title id="sales-chart-title">Ventas de los últimos 7 días por sucursal</title>
                {marcas.map((valor) => <g key={valor}><line x1="64" x2="664" y1={250 - valor * escala} y2={250 - valor * escala} stroke="#f0f2f5" /><text x="58" y={254 - valor * escala} textAnchor="end" fontSize="11" fill="#9ca3af">{Math.round(valor)}</text></g>)}
                {dias.map((dia, index) => {
                    const centro = 100 + index * 84;
                    const inicio = centro - (ancho * sucursales.length) / 2;
                    return <g key={dia.fecha}>
                        {sucursales.map((sucursal, serie) => { const monto = dia.montos[sucursal.id] ?? 0; return <rect key={sucursal.id} x={inicio + serie * ancho} y={250 - monto * escala} width={ancho - 3} height={monto * escala} rx="3" fill={colores[serie % colores.length]}><title>{diaCorto(dia.fecha)} · {sucursal.nombre}: {money(monto)}</title></rect>; })}
                        <text x={centro} y="277" textAnchor="middle" fontSize="11" fill="#9ca3af">{diaCorto(dia.fecha)}</text>
                    </g>;
                })}
            </svg>
            <table className="sr-only"><caption>Ventas diarias por sucursal en bolivianos</caption><thead><tr><th>Día</th>{sucursales.map((sucursal) => <th key={sucursal.id}>{sucursal.nombre}</th>)}</tr></thead><tbody>{dias.map((dia) => <tr key={dia.fecha}><th>{diaCorto(dia.fecha)}</th>{sucursales.map((sucursal) => <td key={sucursal.id}>{money(dia.montos[sucursal.id] ?? 0)}</td>)}</tr>)}</tbody></table>
        </div>
    );
}

export default function Dashboard({ sucursales, ventas_mes, mis_ventas_hoy, ultimos_dias, ranking, stock_critico }) {
    const { auth } = usePage().props;
    const user = auth?.user;
    const global = user?.es_superadmin;
    const kpis = [
        ...sucursales.map((sucursal) => ({ label: `Ventas hoy · ${sucursal.nombre}`, value: money(sucursal.ventas_hoy), icon: Store, detail: `${sucursal.cantidad_hoy} ventas` })),
        { label: 'Ventas del mes', value: money(ventas_mes), icon: TrendingUp, detail: global ? `Consolidado de ${sucursales.length} sucursales` : (user?.sucursal_nombre ?? '') },
        ...(global ? [] : [{ label: 'Mis ventas hoy', value: money(mis_ventas_hoy), icon: UserRound, detail: user?.nombre }]),
        { label: 'Stock crítico', value: String(stock_critico.total), icon: AlertTriangle, detail: 'Productos por reponer', alert: stock_critico.total > 0 },
    ];

    return (
        <AuthenticatedLayout>
            <Head title="Inicio" />
            <div className="mx-auto max-w-screen-2xl space-y-6">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div><div className="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-widest text-teal-600"><Globe2 size={15} aria-hidden="true" />Farmacias Rebeca · {user?.rol_etiqueta}</div><h1 className="text-2xl font-bold tracking-tight text-gray-800 sm:text-3xl">{global ? 'Panel de Control Global' : user?.sucursal_nombre ?? 'Inicio'}</h1><p className="mt-2 text-sm text-gray-500">Hola, <span className="font-semibold text-gray-700">{user?.nombre}</span>.</p></div>
                    <span className="flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs text-gray-500"><CalendarDays size={15} aria-hidden="true" />{fechaLocal(new Date(), { day: 'numeric', month: 'long', year: 'numeric' })}</span>
                </header>
                {!sucursales.length && <p className="rounded-2xl border border-amber-100 bg-amber-50 p-5 text-sm text-amber-800">Tu usuario no tiene una sucursal activa asignada. Pide al administrador que te asigne una.</p>}
                <section aria-label="Indicadores" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">{kpis.map(({ label, value, icon: Icon, detail, alert }) => <article key={label} className={`rounded-2xl border p-5 shadow-sm ${alert ? 'border-rose-100 bg-rose-50/70' : 'border-gray-100 bg-white'}`}><div className="flex items-start justify-between gap-2"><h2 className="text-sm font-medium text-gray-500">{label}</h2><span className={`rounded-xl p-2.5 ${alert ? 'bg-rose-100 text-rose-500' : 'bg-teal-50 text-teal-600'}`}><Icon size={21} aria-hidden="true" /></span></div><p className={`mt-3 text-3xl font-bold tracking-tight ${alert ? 'text-rose-600' : 'text-gray-800'}`}>{value}</p><p className={`mt-2 text-xs ${alert ? 'text-rose-500' : 'text-gray-400'}`}>{detail}</p></article>)}</section>
                <div className="grid items-stretch gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
                    <section aria-labelledby="weekly-sales-title" className="min-w-0 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6"><h2 id="weekly-sales-title" className="text-base font-bold text-gray-800">Ventas por sucursal</h2><p className="mb-6 mt-1 text-xs text-gray-400">Últimos 7 días · Montos en Bs</p><SalesChart dias={ultimos_dias} sucursales={sucursales} /></section>
                    <section aria-labelledby="ranking-title" className="min-w-0 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6"><div className="mb-5 flex items-center gap-2"><Trophy size={20} className="text-teal-600" aria-hidden="true" /><h2 id="ranking-title" className="text-base font-bold text-gray-800">Ranking de vendedores (hoy)</h2></div>
                        <ol className="space-y-2">{ranking.map((vendedor, index) => <li key={`${vendedor.nombre}-${vendedor.sucursal}`} className={`flex items-center gap-3 rounded-xl p-3 ${index === 0 ? 'bg-teal-50' : ''}`}><span className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-semibold ${index === 0 ? 'bg-amber-100 text-amber-600' : 'bg-gray-100 text-gray-400'}`}>{index === 0 ? <Crown size={19} aria-label="Primer lugar" /> : index + 1}</span><div className="min-w-0 flex-1"><p className="truncate text-sm font-semibold text-gray-700">{vendedor.nombre}</p><p className="mt-1 text-xs text-gray-400">{vendedor.sucursal} · {vendedor.cantidad} ventas</p></div><p className="shrink-0 text-sm font-bold text-teal-600">{money(vendedor.monto)}</p></li>)}</ol>
                        {!ranking.length && <p className="py-10 text-center text-sm text-gray-400">Todavía no hay ventas hoy.</p>}
                    </section>
                </div>
                <section aria-labelledby="stock-title" className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                    <div className="flex flex-wrap items-center justify-between gap-3 p-5 sm:p-6"><div className="flex items-start gap-3"><span className="rounded-lg bg-rose-50 p-2 text-rose-500"><AlertTriangle size={20} aria-hidden="true" /></span><div><h2 id="stock-title" className="text-base font-bold text-gray-800">Productos con stock crítico</h2><p className="mt-1 text-xs text-gray-400">Stock vigente igual o menor a su mínimo</p></div></div>{stock_critico.total > 0 && <span className="rounded-full bg-rose-50 px-3 py-1 text-xs font-medium text-rose-600">{stock_critico.total} productos en alerta</span>}</div>
                    {stock_critico.productos.length > 0
                        ? <div className="overflow-x-auto"><table className="w-full min-w-[520px] text-left text-sm"><thead className="border-y border-gray-100 bg-gray-50 text-xs text-gray-400"><tr><th scope="col" className="px-6 py-3 font-medium">Nombre</th><th scope="col" className="px-6 py-3 font-medium">Sucursal</th><th scope="col" className="px-6 py-3 text-right font-medium">Stock / mínimo</th></tr></thead><tbody className="divide-y divide-gray-100">{stock_critico.productos.map((producto) => <tr key={`${producto.nombre}-${producto.sucursal}`} className="hover:bg-gray-50/60"><td className="px-6 py-4 font-medium text-gray-700">{producto.nombre}</td><td className="px-6 py-4 text-gray-500">{producto.sucursal}</td><td className="px-6 py-4 text-right"><span className="inline-flex min-w-16 justify-center rounded-md bg-rose-50 px-2 py-1 text-xs font-bold text-rose-600">{producto.stock} / {producto.minimo}</span></td></tr>)}</tbody></table></div>
                        : <p className="border-t border-gray-100 px-6 py-8 text-center text-sm text-gray-400">Sin productos en alerta. <Link href={route('inventario.index')} className="text-teal-600 underline">Ver inventario</Link></p>}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
