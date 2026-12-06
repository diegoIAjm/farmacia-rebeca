import { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import { ArrowRightLeft, Filter, PackageCheck, Ban } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import SelectorSucursal from '@/Components/SelectorSucursal';
import './Transferencias.css';

const columnas = ['Código', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado'];
const estados = {
    en_transito: { label: 'En tránsito', clase: 'approved-badge approved-badge-warning' },
    recibida: { label: 'Recibida', clase: 'approved-badge' },
    recibida_con_diferencias: { label: 'Recibida con diferencias', clase: 'approved-badge approved-badge-danger' },
    cancelada: { label: 'Cancelada', clase: 'approved-badge approved-badge-muted' },
};
const inputClass = 'mt-1 block w-full rounded-md border-gray-300 text-sm focus:border-teal-500 focus:ring-teal-500';
const historicoNoOperativo = 'Registro histórico importado del sistema antiguo: no se puede transferir desde el sistema nuevo.';

/* «2026-02-22», «2026-02-22T19:55:36-04:00» o «28/2/2026» → «22/02/2026». */
const fechaCorta = (valor) => {
    if (!valor) return '-';
    const iso = String(valor).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (iso) return `${iso[3]}/${iso[2]}/${iso[1]}`;
    const dmy = String(valor).match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
    return dmy ? `${dmy[1].padStart(2, '0')}/${dmy[2].padStart(2, '0')}/${dmy[3]}` : valor;
};
const fechaLaPaz = (iso) => (iso ? new Intl.DateTimeFormat('en-CA', { timeZone: 'America/La_Paz', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(iso)) : null);
/* Importe exacto con al menos dos decimales: «1.15» → «Bs 1.15», «43.806» → «Bs 43.806». */
const bs = (valor) => {
    if (valor === null || valor === undefined || valor === '') return '-';
    const [entero, fraccion = ''] = String(valor).split('.');
    const decimales = fraccion.replace(/0+$/, '').padEnd(2, '0');
    return `Bs ${entero}.${decimales}`;
};
const sucursalCorta = (nombre) => (String(nombre ?? '').startsWith('Sucursal ') ? nombre : `Sucursal ${String(nombre ?? '').replace(/^Farmacia Rebeca\s+/i, '')}`);

function Paginacion({ paginador, etiqueta }) {
    const anterior = paginador.links[0];
    const siguiente = paginador.links[paginador.links.length - 1];
    const boton = (link, texto, clave) => link.url
        ? <Link key={clave} href={link.url} preserveScroll preserveState aria-current={link.active ? 'page' : undefined}>{texto}</Link>
        : <span key={clave} aria-disabled="true" aria-current={link.active ? 'page' : undefined}>{texto}</span>;

    return <div className="approved-pagination">
        <p>Mostrando {paginador.from ?? 0}-{paginador.to ?? 0} de {paginador.total} {etiqueta}</p>
        <nav aria-label={`Paginación de ${etiqueta}`}>{boton(anterior, 'Anterior', 'anterior')}{paginador.links.slice(1, -1).map((link) => boton(link, link.label, link.label))}{boton(siguiente, 'Siguiente', 'siguiente')}</nav>
    </div>;
}

function Vacio({ columnas: total, titulo, texto }) {
    return <tr><td colSpan={total} className="approved-empty-cell"><div className="approved-empty"><ArrowRightLeft size={46} aria-hidden="true" /><h3>{titulo}</h3><p>{texto}</p></div></td></tr>;
}

function Tabla({ encabezados, children }) {
    return <div className="approved-table-scroll"><table><thead><tr>{encabezados.map((encabezado) => <th key={encabezado} scope="col">{encabezado}</th>)}</tr></thead><tbody>{children}</tbody></table></div>;
}

/* Una transferencia en el formato de la tabla antigua: las migradas con sus valores originales; las nuevas con lo que guardó el envío. */
function filaTransferencia(t) {
    if (t.original) {
        return { codigo: t.codigo_producto, lotes: [{ lote: t.original.lote, vencimiento: t.original.vencimiento, costo: t.original.costo }], cantidad: t.original.cantidad, sucursal: sucursalCorta(t.original.sucursal), destino: null, estado: <span className="approved-badge">{t.original.estado ?? 'Transferido'}</span>, usuario: t.original.usuario };
    }
    const info = estados[t.estado] ?? { label: t.estado, clase: 'approved-badge' };
    return {
        codigo: t.codigo_producto,
        lotes: t.items.map((item) => ({ lote: item.lote, vencimiento: item.vencimiento, costo: item.precio_compra })),
        cantidad: t.cantidad_recibida !== null && t.cantidad_recibida !== t.cantidad_enviada ? `${t.cantidad_enviada} (recibidas ${t.cantidad_recibida})` : t.cantidad_enviada,
        sucursal: sucursalCorta(t.sucursal_origen),
        destino: sucursalCorta(t.sucursal_destino),
        estado: <span className={info.clase}>{info.label}</span>,
        usuario: t.enviado_por,
    };
}

export default function Transferencias({ por_enviar, en_transito, historial, sucursal_actual, sucursales, filters, puede }) {
    const { auth } = usePage().props;
    const [accion, setAccion] = useState(null);
    const [fechas, setFechas] = useState({ desde: filters.desde, hasta: filters.hasta });
    const form = useForm({});
    const porRecibir = en_transito.filter((t) => t.sucursal_destino_id === sucursal_actual?.id);
    const enviadas = en_transito.filter((t) => t.sucursal_origen_id === sucursal_actual?.id);
    const fechasInvalidas = fechas.desde && fechas.hasta && fechas.desde > fechas.hasta;

    const abrir = (tipo, registro) => {
        form.clearErrors();
        if (tipo === 'enviar') form.setData({ solicitud_id: registro.id, observacion: '' });
        if (tipo === 'recibir') form.setData({ cantidades: Object.fromEntries(registro.items.map((item) => [item.id, item.cantidad_enviada])), observacion: '' });
        if (tipo === 'cancelar') form.setData({ motivo: '' });
        setAccion({ tipo, registro });
    };
    const cerrar = () => setAccion(null);
    const confirmar = (event) => {
        event.preventDefault();
        const opciones = { preserveScroll: true, onSuccess: cerrar };
        if (accion.tipo === 'enviar') form.post(route('operaciones.transferencias.store'), opciones);
        if (accion.tipo === 'recibir') form.post(route('operaciones.transferencias.recibir', accion.registro.id), opciones);
        if (accion.tipo === 'cancelar') form.post(route('operaciones.transferencias.cancelar', accion.registro.id), opciones);
    };
    const filtrar = (event) => {
        event.preventDefault();
        if (!fechasInvalidas) router.get(route('operaciones.transferencias'), { desde: fechas.desde || undefined, hasta: fechas.hasta || undefined, sucursal_id: filters.sucursal_id }, { preserveScroll: true, preserveState: true });
    };
    const faltantes = accion?.tipo === 'recibir'
        ? accion.registro.items.reduce((suma, item) => suma + item.cantidad_enviada - Number(form.data.cantidades?.[item.id] ?? 0), 0)
        : 0;
    const usuario = <span className="approved-user">{auth?.user?.nombre}</span>;
    const botonTransferir = (s) => {
        const motivo = s.es_historica ? historicoNoOperativo : !puede.enviar ? 'No tienes permiso para ejecutar transferencias.' : null;
        return <span title={motivo ?? 'Transferir'} className="approved-transfer-wrap">
            <button type="button" className="approved-transfer-button" disabled={Boolean(motivo)} onClick={() => abrir('enviar', s)} aria-label={motivo ? `${s.producto}: ${motivo}` : `Transferir ${s.producto}`}><ArrowRightLeft size={14} aria-hidden="true" /></button>
        </span>;
    };

    return (
        <AuthenticatedLayout contentClassName="p-0">
            <Head title="Solicitudes Aprobadas" />
            <div className="approved-page">
                <div className="approved-breadcrumb-row">
                    <nav aria-label="Ruta de navegación" className="approved-breadcrumb"><Link href={route('dashboard')}>Inicio</Link><span aria-hidden="true">/</span><span>{sucursal_actual?.nombre ?? 'Sin sucursal'}</span></nav>
                    {sucursales.length > 0 && <SelectorSucursal sucursales={sucursales} valor={filters.sucursal_id} ruta="operaciones.transferencias" />}
                </div>

                <section className="approved-panel" aria-labelledby="approved-title">
                    <header className="approved-header"><h1 id="approved-title">Solicitudes Aprobadas</h1>{usuario}</header>
                    <Tabla encabezados={[...columnas, 'Fecha', 'Usuario', 'Acción']}>
                        {por_enviar.data.map((s) => <tr key={s.id}>
                            <td>{s.codigo_producto || '-'}</td><td>{s.producto}</td><td>{s.lote || '-'}</td><td>{fechaCorta(s.vencimiento)}</td>
                            <td className="approved-number">{bs(s.costo)}</td><td className="approved-number">{s.cantidad}</td>
                            <td>{sucursalCorta(s.sucursal)}{!s.es_historica && <span className="approved-note">Para: {sucursalCorta(s.sucursal_destino)}</span>}</td>
                            <td><span className="approved-badge">Aprobado</span></td><td>{fechaCorta(s.fecha)}</td><td>{s.usuario || '-'}</td>
                            <td>{botonTransferir(s)}</td>
                        </tr>)}
                        {!por_enviar.data.length && <Vacio columnas={11} titulo="No hay solicitudes aprobadas" texto="No se encontraron solicitudes aprobadas." />}
                    </Tabla>
                    <Paginacion paginador={por_enviar} etiqueta="solicitudes" />
                </section>

                <section className="approved-panel" aria-labelledby="transfers-title">
                    <header className="approved-header"><h2 id="transfers-title">Transferencias</h2>
                        <form onSubmit={filtrar} className="approved-filters"><input aria-label="Desde" type="date" value={fechas.desde ?? ''} max={fechas.hasta || undefined} onChange={(event) => setFechas((actual) => ({ ...actual, desde: event.target.value }))} /><span aria-hidden="true">-</span><input aria-label="Hasta" type="date" value={fechas.hasta ?? ''} min={fechas.desde || undefined} aria-invalid={Boolean(fechasInvalidas)} onChange={(event) => setFechas((actual) => ({ ...actual, hasta: event.target.value }))} /><button type="submit"><Filter size={14} fill="currentColor" aria-hidden="true" />Filtrar</button></form>
                    </header>
                    {fechasInvalidas && <p role="alert" className="approved-error">La fecha Desde debe ser anterior o igual a Hasta.</p>}
                    <Tabla encabezados={[...columnas, 'Fecha', 'Usuario']}>
                        {historial.data.map((t) => {
                            const fila = filaTransferencia(t);
                            return <tr key={t.id}>
                                <td>{fila.codigo || '-'}</td><td>{t.producto}</td>
                                <td>{fila.lotes.map((l, i) => <div key={i}>{l.lote || '-'}</div>)}</td>
                                <td>{fila.lotes.map((l, i) => <div key={i}>{fechaCorta(l.vencimiento)}</div>)}</td>
                                <td className="approved-number">{fila.lotes.map((l, i) => <div key={i}>{bs(l.costo)}</div>)}</td>
                                <td className="approved-number">{fila.cantidad}</td>
                                <td>{fila.sucursal}{fila.destino && <span className="approved-note">Para: {fila.destino}</span>}</td>
                                <td>{fila.estado}</td><td>{fechaCorta(fechaLaPaz(t.enviada_at))}</td><td>{fila.usuario || '-'}</td>
                            </tr>;
                        })}
                        {!historial.data.length && <Vacio columnas={10} titulo="No hay transferencias" texto={filters.desde || filters.hasta ? 'No se encontraron transferencias en el rango de fechas.' : 'No se encontraron transferencias registradas.'} />}
                    </Tabla>
                    <Paginacion paginador={historial} etiqueta="transferencias" />
                </section>

                <section className="approved-panel approved-panel-secondary" aria-labelledby="receive-title">
                    <header className="approved-header"><h2 id="receive-title">Por recibir en {sucursal_actual?.nombre}</h2></header>
                    <p className="approved-help">El stock solo entra a esta sucursal cuando alguien de aquí confirma lo que llegó físicamente. Quien envió no puede confirmar.</p>
                    <Tabla encabezados={['Código', 'Producto', 'Desde', 'Lotes', 'Cantidad', 'Envió', 'Fecha envío', 'Acción']}>
                        {porRecibir.map((t) => <tr key={t.id}>
                            <td>{t.codigo_producto || '-'}</td><td>{t.producto}{t.observacion_envio && <span className="approved-note">{t.observacion_envio}</span>}</td><td>{sucursalCorta(t.sucursal_origen)}</td>
                            <td>{t.items.map((item) => <div key={item.id}>{item.lote} · {item.cantidad_enviada} u.</div>)}</td>
                            <td className="approved-number">{t.cantidad_enviada}</td><td>{t.enviado_por}</td><td>{fechaCorta(fechaLaPaz(t.enviada_at))}</td>
                            <td>{puede.recibir && t.user_envia_id !== auth.user.id
                                ? <button type="button" onClick={() => abrir('recibir', t)} className="approved-action approved-action-ok"><PackageCheck size={14} aria-hidden="true" />Confirmar llegada</button>
                                : <span className="text-gray-400">{t.user_envia_id === auth.user.id ? 'Tú la enviaste' : 'Sin permiso'}</span>}</td>
                        </tr>)}
                        {!porRecibir.length && <Vacio columnas={8} titulo="Nada en camino" texto="No hay transferencias pendientes de llegar a esta sucursal." />}
                    </Tabla>
                </section>

                <section className="approved-panel approved-panel-secondary" aria-labelledby="transit-title">
                    <header className="approved-header"><h2 id="transit-title">Enviadas, esperando confirmación del destino</h2></header>
                    <Tabla encabezados={['Código', 'Producto', 'Para', 'Cantidad', 'Envió', 'Fecha envío', 'Acción']}>
                        {enviadas.map((t) => <tr key={t.id}>
                            <td>{t.codigo_producto || '-'}</td><td>{t.producto}</td><td>{sucursalCorta(t.sucursal_destino)}</td><td className="approved-number">{t.cantidad_enviada}</td><td>{t.enviado_por}</td><td>{fechaCorta(fechaLaPaz(t.enviada_at))}</td>
                            <td>{puede.enviar && <button type="button" onClick={() => abrir('cancelar', t)} className="approved-action approved-action-danger"><Ban size={13} aria-hidden="true" />Cancelar envío</button>}</td>
                        </tr>)}
                        {!enviadas.length && <Vacio columnas={7} titulo="Sin envíos en tránsito" texto="Todo lo enviado ya fue confirmado por el destino." />}
                    </Tabla>
                </section>
                <footer className="approved-footer">Copyright © 2026 MMG DIGITAL SYSTEM</footer>
            </div>

            <Modal show={Boolean(accion)} onClose={cerrar} maxWidth="lg">
                {accion && <form onSubmit={confirmar} className="space-y-4 p-6">
                    <DialogTitle className="text-lg font-semibold text-gray-800">{{ enviar: `Transferir ${accion.registro.producto}`, recibir: `Confirmar llegada de ${accion.registro.producto}`, cancelar: `Cancelar envío de ${accion.registro.producto}` }[accion.tipo]}</DialogTitle>

                    {accion.tipo === 'enviar' && <>
                        <p className="text-sm text-gray-600">Se enviarán <strong>{accion.registro.cantidad} u. de {accion.registro.producto}</strong> a {accion.registro.sucursal_destino} (disponible aquí: {accion.registro.stock_disponible}). El stock sale de esta sucursal ahora (primero los lotes que vencen antes) y queda en tránsito hasta que el destino confirme.</p>
                        <label className="block text-sm">Observación del envío<input value={form.data.observacion ?? ''} onChange={(event) => form.setData('observacion', event.target.value)} className={inputClass} placeholder="Ej: Enviado con el mensajero Juan" /></label>
                    </>}

                    {accion.tipo === 'recibir' && <>
                        <p className="text-sm text-gray-600">Cuenta lo que llegó físicamente de <strong>{accion.registro.producto}</strong> desde {accion.registro.sucursal_origen} y anota las unidades recibidas por lote.</p>
                        <table className="w-full text-sm"><thead><tr className="text-left text-xs text-gray-500"><th className="py-1">Lote</th><th>Vence</th><th>Enviadas</th><th>Recibidas</th></tr></thead><tbody>
                            {accion.registro.items.map((item) => <tr key={item.id} className="border-t border-gray-100">
                                <td className="py-2">{item.lote}</td><td>{fechaCorta(item.vencimiento)}</td><td>{item.cantidad_enviada}</td>
                                <td><input type="number" required min="0" max={item.cantidad_enviada} aria-label={`Recibidas del lote ${item.lote}`} value={form.data.cantidades?.[item.id] ?? ''} onChange={(event) => form.setData('cantidades', { ...form.data.cantidades, [item.id]: event.target.value })} className="w-24 rounded-md border-gray-300 py-1 text-sm" />
                                    {form.errors[`cantidades.${item.id}`] && <div className="text-xs text-red-600">{form.errors[`cantidades.${item.id}`]}</div>}</td>
                            </tr>)}
                        </tbody></table>
                        {faltantes > 0 && <p className="rounded-md bg-red-50 p-3 text-sm text-red-700">Faltan {faltantes} unidades. Quedará registrada como «recibida con diferencias»; explica lo ocurrido.</p>}
                        <label className="block text-sm">Observación {faltantes > 0 && '*'}<textarea rows={2} required={faltantes > 0} value={form.data.observacion ?? ''} onChange={(event) => form.setData('observacion', event.target.value)} className={inputClass} placeholder="Ej: Llegó una caja abierta" /></label>
                    </>}

                    {accion.tipo === 'cancelar' && <>
                        <p className="text-sm text-gray-600">Las {accion.registro.cantidad_enviada} u. volverán al stock de esta sucursal. Hazlo solo si el producto no salió o regresó.</p>
                        <label className="block text-sm">Motivo *<textarea required minLength={5} rows={2} value={form.data.motivo ?? ''} onChange={(event) => form.setData('motivo', event.target.value)} className={inputClass} /></label>
                    </>}

                    {Object.entries(form.errors).filter(([key]) => !key.startsWith('cantidades.')).map(([key, mensaje]) => <p key={key} className="text-sm text-red-600">{mensaje}</p>)}
                    <div className="flex justify-end gap-3">
                        <button type="button" onClick={cerrar} className="rounded-md border border-gray-200 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">Volver</button>
                        <button type="submit" disabled={form.processing} className={`rounded-md px-4 py-2 text-sm font-semibold text-white disabled:opacity-60 ${accion.tipo === 'cancelar' ? 'bg-red-600 hover:bg-red-700' : 'bg-cyan-600 hover:bg-cyan-700'}`}>{{ enviar: 'Transferir', recibir: 'Confirmar recepción', cancelar: 'Cancelar envío' }[accion.tipo]}</button>
                    </div>
                </form>}
            </Modal>
        </AuthenticatedLayout>
    );
}
