import { useEffect, useRef, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import { Search, ClipboardList, SquarePen, Check, Trash2, Plus } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import SelectorSucursal from '@/Components/SelectorSucursal';
import './Solicitudes.css';

const columnas = ['Código', 'Producto', 'Lote', 'Venc.', 'Costo', 'Cantidad', 'Sucursal', 'Estado', 'Fecha', 'Usuario', 'Acciones'];
const estados = {
    pendiente: { label: 'Pendiente', clase: 'requests-status' },
    aprobada: { label: 'Aprobado', clase: 'requests-status requests-status-approved' },
    atendida: { label: 'Enviado', clase: 'requests-status requests-status-approved' },
    rechazada: { label: 'Rechazado', clase: 'requests-status requests-status-rejected' },
    cancelada: { label: 'Cancelado', clase: 'requests-status requests-status-rejected' },
};
const inputClass = 'mt-1 block w-full rounded-md border-gray-300 text-sm focus:border-teal-500 focus:ring-teal-500';

/* «2026-08-07» o «7/8/2026» → «07/08/2026». */
const fechaCorta = (valor) => {
    if (!valor) return '-';
    const iso = String(valor).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (iso) return `${iso[3]}/${iso[2]}/${iso[1]}`;
    const dmy = String(valor).match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
    return dmy ? `${dmy[1].padStart(2, '0')}/${dmy[2].padStart(2, '0')}/${dmy[3]}` : valor;
};
/* Importe exacto con al menos dos decimales: «2.25» → «Bs 2.25», «4.095» → «Bs 4.095». */
const bs = (valor) => {
    if (valor === null || valor === undefined || valor === '') return '-';
    const [entero, fraccion = ''] = String(valor).split('.');
    return `Bs ${entero}.${fraccion.padEnd(2, '0')}`;
};
const sucursalCorta = (nombre) => `Sucursal ${String(nombre ?? '').replace(/^Farmacia Rebeca\s+/i, '')}`;

function Paginacion({ paginador }) {
    const paginas = paginador.links.slice(1, -1);
    const anterior = paginador.links[0];
    const siguiente = paginador.links[paginador.links.length - 1];
    const boton = (link, texto, clave) => link.url
        ? <Link key={clave} href={link.url} preserveScroll preserveState aria-current={link.active ? 'page' : undefined}>{texto}</Link>
        : <span key={clave} aria-disabled="true" aria-current={link.active ? 'page' : undefined}>{texto}</span>;

    return <div className="requests-pagination">
        <p>Mostrando {paginador.from ?? 0}-{paginador.to ?? 0} de {paginador.total} solicitudes</p>
        <nav aria-label="Paginación de solicitudes">{boton(anterior, 'Anterior', 'anterior')}{paginas.map((link) => boton(link, link.label, link.label))}{boton(siguiente, 'Siguiente', 'siguiente')}</nav>
    </div>;
}

function Buscador({ id, valor, onChange, etiqueta, children }) {
    return <div className="requests-search-row">
        <div className="requests-search"><label htmlFor={id} className="sr-only">{etiqueta}</label><input id={id} type="search" value={valor} onChange={(event) => onChange(event.target.value)} placeholder="Buscar por nombre, código, laboratorio..." /><Search size={20} aria-hidden="true" /></div>
        {children}
    </div>;
}

function Tabla({ filas, vacio, sucursal, renderAcciones }) {
    return <div className={`requests-table-scroll${sucursal ? ' requests-branch-table' : ''}`}><table>
        <thead><tr>{columnas.map((columna) => <th key={columna} scope="col">{columna}</th>)}</tr></thead>
        <tbody>
            {filas.map((solicitud) => <tr key={solicitud.id}>
                <td>{solicitud.codigo_producto || '-'}</td>
                <td>{solicitud.producto}{solicitud.observacion && <span className="requests-note">{solicitud.observacion}</span>}</td>
                <td>{solicitud.lote || '-'}</td>
                <td>{fechaCorta(solicitud.vencimiento)}</td>
                <td>{bs(solicitud.costo)}</td>
                <td>{solicitud.cantidad_solicitada}{solicitud.cantidad_aprobada !== null && solicitud.cantidad_aprobada !== solicitud.cantidad_solicitada && <span className="requests-note">Aprobado: {solicitud.cantidad_aprobada}</span>}</td>
                <td>{sucursalCorta(solicitud.sucursal)}</td>
                <td><span className={(estados[solicitud.estado] ?? estados.pendiente).clase}>{estados[solicitud.estado]?.label ?? solicitud.estado}</span></td>
                <td>{fechaCorta(solicitud.fecha)}</td>
                <td>{solicitud.usuario || '-'}</td>
                <td>{renderAcciones(solicitud) ?? '-'}</td>
            </tr>)}
            {!filas.length && (sucursal
                ? <tr><td colSpan={columnas.length} className="requests-branch-empty">{vacio}</td></tr>
                : <tr><td colSpan={columnas.length}><div className="requests-empty"><ClipboardList size={48} aria-hidden="true" /><h2>No hay solicitudes pendientes propias</h2><p>{vacio}</p></div></td></tr>)}
        </tbody>
    </table></div>;
}

export default function Solicitudes({ propias, recibidas, filters, productos, sucursales, sucursal_actual, es_superadmin, puede }) {
    const { auth } = usePage().props;
    const [buscarPropias, setBuscarPropias] = useState(filters.buscar_propias ?? '');
    const [buscarSucursal, setBuscarSucursal] = useState(filters.buscar_sucursal ?? '');
    const [accion, setAccion] = useState(null);
    const primeraCarga = useRef(true);
    const nueva = useForm({ producto_id: '', sucursal_proveedora_id: '', cantidad_solicitada: '', observacion: '', sucursal_solicitante_id: sucursal_actual?.id ?? '' });
    const respuesta = useForm({});
    const proveedoras = sucursales.filter((sucursal) => sucursal.id !== sucursal_actual?.id);

    useEffect(() => {
        if (primeraCarga.current) { primeraCarga.current = false; return; }
        const temporizador = setTimeout(() => router.get(route('operaciones.solicitudes'), { sucursal_id: filters.sucursal_id, buscar_propias: buscarPropias || undefined, buscar_sucursal: buscarSucursal || undefined }, { preserveState: true, preserveScroll: true, replace: true }), 350);
        return () => clearTimeout(temporizador);
    }, [buscarPropias, buscarSucursal]);

    const abrir = (tipo, solicitud = null) => {
        respuesta.clearErrors();
        nueva.clearErrors();
        if (tipo === 'aprobar') respuesta.setData({ cantidad_aprobada: Math.min(solicitud.cantidad_solicitada, solicitud.stock_disponible) || '' });
        if (tipo === 'rechazar') respuesta.setData({ motivo: '' });
        if (tipo === 'editar') respuesta.setData({ cantidad_solicitada: solicitud.cantidad_solicitada, observacion: solicitud.observacion ?? '' });
        if (tipo === 'cancelar') respuesta.setData({});
        setAccion({ tipo, solicitud });
    };
    const cerrar = () => setAccion(null);
    const confirmar = (event) => {
        event.preventDefault();
        if (accion.tipo === 'nueva') {
            nueva.post(route('operaciones.solicitudes.store'), { preserveScroll: true, onSuccess: () => { nueva.reset('producto_id', 'cantidad_solicitada', 'observacion'); cerrar(); } });
            return;
        }
        if (accion.tipo === 'editar') {
            respuesta.put(route('operaciones.solicitudes.update', accion.solicitud.id), { preserveScroll: true, onSuccess: cerrar });
            return;
        }
        const rutas = { aprobar: 'operaciones.solicitudes.aprobar', rechazar: 'operaciones.solicitudes.rechazar', cancelar: 'operaciones.solicitudes.cancelar' };
        respuesta.post(route(rutas[accion.tipo], accion.solicitud.id), { preserveScroll: true, onSuccess: cerrar });
    };

    /* Los registros históricos no admiten acciones; los demás, solo las que su estado y los permisos permiten. */
    const accionesPropias = (solicitud) => {
        if (solicitud.es_historica || !puede.crear) return null;
        const editar = solicitud.estado === 'pendiente';
        const eliminar = ['pendiente', 'aprobada'].includes(solicitud.estado);
        if (!editar && !eliminar) return null;
        return <div className="requests-actions">
            {editar && <button type="button" title="Editar" aria-label={`Editar solicitud de ${solicitud.producto}`} onClick={() => abrir('editar', solicitud)} className="requests-edit"><SquarePen size={16} aria-hidden="true" /></button>}
            {eliminar && <button type="button" title="Eliminar (cancelar solicitud)" aria-label={`Cancelar solicitud de ${solicitud.producto}`} onClick={() => abrir('cancelar', solicitud)} className="requests-delete"><Trash2 size={16} aria-hidden="true" /></button>}
        </div>;
    };
    const accionesSucursal = (solicitud) => {
        if (solicitud.es_historica || (!puede.aprobar && !puede.rechazar)) return null;
        return <div className="requests-actions">
            {puede.aprobar && <button type="button" title="Aprobar" aria-label={`Aprobar solicitud de ${solicitud.producto}`} onClick={() => abrir('aprobar', solicitud)} className="requests-approve"><Check size={18} aria-hidden="true" /></button>}
            {puede.rechazar && <button type="button" title="Eliminar (rechazar solicitud)" aria-label={`Rechazar solicitud de ${solicitud.producto}`} onClick={() => abrir('rechazar', solicitud)} className="requests-delete"><Trash2 size={16} aria-hidden="true" /></button>}
        </div>;
    };
    const usuario = <span>{auth?.user?.nombre}</span>;
    const titulos = { nueva: 'Solicitar producto', editar: 'Editar solicitud', aprobar: 'Aprobar solicitud', rechazar: 'Rechazar solicitud', cancelar: 'Cancelar solicitud' };
    const botones = { nueva: 'Solicitar', editar: 'Actualizar', aprobar: 'Aprobar', rechazar: 'Rechazar', cancelar: 'Cancelar solicitud' };
    const formulario = accion?.tipo === 'nueva' ? nueva : respuesta;

    return (
        <AuthenticatedLayout contentClassName="p-0">
            <Head title="Solicitudes Pendientes Propias" />
            <div className="requests-page">
                <div className="requests-breadcrumb-row">
                    <nav aria-label="Ruta de navegación" className="requests-breadcrumb"><Link href={route('dashboard')}>Inicio</Link><span aria-hidden="true">/</span><span>{sucursal_actual?.nombre ?? 'Sin sucursal'}</span></nav>
                    {es_superadmin && <SelectorSucursal sucursales={sucursales} valor={sucursal_actual?.id} ruta="operaciones.solicitudes" />}
                </div>

                <section className="requests-panel" aria-labelledby="own-requests-title">
                    <header className="requests-header"><h1 id="own-requests-title">Solicitudes Pendientes Propias</h1>{usuario}</header>
                    <Buscador id="buscar-propias" valor={buscarPropias} onChange={setBuscarPropias} etiqueta="Buscar solicitudes propias por nombre, código o laboratorio">
                        {puede.crear && <button type="button" className="requests-new" onClick={() => abrir('nueva')}><Plus size={16} aria-hidden="true" />Solicitar producto</button>}
                    </Buscador>
                    <Tabla filas={propias.data} vacio={filters.buscar_propias ? 'No se encontraron solicitudes que coincidan con la búsqueda.' : 'No se encontraron solicitudes pendientes propias.'} renderAcciones={accionesPropias} />
                    <Paginacion paginador={propias} />
                </section>

                <section className="requests-panel" aria-labelledby="branch-requests-title">
                    <header className="requests-header"><h2 id="branch-requests-title">Solicitudes Pendientes Sucursal</h2>{usuario}</header>
                    <Buscador id="buscar-sucursal" valor={buscarSucursal} onChange={setBuscarSucursal} etiqueta="Buscar solicitudes de otras sucursales por nombre, código o laboratorio" />
                    <Tabla sucursal filas={recibidas.data} vacio={filters.buscar_sucursal ? 'No se encontraron solicitudes que coincidan con la búsqueda.' : 'No hay solicitudes pendientes de sucursal.'} renderAcciones={accionesSucursal} />
                    <Paginacion paginador={recibidas} />
                </section>
                <footer className="requests-footer">Copyright © 2026 MMG DIGITAL SYSTEM</footer>
            </div>

            <Modal show={Boolean(accion)} onClose={cerrar} maxWidth="md">
                {accion && <form onSubmit={confirmar} className="space-y-4 p-6">
                    <DialogTitle className="text-lg font-semibold text-gray-800">{titulos[accion.tipo]}</DialogTitle>
                    {accion.solicitud && <p className="text-sm text-gray-600">{accion.solicitud.cantidad_solicitada} u. de <strong>{accion.solicitud.producto}</strong> · {sucursalCorta(accion.solicitud.sucursal)}</p>}
                    {accion.tipo === 'nueva' && <div className="space-y-3">
                        <label className="block text-sm">Producto *
                            <select required autoFocus value={nueva.data.producto_id} onChange={(event) => nueva.setData('producto_id', event.target.value)} className={inputClass}><option value="">Selecciona…</option>{productos.map((producto) => <option key={producto.id} value={producto.id}>{producto.nombre}{producto.codigo_barras ? ` · ${producto.codigo_barras}` : ''}</option>)}</select>
                            {nueva.errors.producto_id && <span className="text-xs text-red-600">{nueva.errors.producto_id}</span>}
                        </label>
                        <label className="block text-sm">Pedir a *
                            <select required value={nueva.data.sucursal_proveedora_id} onChange={(event) => nueva.setData('sucursal_proveedora_id', event.target.value)} className={inputClass}><option value="">Sucursal…</option>{proveedoras.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}</select>
                            {nueva.errors.sucursal_proveedora_id && <span className="text-xs text-red-600">{nueva.errors.sucursal_proveedora_id}</span>}
                        </label>
                        <label className="block text-sm">Cantidad *
                            <input required type="number" min="1" step="1" value={nueva.data.cantidad_solicitada} onChange={(event) => nueva.setData('cantidad_solicitada', event.target.value)} className={inputClass} />
                            {nueva.errors.cantidad_solicitada && <span className="text-xs text-red-600">{nueva.errors.cantidad_solicitada}</span>}
                        </label>
                        <label className="block text-sm">Observación
                            <input value={nueva.data.observacion} onChange={(event) => nueva.setData('observacion', event.target.value)} className={inputClass} placeholder="Opcional" />
                        </label>
                    </div>}
                    {accion.tipo === 'editar' && <div className="space-y-3">
                        <label className="block text-sm">Cantidad *
                            <input required autoFocus type="number" min="1" step="1" value={respuesta.data.cantidad_solicitada ?? ''} onChange={(event) => respuesta.setData('cantidad_solicitada', event.target.value)} className={inputClass} />
                            {respuesta.errors.cantidad_solicitada && <span className="text-xs text-red-600">{respuesta.errors.cantidad_solicitada}</span>}
                        </label>
                        <label className="block text-sm">Observación
                            <input value={respuesta.data.observacion ?? ''} onChange={(event) => respuesta.setData('observacion', event.target.value)} className={inputClass} placeholder="Opcional" />
                        </label>
                    </div>}
                    {accion.tipo === 'aprobar' && <label className="block text-sm">Cantidad a enviar * <span className="text-gray-400">(disponible: {accion.solicitud.stock_disponible})</span>
                        <input required autoFocus type="number" min="1" max={accion.solicitud.cantidad_solicitada} value={respuesta.data.cantidad_aprobada ?? ''} onChange={(event) => respuesta.setData('cantidad_aprobada', event.target.value)} className={inputClass} />
                        {respuesta.errors.cantidad_aprobada && <span className="text-xs text-red-600">{respuesta.errors.cantidad_aprobada}</span>}
                    </label>}
                    {accion.tipo === 'rechazar' && <label className="block text-sm">Motivo *
                        <textarea required autoFocus minLength={5} rows={3} value={respuesta.data.motivo ?? ''} onChange={(event) => respuesta.setData('motivo', event.target.value)} className={inputClass} />
                        {respuesta.errors.motivo && <span className="text-xs text-red-600">{respuesta.errors.motivo}</span>}
                    </label>}
                    {accion.tipo === 'cancelar' && <p className="text-sm text-gray-500">La solicitud dejará de estar disponible para la otra sucursal.</p>}
                    {formulario.errors.estado && <p className="text-sm text-red-600">{formulario.errors.estado}</p>}
                    <div className="flex justify-end gap-3">
                        <button type="button" onClick={cerrar} className="rounded-md border border-gray-200 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">Volver</button>
                        <button type="submit" disabled={formulario.processing} className={`rounded-md px-4 py-2 text-sm font-semibold disabled:opacity-60 ${{ rechazar: 'bg-red-600 text-white hover:bg-red-700', cancelar: 'bg-red-600 text-white hover:bg-red-700', editar: 'bg-amber-400 text-black hover:bg-amber-500' }[accion.tipo] ?? 'bg-emerald-600 text-white hover:bg-emerald-700'}`}>{botones[accion.tipo]}</button>
                    </div>
                </form>}
            </Modal>
        </AuthenticatedLayout>
    );
}
