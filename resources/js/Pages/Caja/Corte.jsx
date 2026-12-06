import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { CalendarDays, Clock, UserRound, Tag, Info, ChartBar, CircleCheck, History } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import SelectorSucursal from '@/Components/SelectorSucursal';
import './Corte.css';
import { monedaExacta as currency, sumarDecimales, restarDecimales } from '@/Components/monedaExacta';

const fechaHora = (iso) => new Date(iso).toLocaleString('es-BO', { timeZone: 'America/La_Paz', hour12: false });

function ReadOnlyField({ label, icon: Icon, value }) {
    return <label className="corte-field"><span className="corte-label">{label}</span><span className="corte-input-group corte-readonly"><span className="corte-addon"><Icon size={15} aria-hidden="true" /></span><input readOnly value={value} /></span></label>;
}

function AmountField({ id, label, value, onChange, help, error }) {
    return <div className="corte-field"><label htmlFor={id} className="corte-label">{label}</label><div className="corte-input-group"><span className="corte-addon">Bs</span><input id={id} type="number" min="0" step="0.01" required value={value} onChange={(event) => onChange(event.target.value)} aria-describedby={`${id}-help`} /></div><p id={`${id}-help`} className="corte-help"><Info size={13} fill="currentColor" aria-hidden="true" /><span>{error || help}</span></p></div>;
}

export default function Corte({ resumen, cortes, sucursal_actual, sucursales }) {
    const { auth } = usePage().props;
    const form = useForm({ sucursal_id: sucursal_actual?.id ?? '', caja_inicial: '', efectivo_contado: '', observaciones: '' });
    const inicial = form.data.caja_inicial || '0';
    const contado = form.data.efectivo_contado || '0';
    const esperado = sumarDecimales([inicial, resumen.efectivo]);
    const diferencia = restarDecimales(contado, esperado);
    const registrar = (event) => {
        event.preventDefault();
        form.post(route('caja.corte.store'), { preserveScroll: true, onSuccess: () => form.reset('caja_inicial', 'efectivo_contado', 'observaciones') });
    };
    const filas = [
        { label: 'Caja inicial:', value: inicial, className: 'corte-initial' },
        { label: 'Ventas efectivo:', value: resumen.efectivo },
        { label: 'Ventas tarjeta:', value: resumen.tarjeta },
        { label: 'Ventas QR:', value: resumen.qr },
        { label: 'Efectivo esperado:', value: esperado, className: 'corte-expected' },
        { label: 'Efectivo contado:', value: contado },
        { label: 'Sobrante/Faltante:', value: diferencia, className: diferencia < 0 ? 'corte-shortage' : diferencia > 0 ? 'corte-surplus' : 'corte-balanced' },
        { label: 'Total ventas:', value: resumen.total, className: 'corte-total' },
    ];

    return (
        <AuthenticatedLayout contentClassName="p-0">
            <Head title="Corte de Caja" />
            <div className="corte-page">
                <nav aria-label="Ruta de navegación" className="corte-breadcrumb"><Link href={route('dashboard')}>Inicio</Link><span aria-hidden="true">/</span><span>{sucursal_actual?.nombre ?? 'Sin sucursal'}</span></nav>
                <section aria-labelledby="corte-title" className="corte-card">
                    <div className="flex flex-wrap items-center justify-between gap-3"><h1 id="corte-title">Registro de Corte de Caja</h1><SelectorSucursal sucursales={sucursales} valor={sucursal_actual?.id} ruta="caja.corte" /></div>
                    <form onSubmit={registrar} className="corte-columns">
                        <div className="corte-form">
                            <div className="corte-metadata">
                                <ReadOnlyField label="Turno desde" icon={CalendarDays} value={fechaHora(resumen.desde)} />
                                <ReadOnlyField label="Ventas del turno" icon={Clock} value={`${resumen.cantidad} ventas`} />
                                <ReadOnlyField label="Usuario" icon={UserRound} value={auth?.user?.nombre ?? ''} />
                                <ReadOnlyField label="Tipo de registro" icon={Tag} value="Corte de Caja" />
                            </div>
                            <AmountField id="caja-inicial" label="Caja inicial" value={form.data.caja_inicial} onChange={(valor) => form.setData('caja_inicial', valor)} help="Dinero que había en caja al empezar tu turno" error={form.errors.caja_inicial} />
                            <AmountField id="efectivo-contado" label="Total en efectivo contado" value={form.data.efectivo_contado} onChange={(valor) => form.setData('efectivo_contado', valor)} help="Cuenta los billetes y monedas que hay en caja ahora" error={form.errors.efectivo_contado} />
                            <div className="corte-field"><label htmlFor="observaciones" className="corte-label">Observaciones (opcional)</label><textarea id="observaciones" value={form.data.observaciones} onChange={(event) => form.setData('observaciones', event.target.value)} placeholder="Notas sobre el corte..." /></div>
                        </div>
                        <aside aria-labelledby="resumen-title" className="corte-summary">
                            <h2 id="resumen-title"><ChartBar size={21} aria-hidden="true" />Resumen del turno</h2>
                            <dl aria-live="polite">{filas.map(({ label, value, className = '' }) => <div key={label} className={`corte-summary-row ${className}`}><dt>{label}</dt><dd>{currency(value)}</dd></div>)}</dl>
                            {form.errors.sucursal_id && <p role="alert" className="text-sm text-red-600">{form.errors.sucursal_id}</p>}
                            <button type="submit" disabled={form.processing} className="corte-submit"><CircleCheck size={16} aria-hidden="true" />{form.processing ? 'Registrando…' : 'Registrar corte'}</button>
                        </aside>
                    </form>
                </section>
                {cortes.length > 0 && <section aria-labelledby="cortes-title" className="corte-card">
                    <h2 id="cortes-title" className="mb-4 flex items-center gap-2 text-lg font-semibold"><History size={19} aria-hidden="true" />Últimos cortes de la sucursal</h2>
                    <div className="overflow-x-auto"><table className="w-full min-w-[720px] text-left text-sm"><thead className="bg-gray-50 text-xs text-gray-500"><tr>{['Fecha', 'Usuario', 'Total ventas', 'Esperado', 'Contado', 'Diferencia', 'Observaciones'].map((titulo) => <th key={titulo} scope="col" className="px-3 py-2 font-semibold">{titulo}</th>)}</tr></thead>
                        <tbody className="divide-y divide-gray-100">{cortes.map((corte) => <tr key={corte.id}><td className="px-3 py-2">{fechaHora(corte.fecha)}</td><td className="px-3 py-2">{corte.usuario}</td><td className="px-3 py-2">{currency(corte.total_ventas)}</td><td className="px-3 py-2">{currency(corte.efectivo_esperado)}</td><td className="px-3 py-2">{currency(corte.efectivo_contado)}</td><td className={`px-3 py-2 font-semibold ${corte.sobrante_faltante < 0 ? 'text-red-600' : corte.sobrante_faltante > 0 ? 'text-amber-600' : 'text-emerald-600'}`}>{currency(corte.sobrante_faltante)}</td><td className="px-3 py-2 text-gray-500">{corte.observaciones || '—'}</td></tr>)}</tbody>
                    </table></div>
                </section>}
            </div>
        </AuthenticatedLayout>
    );
}
