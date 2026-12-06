import { Head, router } from '@inertiajs/react';
import { Store, Trophy, Receipt, TrendingUp } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';

const periodos = [
    { value: 'hoy', label: 'Hoy' },
    { value: 'semana', label: 'Esta semana' },
    { value: 'mes', label: 'Este mes' },
    { value: 'anio', label: 'Este año' },
    { value: 'todo', label: 'Todo' },
];
import { monedaExacta } from '@/Components/monedaExacta';

export default function Sucursales({ sucursales, total_general, filters }) {
    const lider = sucursales[0]?.total_vendido > 0 ? sucursales[0] : null;
    const maximo = lider?.total_vendido ?? 0;
    const cantidadTotal = sucursales.reduce((suma, sucursal) => suma + sucursal.cantidad_ventas, 0);
    const cambiarPeriodo = (periodo) => router.get(route('ventas.sucursales'), { periodo }, { preserveState: true, preserveScroll: true, replace: true });

    const tarjetas = [
        { label: 'Sucursal líder', value: lider ? lider.nombre : 'Sin ventas', icon: Trophy, color: 'bg-amber-50 text-amber-600' },
        { label: 'Total vendido', value: monedaExacta(total_general), icon: TrendingUp, color: 'bg-emerald-50 text-emerald-600' },
        { label: 'Ventas registradas', value: cantidadTotal.toLocaleString('es-BO'), icon: Receipt, color: 'bg-blue-50 text-blue-600' },
    ];

    return (
        <AuthenticatedLayout>
            <Head title="Ventas por Sucursal" />
            <div className="mx-auto max-w-screen-2xl space-y-6">
                <header className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-gray-800">Ventas por Sucursal</h1>
                        <p className="mt-1 text-sm text-gray-500">Compara qué sucursal vende más. Solo se cuentan ventas completadas.</p>
                    </div>
                    <div role="group" aria-label="Periodo" className="flex flex-wrap gap-1 rounded-lg border border-gray-200 bg-white p-1">
                        {periodos.map((periodo) => (
                            <button
                                key={periodo.value}
                                type="button"
                                onClick={() => cambiarPeriodo(periodo.value)}
                                aria-pressed={filters.periodo === periodo.value}
                                className={`rounded-md px-3 py-1.5 text-sm font-medium transition ${filters.periodo === periodo.value ? 'bg-teal-600 text-white' : 'text-gray-500 hover:bg-teal-50 hover:text-teal-600'}`}
                            >
                                {periodo.label}
                            </button>
                        ))}
                    </div>
                </header>

                <section aria-label="Resumen" className="grid gap-4 sm:grid-cols-3">
                    {tarjetas.map(({ label, value, icon: IconoTarjeta, color }) => (
                        <div key={label} className="flex items-center gap-4 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
                            <div className={`rounded-xl p-3 ${color}`}><IconoTarjeta size={22} aria-hidden="true" /></div>
                            <div className="min-w-0">
                                <p className="text-xs font-medium text-gray-500">{label}</p>
                                <p className="truncate text-lg font-bold text-gray-800">{value}</p>
                            </div>
                        </div>
                    ))}
                </section>

                <section aria-label="Ranking de sucursales" className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="border-b border-gray-100 bg-gray-50 text-xs text-gray-500">
                                <tr>
                                    {['#', 'Sucursal', 'Total vendido', 'N° ventas', 'Ticket promedio', '% del total'].map((heading) => (
                                        <th key={heading} scope="col" className="px-5 py-4 font-semibold">{heading}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {sucursales.map((sucursal, index) => {
                                    const porcentaje = total_general > 0 ? (sucursal.total_vendido / total_general) * 100 : 0;
                                    const ancho = maximo > 0 ? (sucursal.total_vendido / maximo) * 100 : 0;
                                    const esLider = lider?.id === sucursal.id;
                                    return (
                                        <tr key={sucursal.id} className={esLider ? 'bg-amber-50/40' : 'hover:bg-gray-50/60'}>
                                            <td className="px-5 py-5 font-semibold text-gray-400">{esLider ? <Trophy size={18} className="text-amber-500" aria-label="Primer lugar" /> : index + 1}</td>
                                            <td className="px-5 py-5">
                                                <div className="flex items-center gap-2 font-semibold text-gray-700">
                                                    <Store size={17} className="text-teal-600" aria-hidden="true" />
                                                    {sucursal.nombre}
                                                    {!sucursal.activa && <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-500">Inactiva</span>}
                                                </div>
                                            </td>
                                            <td className="px-5 py-5">
                                                <div className="font-semibold text-gray-800">{monedaExacta(sucursal.total_vendido)}</div>
                                                <div className="mt-2 h-1.5 w-full max-w-[200px] rounded-full bg-gray-100" aria-hidden="true">
                                                    <div className="h-1.5 rounded-full bg-teal-500" style={{ width: `${ancho}%` }} />
                                                </div>
                                            </td>
                                            <td className="px-5 py-5 text-gray-600">{sucursal.cantidad_ventas.toLocaleString('es-BO')}</td>
                                            <td className="px-5 py-5 text-gray-600">{monedaExacta(sucursal.ticket_promedio)}</td>
                                            <td className="px-5 py-5 text-gray-600">{porcentaje.toFixed(1)}%</td>
                                        </tr>
                                    );
                                })}
                                {!sucursales.length && (
                                    <tr>
                                        <td colSpan={6} className="px-5 py-16 text-center text-gray-400">
                                            <Store size={30} className="mx-auto mb-3" aria-hidden="true" />
                                            No hay sucursales registradas.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
