import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import { Search, Banknote, Barcode, Gift, UserRound, CalendarDays, Eye, EyeOff, SquarePen, Trash2 } from 'lucide-react';
import ProductoImagen from '@/Components/ProductoImagen';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import Paginacion from '@/Components/Paginacion';
import SelectorSucursal from '@/Components/SelectorSucursal';
import './Inventario.css';

const bs = (valor) => {
    const texto = String(valor ?? '0');
    const [entero, fraccion = ''] = texto.split('.');
    const decimales = fraccion.padEnd(2, '0').replace(/(?<=\d{2})0+$/, '');
    return `Bs ${entero}.${decimales}`;
};
const decimalNormalizado = (valor) => {
    const texto = String(valor ?? '');
    if (!/^\d+(\.\d+)?$/.test(texto)) return null;
    const [entero, fraccion = ''] = texto.split('.');
    return `${entero.replace(/^0+(?=\d)/, '')}.${fraccion.replace(/0+$/, '')}`;
};
const costoLote = (lote) => {
    const original = lote.original?.Costo;
    const coincide = original !== undefined && decimalNormalizado(original) !== null && decimalNormalizado(original) === decimalNormalizado(lote.precio_compra);
    return coincide ? `Bs ${original}` : bs(lote.precio_compra);
};
const fecha = (iso) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('es-BO') : '—');
const fechaHora = (iso) => (iso ? new Date(iso).toLocaleString('es-BO', { timeZone: 'America/La_Paz', hour12: false }) : '—');
function BoxPlaceholder() {
    return <svg className="inventory-box" viewBox="0 0 220 170" role="img" aria-label="Imagen genérica de producto"><ellipse cx="119" cy="150" rx="74" ry="8" fill="#d1d1d1" /><path d="M48 71h123v79H48z" fill="#ffcb77" stroke="#383838" strokeWidth="2" /><path d="m48 71-29-30 58-13 33 40zm123 0 31-30-55-13-37 40z" fill="#f3bb65" stroke="#383838" strokeWidth="2" /><path d="M77 28h70v40H77z" fill="#c5852f" stroke="#383838" strokeWidth="2" /><path d="M77 28h70l-7-14H83zM48 71h123l11 24H37z" fill="#ffd382" stroke="#383838" strokeWidth="2" /><path d="M58 126h31v15H58z" fill="#fff" stroke="#383838" strokeWidth="2" /><path d="M136 117h12v12h-12zm17 0h12v12h-12zm-17 17h12v12h-12zm17 0h12v12h-12z" fill="none" stroke="#67502e" /></svg>;
}
const inputClass = 'mt-1 block w-full rounded-md border-gray-300 text-sm focus:border-teal-500 focus:ring-teal-500';

function Campo({ label, error, children }) {
    return <label className="block text-sm font-medium text-gray-600">{label}{children}{error && <span className="mt-1 block text-xs font-normal text-red-600">{error}</span>}</label>;
}

export default function Index({ productos, sucursal_actual, sucursales, laboratorios, umbrales, filters, puede }) {
    const [search, setSearch] = useState(filters.search ?? '');
    const [expandidos, setExpandidos] = useState({});
    const [accion, setAccion] = useState(null);
    const vista = 'lote';
    const primeraCarga = useRef(true);
    const form = useForm({});
    const vistaPrevia = useMemo(() => (form.data.imagen ? URL.createObjectURL(form.data.imagen) : null), [form.data.imagen]);
    useEffect(() => () => vistaPrevia && URL.revokeObjectURL(vistaPrevia), [vistaPrevia]);

    useEffect(() => {
        if (primeraCarga.current) { primeraCarga.current = false; return; }
        const timer = setTimeout(() => router.get(route('inventario.index'), { search, sucursal_id: filters.sucursal_id, vista }, { preserveState: true, preserveScroll: true, replace: true }), 350);
        return () => clearTimeout(timer);
    }, [search]);

    const abrir = (tipo, producto, lote = null) => {
        form.clearErrors();
        form.transform((datos) => datos);
        if (tipo === 'producto') form.setData({ nombre: producto.nombre, codigo_barras: producto.codigo_barras ?? '', principio_activo: producto.principio_activo ?? '', forma_farmaceutica: producto.forma_farmaceutica ?? '', presentacion: producto.presentacion ?? '', laboratorio_id: producto.laboratorio_id ?? '', imagen: null, quitar_imagen: false });
        if (tipo === 'precio') form.setData({ sucursal_id: filters.sucursal_id, precio_venta: producto.precio_venta ?? '', stock_minimo: producto.stock_minimo ?? 0 });
        if (tipo === 'ajuste') form.setData({ lote: lote.lote, vencimiento: lote.vencimiento, precio_compra: lote.precio_compra, cantidad: lote.cantidad, descuento_porcentaje: lote.descuento_porcentaje, motivo: '' });
        if (tipo === 'baja') form.setData({ motivo: '' });
        setAccion({ tipo, producto, lote });
    };
    const cerrar = () => setAccion(null);
    const enviar = (event) => {
        event.preventDefault();
        const opciones = { preserveScroll: true, onSuccess: cerrar };
        if (accion.tipo === 'producto') {
            form.transform((datos) => ({ ...datos, laboratorio_id: datos.laboratorio_id || null, quitar_imagen: datos.quitar_imagen ? 1 : 0, _method: 'put' }));
            form.post(route('inventario.productos.update', accion.producto.id), { ...opciones, forceFormData: true });
        }
        if (accion.tipo === 'precio') form.put(route('inventario.precios.update', accion.producto.id), opciones);
        if (accion.tipo === 'ajuste') form.put(route('inventario.lotes.update', accion.lote.id), opciones);
        if (accion.tipo === 'baja') form.delete(route('inventario.lotes.destroy', accion.lote.id), opciones);
    };
    const campo = (name, props = {}) => <input name={name} value={form.data[name] ?? ''} onChange={(event) => form.setData(name, event.target.value)} className={inputClass} {...props} />;

    return (
        <AuthenticatedLayout contentClassName="p-0">
            <Head title="Inventario de Productos" />
            <div className="inventory-page">
                <nav aria-label="Ruta de navegación" className="inventory-breadcrumb"><Link href={route('dashboard')}>Inicio</Link><span aria-hidden="true">/</span><span>{sucursal_actual?.nombre ?? 'Sin sucursal'}</span></nav>
                <section aria-labelledby="inventory-title" className="inventory-panel">
                    <header className="inventory-header"><h1 id="inventory-title">Inventario de Productos</h1><SelectorSucursal sucursales={sucursales} valor={filters.sucursal_id} ruta="inventario.index" extra={{ search, vista }} /></header>
                    <div className="inventory-search"><label htmlFor="inventory-search" className="sr-only">Buscar por nombre, código o principio activo</label><input id="inventory-search" type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Buscar por nombre, código, principio activo..." /><Search size={23} aria-hidden="true" /></div>
                    <p role="status" className="sr-only">{productos.total} {vista === 'lote' ? 'lotes' : 'productos'} encontrados</p>
                    <div className="inventory-grid">
                        {productos.data.map((producto) => {
                            const minimo = producto.stock_minimo > 0 ? producto.stock_minimo : umbrales.critico;
                            const estado = producto.stock <= minimo ? 'critical' : producto.stock <= Math.max(umbrales.bajo, minimo) ? 'low' : 'normal';
                            const tarjeta = producto.tarjeta_id;
                            const expandido = Boolean(expandidos[tarjeta]);
                            const lote = producto.lotes[0] ?? null;
                            const usuarioModificacion = lote?.usuario_visual ?? producto.precio_actualizado_por ?? '—';
                            const fechaModificacion = lote?.fecha_visual ?? fechaHora(producto.precio_actualizado_at);
                            return <article key={tarjeta} className={`inventory-product inventory-${estado}${expandido ? ' inventory-expanded' : ''}`} data-vencido={lote?.vencido ? 'true' : undefined} aria-labelledby={`product-${tarjeta}`}>
                                <div className="inventory-actions" role="group" aria-label={`Acciones de ${producto.nombre}`}>
                                    <button type="button" className="inventory-action-view" title={expandido ? 'Ocultar detalles' : 'Ver detalles'} aria-label={`${expandido ? 'Ocultar' : 'Ver'} detalles de ${producto.nombre}`} aria-expanded={expandido} aria-controls={`product-details-${tarjeta}`} onClick={() => setExpandidos((actual) => ({ ...actual, [tarjeta]: !expandido }))}>{expandido ? <EyeOff size={17} aria-hidden="true" /> : <Eye size={17} aria-hidden="true" />}</button>
                                    {puede.editar && lote && <button type="button" className="inventory-action-edit" title="Editar / ajustar lote" aria-label={`Editar o ajustar el lote ${lote.lote} de ${producto.nombre}`} onClick={() => abrir('ajuste', producto, lote)}><SquarePen size={17} aria-hidden="true" /></button>}
                                    {puede.eliminar && lote && <button type="button" className="inventory-action-delete" title="Dar de baja el lote" aria-label={`Dar de baja el lote ${lote.lote} de ${producto.nombre}`} onClick={() => abrir('baja', producto, lote)}><Trash2 size={17} aria-hidden="true" /></button>}
                                </div>
                                <span className="inventory-badge">{{ critical: 'CRÍTICO', low: 'BAJO', normal: 'NORMAL' }[estado]}</span>
                                <div className="inventory-image">{producto.imagen_url ? <ProductoImagen src={producto.imagen_url} alt={producto.nombre} className="inventory-photo" /> : <BoxPlaceholder />}</div>
                                <h2 id={`product-${tarjeta}`}>{producto.nombre}</h2>
                                <p className="inventory-price"><Banknote size={20} aria-hidden="true" />{lote ? bs(lote.precio_compra) : '—'}</p>
                                <p className="inventory-code"><Barcode size={15} aria-hidden="true" />{producto.codigo_barras || 'Sin código'}</p>
                                <p className="inventory-stock"><Gift size={15} aria-hidden="true" />{producto.stock_total} unidades</p>
                                {expandido && lote && <dl id={`product-details-${tarjeta}`} className="inventory-details">
                                    {[
                                        ['ID Stock', lote.original?.idStock || lote.id],
                                        ['ID Producto', lote.original?.idProducto || producto.id],
                                        ['Lote', lote.lote], ['Vencimiento', fecha(lote.vencimiento)],
                                        ['Costo', costoLote(lote)], ['Descuento', `${lote.descuento_porcentaje}%`],
                                    ].map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}
                                </dl>}
                                <dl className="inventory-audit"><div><dt><UserRound size={14} aria-hidden="true" />Usuario:</dt><dd>{usuarioModificacion}</dd></div><div><dt><CalendarDays size={14} aria-hidden="true" />Modificado:</dt><dd>{fechaModificacion}</dd></div></dl>
                            </article>;
                        })}
                    </div>
                    {!productos.data.length && <p className="inventory-empty">{filters.search ? 'No se encontraron productos con esa búsqueda.' : 'Esta sucursal aún no tiene productos en inventario.'}</p>}
                    <div className="mt-8"><Paginacion paginador={productos} etiqueta={vista === 'lote' ? 'lotes' : 'productos'} /></div>
                </section>
                <footer className="inventory-footer">Copyright © 2026 MMG DIGITAL SYSTEM</footer>
            </div>

            <Modal show={Boolean(accion)} onClose={cerrar} maxWidth={accion?.tipo === 'ajuste' ? 'xl' : 'lg'}>
                {accion?.tipo === 'ajuste' && <form onSubmit={enviar} className="inventory-edit-modal">
                    <div className="inventory-edit-question" aria-hidden="true">?</div>
                    <DialogTitle className="inventory-edit-title">Editar Producto</DialogTitle>
                    <p className="inventory-edit-product"><strong>Producto:</strong> {accion.producto.nombre}</p>
                    <p className="inventory-edit-code"><strong>Código:</strong> {accion.lote.original?.idStock || accion.lote.id}</p>
                    <div className="inventory-edit-fields">
                        <label>Lote *{campo('lote', { className: 'inventory-edit-input',  required: true, autoFocus: true })}{form.errors.lote && <span className="inventory-edit-error">{form.errors.lote}</span>}</label>
                        <label>Costo (Bs) *{campo('precio_compra', { className: 'inventory-edit-input',  type: 'number', min: 0, step: '0.0001', required: true })}{form.errors.precio_compra && <span className="inventory-edit-error">{form.errors.precio_compra}</span>}</label>
                        <label>Cantidad *{campo('cantidad', { className: 'inventory-edit-input',  type: 'number', min: 0, step: 1, required: true })}{form.errors.cantidad && <span className="inventory-edit-error">{form.errors.cantidad}</span>}</label>
                        <label>Vencimiento *{campo('vencimiento', { className: 'inventory-edit-input',  type: 'date', required: true })}{form.errors.vencimiento && <span className="inventory-edit-error">{form.errors.vencimiento}</span>}</label>
                        <label>Descuento (%){campo('descuento_porcentaje', { className: 'inventory-edit-input',  type: 'number', min: 0, max: 100, step: '0.01', required: true })}{form.errors.descuento_porcentaje && <span className="inventory-edit-error">{form.errors.descuento_porcentaje}</span>}</label>
                        <label className="inventory-edit-wide">Motivo *<textarea required minLength={5} rows={2} value={form.data.motivo ?? ''} onChange={(event) => form.setData('motivo', event.target.value)} placeholder="Ej: Conteo físico del 30/10" />{form.errors.motivo && <span className="inventory-edit-error">{form.errors.motivo}</span>}</label>
                    </div>
                    <p className="inventory-edit-required">* Campos obligatorios</p>
                    <div className="inventory-edit-buttons">
                        <button type="submit" disabled={form.processing} className="inventory-edit-update">Actualizar</button>
                        <button type="button" onClick={cerrar} className="inventory-edit-cancel">Cancelar</button>
                    </div>
                </form>}
                {accion && accion.tipo !== 'ajuste' && <form onSubmit={enviar} className="space-y-4 p-6">
                    <DialogTitle className="text-lg font-semibold text-gray-800">
                        {{ producto: 'Editar producto', precio: 'Precio de venta', ajuste: `Ajustar lote ${accion.lote?.lote}`, baja: `Dar de baja el lote ${accion.lote?.lote}` }[accion.tipo]}
                    </DialogTitle>
                    <p className="text-sm text-gray-500">{accion.producto.nombre} · {sucursal_actual?.nombre}</p>
                    {accion.tipo === 'producto' && <div className="grid gap-4 sm:grid-cols-2">
                        <div className="flex items-center gap-4 sm:col-span-2">
                            <ProductoImagen src={vistaPrevia ?? (form.data.quitar_imagen ? null : accion.producto.imagen_url)} alt="Imagen del producto" className="h-24 w-24 shrink-0 border border-gray-200" />
                            <div className="min-w-0 flex-1 space-y-2 text-sm">
                                <label className="block font-medium text-gray-600">Imagen (JPG, PNG o WEBP, máx. 4 MB)<input type="file" accept="image/jpeg,image/png,image/webp" onChange={(event) => form.setData((datos) => ({ ...datos, imagen: event.target.files[0] ?? null, quitar_imagen: false }))} className="mt-1 block w-full text-xs file:mr-3 file:rounded file:border-0 file:bg-teal-50 file:px-3 file:py-2 file:text-teal-700" /></label>
                                {accion.producto.imagen_url && !form.data.imagen && <label className="flex items-center gap-2 text-xs text-gray-600"><input type="checkbox" checked={Boolean(form.data.quitar_imagen)} onChange={(event) => form.setData('quitar_imagen', event.target.checked)} className="rounded border-gray-300" />Quitar la imagen actual</label>}
                                {form.errors.imagen && <span className="block text-xs text-red-600">{form.errors.imagen}</span>}
                            </div>
                        </div>
                        <div className="sm:col-span-2"><Campo label="Nombre *" error={form.errors.nombre}>{campo('nombre', { required: true, autoFocus: true })}</Campo></div>
                        <Campo label="Código de barras" error={form.errors.codigo_barras}>{campo('codigo_barras')}</Campo>
                        <Campo label="Principio activo" error={form.errors.principio_activo}>{campo('principio_activo')}</Campo>
                        <Campo label="Forma farmacéutica" error={form.errors.forma_farmaceutica}>{campo('forma_farmaceutica')}</Campo>
                        <Campo label="Presentación" error={form.errors.presentacion}>{campo('presentacion')}</Campo>
                        <div className="sm:col-span-2"><Campo label="Laboratorio" error={form.errors.laboratorio_id}><select value={form.data.laboratorio_id ?? ''} onChange={(event) => form.setData('laboratorio_id', event.target.value)} className={inputClass}><option value="">— Sin laboratorio —</option>{laboratorios.map((lab) => <option key={lab.id} value={lab.id}>{lab.nombre}</option>)}</select></Campo></div>
                        <p className="text-xs text-gray-500 sm:col-span-2">Estos datos son del catálogo y se ven igual en todas las sucursales.</p>
                    </div>}
                    {accion.tipo === 'precio' && <div className="grid gap-4 sm:grid-cols-2">
                        <Campo label="Precio de venta (Bs) *" error={form.errors.precio_venta}>{campo('precio_venta', { type: 'number', min: 0, step: '0.01', required: true, autoFocus: true })}</Campo>
                        <Campo label="Stock mínimo" error={form.errors.stock_minimo}>{campo('stock_minimo', { type: 'number', min: 0, step: 1 })}</Campo>
                    </div>}
                    {accion.tipo === 'ajuste' && <div className="grid gap-4 sm:grid-cols-2">
                        <Campo label="Lote *" error={form.errors.lote}>{campo('lote', { required: true })}</Campo>
                        <Campo label="Vencimiento *" error={form.errors.vencimiento}>{campo('vencimiento', { type: 'date', required: true })}</Campo>
                        <Campo label="Precio de compra (Bs) *" error={form.errors.precio_compra}>{campo('precio_compra', { type: 'number', min: 0, step: '0.0001', required: true })}</Campo>
                        <Campo label="Cantidad real *" error={form.errors.cantidad}>{campo('cantidad', { type: 'number', min: 0, step: 1, required: true })}</Campo>
                        <Campo label="Descuento (%)" error={form.errors.descuento_porcentaje}>{campo('descuento_porcentaje', { type: 'number', min: 0, max: 100, step: '0.01', required: true })}</Campo>
                    </div>}
                    {accion.tipo === 'baja' && <p className="rounded-md bg-red-50 p-3 text-sm text-red-700">Las {accion.lote.cantidad} unidades del lote saldrán del inventario. El lote se conserva en el historial.</p>}
                    {(accion.tipo === 'ajuste' || accion.tipo === 'baja') && <Campo label="Motivo * (queda en la auditoría)" error={form.errors.motivo}>
                        <textarea required minLength={5} rows={2} value={form.data.motivo ?? ''} onChange={(event) => form.setData('motivo', event.target.value)} className={inputClass} placeholder={accion.tipo === 'baja' ? 'Ej: Producto vencido, envase dañado…' : 'Ej: Conteo físico del 30/10'} />
                    </Campo>}
                    <div className="flex justify-end gap-3 pt-2">
                        <button type="button" onClick={cerrar} className="rounded-md border border-gray-200 px-4 py-2 text-sm text-gray-600 hover:bg-gray-50">Cancelar</button>
                        <button type="submit" disabled={form.processing} className={`rounded-md px-4 py-2 text-sm font-semibold text-white disabled:opacity-60 ${accion.tipo === 'baja' ? 'bg-red-600 hover:bg-red-700' : 'bg-teal-600 hover:bg-teal-700'}`}>{accion.tipo === 'baja' ? 'Dar de baja' : 'Guardar'}</button>
                    </div>
                </form>}
            </Modal>
        </AuthenticatedLayout>
    );
}
