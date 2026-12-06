import { useEffect, useRef, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Tag, Minus, Plus, Edit, Trash, Search, Banknote, CreditCard, QrCode, ShoppingCart, ReceiptText } from 'lucide-react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import Paginacion from '@/Components/Paginacion';
import ProductoImagen from '@/Components/ProductoImagen';
import SelectorSucursal from '@/Components/SelectorSucursal';

const redondear = (valor) => Math.round((Number(valor) || 0) * 100) / 100;
const bs = (valor) => `Bs ${redondear(valor).toFixed(2)}`;
const fecha = (iso) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('es-BO') : '—');
const metodos = [
    { id: 'efectivo', label: 'Efectivo', icon: Banknote },
    { id: 'tarjeta', label: 'Tarjeta', icon: CreditCard },
    { id: 'qr', label: 'QR', icon: QrCode },
];
const clienteVacio = { nombre: '', documento: '' };
const controlClass = 'inline-flex h-9 items-center justify-center rounded border border-gray-400 px-3 text-gray-500 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-40';
const inputClass = 'mt-1 block h-10 w-full rounded-lg border-gray-200 text-sm focus:border-emerald-500 focus:ring-emerald-500';

export default function Index({ productos, sucursal_actual, sucursales, filters }) {
    const { flash, errors } = usePage().props;
    const [search, setSearch] = useState(filters.search ?? '');
    const [carrito, setCarrito] = useState([]);
    const [cliente, setCliente] = useState(clienteVacio);
    const [metodoPago, setMetodoPago] = useState('efectivo');
    const [recibido, setRecibido] = useState('');
    const [editando, setEditando] = useState(null);
    const [cantidadEditada, setCantidadEditada] = useState(1);
    const [descuentoBs, setDescuentoBs] = useState('0');
    const [descuentoPorcentaje, setDescuentoPorcentaje] = useState('0');
    const [procesando, setProcesando] = useState(false);
    const primeraCarga = useRef(true);
    const buscador = useRef(null);

    useEffect(() => {
        if (primeraCarga.current) { primeraCarga.current = false; return; }
        const timer = setTimeout(() => router.get(route('ventas.pos'), { search, sucursal_id: filters.sucursal_id }, { preserveState: true, preserveScroll: true, replace: true, only: ['productos', 'filters'] }), 300);
        return () => clearTimeout(timer);
    }, [search]);

    const subtotal = carrito.reduce((suma, item) => suma + item.precio * item.cantidad, 0);
    const descuentoTotal = carrito.reduce((suma, item) => suma + item.descuento * item.cantidad, 0);
    const total = redondear(subtotal - descuentoTotal);
    const cambio = redondear(Number(recibido) - total);
    const errorDe = (indice, campo) => errors?.[`items.${indice}.${campo}`];
    const erroresGenerales = ['items', 'metodo_pago', 'sucursal_id', 'cliente_nombre', 'cliente_documento'].map((campo) => errors?.[campo]).filter(Boolean);

    const agregar = (producto) => {
        if (producto.vencido) return;
        setCarrito((actual) => {
            const existente = actual.find((item) => item.id === producto.id);
            if (existente) return existente.cantidad >= producto.stock ? actual : actual.map((item) => item.id === producto.id ? { ...item, cantidad: item.cantidad + 1 } : item);
            return [...actual, { ...producto, cantidad: 1, descuento: redondear(producto.precio * producto.descuento_porcentaje / 100) }];
        });
    };
    const actualizarCantidad = (id, cantidad) => setCarrito((actual) => actual.map((item) => item.id === id && Number.isInteger(cantidad) && cantidad >= 1 && cantidad <= item.stock ? { ...item, cantidad } : item));
    const quitar = (id) => setCarrito((actual) => actual.filter((item) => item.id !== id));

    // Enter en el buscador: si el texto coincide con un código de barras, se agrega directo (lector de códigos).
    const alPresionarEnter = (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        const codigo = search.trim();
        const vendibles = productos.data.filter((lote) => !lote.vencido);
        const coincidentes = vendibles.filter((lote) => lote.codigo_barras && lote.codigo_barras === codigo);
        const encontrado = coincidentes.find((lote) => lote.primero_en_vencer) ?? coincidentes[0];
        if (encontrado) { agregar(encontrado); setSearch(''); }
        else if (vendibles.length === 1) { agregar(vendibles[0]); setSearch(''); }
    };

    const abrirEdicion = (item) => {
        setEditando(item);
        setCantidadEditada(item.cantidad);
        setDescuentoBs(String(item.descuento));
        setDescuentoPorcentaje(String(item.precio ? redondear(item.descuento / item.precio * 100) : 0));
    };
    const descuentoEditado = redondear(descuentoBs);
    const edicionValida = editando && Number.isInteger(Number(cantidadEditada)) && Number(cantidadEditada) >= 1 && Number(cantidadEditada) <= editando.stock && descuentoEditado >= 0 && descuentoEditado <= editando.precio;
    const editarDescuentoBs = (valor) => { setDescuentoBs(valor); setDescuentoPorcentaje(String(editando.precio ? redondear(Number(valor) / editando.precio * 100) : 0)); };
    const editarDescuentoPorcentaje = (valor) => { setDescuentoPorcentaje(valor); setDescuentoBs(String(redondear(editando.precio * Number(valor) / 100))); };
    const guardarEdicion = (event) => {
        event.preventDefault();
        if (!edicionValida) return;
        setCarrito((actual) => actual.map((item) => item.id === editando.id ? { ...item, cantidad: Number(cantidadEditada), descuento: descuentoEditado } : item));
        setEditando(null);
    };

    const cobrar = () => {
        if (!carrito.length || procesando) return;
        router.post(route('ventas.store'), {
            sucursal_id: filters.sucursal_id,
            metodo_pago: metodoPago,
            cliente_nombre: cliente.nombre,
            cliente_documento: cliente.documento,
            items: carrito.map((item) => ({ producto_id: item.producto_id, lote_id: item.id, cantidad: item.cantidad, descuento: item.descuento })),
        }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setProcesando(true),
            onFinish: () => setProcesando(false),
            onSuccess: () => { setCarrito([]); setCliente(clienteVacio); setRecibido(''); setMetodoPago('efectivo'); setSearch(''); buscador.current?.focus(); },
        });
    };

    return (
        <AuthenticatedLayout contentClassName="p-0 lg:p-0">
            <Head title={`POS ${sucursal_actual?.nombre ?? ''}`} />
            <div className="flex min-h-full flex-col bg-gray-100 font-sans text-gray-800">
                <div className="mx-2 mt-2 flex flex-1 flex-col overflow-hidden rounded-lg border border-gray-300 bg-white shadow-sm sm:mx-4">
                    <header className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 bg-white px-5 py-3">
                        <h1 className="text-2xl font-normal">POS · {sucursal_actual?.nombre ?? 'Sin sucursal'}</h1>
                        <SelectorSucursal sucursales={sucursales} valor={filters.sucursal_id} ruta="ventas.pos" />
                    </header>
                    {flash?.venta_id && <Link href={route('ventas.show', flash.venta_id)} className="mx-4 mt-3 inline-flex items-center gap-1 self-start text-sm font-semibold text-emerald-700 underline"><ReceiptText size={16} aria-hidden="true" />Ver comprobante de la última venta</Link>}
                    <div className="flex flex-1 flex-col lg:flex-row">
                        <section aria-label="Catálogo de productos" className="flex w-full flex-col p-4 lg:w-[66%] lg:p-5">
                            <div className="relative mb-4">
                                <label htmlFor="pos-search" className="sr-only">Buscar por nombre, código de barras o principio activo</label>
                                <input ref={buscador} id="pos-search" type="search" autoFocus value={search} onChange={(event) => setSearch(event.target.value)} onKeyDown={alPresionarEnter} placeholder="Buscar o escanear código de barras…" className="h-11 w-full rounded-lg border-gray-300 pl-10 text-sm focus:border-emerald-500 focus:ring-emerald-500" />
                                <Search size={18} aria-hidden="true" className="absolute left-3 top-3.5 text-gray-400" />
                            </div>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {productos.data.map((producto) => {
                                    const enCarrito = carrito.find((item) => item.id === producto.id)?.cantidad ?? 0;
                                    return (
                                        <button key={producto.id} type="button" onClick={() => agregar(producto)} disabled={producto.vencido || enCarrito >= producto.stock} title={producto.vencido ? 'Lote vencido: no se puede vender' : undefined} aria-label={producto.vencido ? `${producto.nombre}, lote ${producto.lote} vencido: no se puede vender` : `Agregar ${producto.nombre}, lote ${producto.lote}, al carrito`} className={`relative flex flex-col items-center rounded-lg border bg-white px-3 pb-4 pt-7 text-center shadow-sm transition hover:shadow-md focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50 ${producto.vencido || producto.vence_pronto ? 'border-red-400 ring-1 ring-red-400' : 'border-gray-300'}`}>
                                            <span className="absolute left-1.5 top-2 flex flex-col items-start gap-1">
                                                {producto.vencido && <span className="rounded-md bg-red-600 px-2 py-0.5 text-xs font-bold text-white">VENCIDO</span>}
                                                {producto.primero_en_vencer && <span className="rounded-md bg-emerald-600 px-2 py-0.5 text-xs font-bold text-white">Primero en vencer</span>}
                                                {producto.vence_pronto && <span className="rounded-md bg-red-500 px-2 py-0.5 text-xs font-bold text-white">Vence pronto</span>}
                                            </span>
                                            {enCarrito > 0 && <span className="absolute right-2 top-2 rounded-full bg-emerald-600 px-2 py-0.5 text-xs font-bold text-white">{enCarrito} en carrito</span>}
                                            <ProductoImagen src={producto.imagen_url} alt={producto.nombre} className="mb-3 h-24 w-24" />
                                            <h2 className="w-full border-b border-gray-200 pb-1 text-sm font-bold uppercase">{producto.nombre}</h2>
                                            <p className="flex w-full items-center justify-center gap-1 border-b border-gray-200 py-2 text-sm font-bold text-emerald-600"><Tag size={15} aria-hidden="true" />{bs(producto.precio)}{producto.descuento_porcentaje > 0 && <span className="ml-1 rounded bg-amber-100 px-1.5 text-xs text-amber-700">-{producto.descuento_porcentaje}%</span>}</p>
                                            <div className="w-full space-y-1 pt-1 text-xs leading-4 text-gray-500">
                                                <p><strong>Código:</strong> {producto.codigo_barras || '—'}</p>
                                                {producto.principio_activo && <p><strong>Princ. activo:</strong> {producto.principio_activo}</p>}
                                                {producto.laboratorio && <p><strong>Laboratorio:</strong> {producto.laboratorio}</p>}
                                                {(producto.forma_farmaceutica || producto.presentacion) && <p>{[producto.forma_farmaceutica, producto.presentacion].filter(Boolean).join(' · ')}</p>}
                                                <p><strong>Lote:</strong> {producto.lote} | <strong>Vence:</strong> {fecha(producto.vencimiento)}</p>
                                                <p><strong>Stock: <span className="text-emerald-600">{producto.stock - enCarrito}</span></strong></p>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                            {!productos.data.length && <div className="rounded-lg border border-dashed border-gray-300 p-10 text-center text-sm text-gray-500">
                                {filters.search ? 'Ningún producto con stock coincide con la búsqueda.' : <>No hay productos con stock y precio en esta sucursal.<br />Ingrésalos desde <Link href={route('inventario.agregar')} className="font-semibold text-emerald-700 underline">Inventario → Agregar producto</Link>.</>}
                            </div>}
                            <div className="mt-5"><Paginacion paginador={productos} etiqueta="productos" preserveState /></div>
                        </section>

                        <aside aria-label="Carrito de compras" className="flex w-full flex-col border-t border-gray-200 bg-white p-5 lg:w-[34%] lg:border-l lg:border-t-0">
                            <h2 className="mb-3 flex items-center gap-2 text-lg font-semibold"><ShoppingCart size={20} aria-hidden="true" />Carrito <span className="text-sm font-normal text-gray-400">({carrito.length})</span></h2>
                            <div className="space-y-3">
                                {carrito.map((item, indice) => <article key={item.id} className={`rounded-lg border p-3 ${errorDe(indice, 'cantidad') || errorDe(indice, 'producto_id') || errorDe(indice, 'descuento') ? 'border-red-300 bg-red-50/40' : 'border-gray-200'}`}>
                                    <div className="flex gap-3">
                                        <ProductoImagen src={item.imagen_url} alt="" className="h-14 w-14 shrink-0" />
                                        <div className="min-w-0 flex-1 text-xs text-gray-500">
                                            <h3 className="mb-1 text-sm font-bold text-gray-800">{item.nombre}</h3>
                                            <p><strong>Precio:</strong> {bs(item.precio)}{item.descuento > 0 && <> · <strong>Desc.:</strong> {bs(item.descuento)} c/u</>}</p>
                                            <p><strong>Subtotal:</strong> {bs((item.precio - item.descuento) * item.cantidad)} · <strong>Disponible:</strong> {item.stock - item.cantidad}</p>
                                        </div>
                                    </div>
                                    {[errorDe(indice, 'producto_id'), errorDe(indice, 'cantidad'), errorDe(indice, 'descuento')].filter(Boolean).map((mensaje) => <p key={mensaje} role="alert" className="mt-2 text-xs text-red-600">{mensaje}</p>)}
                                    <div className="mt-3 flex flex-wrap items-center gap-2">
                                        <div className="mr-auto flex items-center gap-3"><button type="button" aria-label={`Restar ${item.nombre}`} disabled={item.cantidad <= 1} onClick={() => actualizarCantidad(item.id, item.cantidad - 1)} className={controlClass}><Minus size={15} /></button><span aria-live="polite" className="min-w-5 text-center text-sm font-bold">{item.cantidad}</span><button type="button" aria-label={`Sumar ${item.nombre}`} disabled={item.cantidad >= item.stock} onClick={() => actualizarCantidad(item.id, item.cantidad + 1)} className={controlClass}><Plus size={15} /></button></div>
                                        <button type="button" onClick={() => abrirEdicion(item)} className="flex h-9 items-center justify-center gap-1 rounded border border-sky-400 px-3 text-sm text-sky-600 hover:bg-sky-50"><Edit size={15} />Editar</button>
                                        <button type="button" onClick={() => quitar(item.id)} aria-label={`Quitar ${item.nombre}`} className="flex h-9 items-center justify-center rounded border border-red-500 px-3 text-sm text-red-500 hover:bg-red-50"><Trash size={15} /></button>
                                    </div>
                                </article>)}
                                {!carrito.length && <p className="py-10 text-center text-sm text-gray-400">Toca un producto para agregarlo al carrito.</p>}
                            </div>

                            <div className="mt-5 space-y-3 border-t border-gray-200 pt-4">
                                <div className="grid grid-cols-2 gap-3">
                                    <label className="text-xs font-medium text-gray-600">Cliente<input value={cliente.nombre} onChange={(event) => setCliente((actual) => ({ ...actual, nombre: event.target.value }))} placeholder="Público en General" maxLength={200} className={inputClass} /></label>
                                    <label className="text-xs font-medium text-gray-600">CI / NIT<input value={cliente.documento} onChange={(event) => setCliente((actual) => ({ ...actual, documento: event.target.value }))} placeholder="0" maxLength={20} className={inputClass} /></label>
                                </div>
                                <fieldset>
                                    <legend className="text-xs font-medium text-gray-600">Método de pago</legend>
                                    <div className="mt-1 grid grid-cols-3 gap-2">{metodos.map(({ id, label, icon: Icon }) => <button key={id} type="button" aria-pressed={metodoPago === id} onClick={() => setMetodoPago(id)} className={`flex h-10 items-center justify-center gap-1.5 rounded-lg border text-sm ${metodoPago === id ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}><Icon size={16} aria-hidden="true" />{label}</button>)}</div>
                                </fieldset>
                                {metodoPago === 'efectivo' && <div className="grid grid-cols-2 items-end gap-3">
                                    <label className="text-xs font-medium text-gray-600">Recibido (Bs)<input type="number" min="0" step="0.10" value={recibido} onChange={(event) => setRecibido(event.target.value)} placeholder="0.00" className={inputClass} /></label>
                                    <p className={`pb-2 text-sm font-semibold ${recibido !== '' && cambio < 0 ? 'text-red-600' : 'text-gray-700'}`}>{recibido === '' ? 'Cambio: —' : cambio < 0 ? `Faltan ${bs(-cambio)}` : `Cambio: ${bs(cambio)}`}</p>
                                </div>}
                                <dl className="text-sm">{[['Subtotal', subtotal], ['Descuento', descuentoTotal]].map(([label, valor]) => <div key={label} className="flex justify-between border-b border-gray-100 py-1.5"><dt className="text-gray-500">{label}</dt><dd>{bs(valor)}</dd></div>)}<div className="flex justify-between py-2 text-base font-bold"><dt>Total a pagar</dt><dd>{bs(total)}</dd></div></dl>
                                {erroresGenerales.map((mensaje) => <p key={mensaje} role="alert" className="rounded bg-red-50 p-2 text-sm text-red-700">{mensaje}</p>)}
                                <button type="button" onClick={cobrar} disabled={!carrito.length || procesando} className="w-full rounded-lg bg-emerald-700 py-4 text-lg font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-40">{procesando ? 'Registrando…' : `Cobrar ${bs(total)}`}</button>
                            </div>
                        </aside>
                    </div>
                </div>
                <footer className="py-5 text-center text-sm font-bold text-gray-500">Copyright © 2026 MMG DIGITAL SYSTEM</footer>
            </div>

            <Dialog open={Boolean(editando)} onClose={() => setEditando(null)} className="relative z-[70]">
                <div className="fixed inset-0 bg-black/40" aria-hidden="true" />
                <div className="fixed inset-0 overflow-y-auto p-3 sm:p-6">
                    <div className="flex min-h-full items-center justify-center">
                        <DialogPanel className="w-full max-w-lg rounded-lg bg-white p-6 text-gray-700 shadow-xl">
                            <DialogTitle className="mb-4 text-xl font-semibold">Editar «{editando?.nombre}»</DialogTitle>
                            <form onSubmit={guardarEdicion} className="space-y-4">
                                <label className="block text-sm">Cantidad (máximo {editando?.stock})<input autoFocus required type="number" min="1" max={editando?.stock} step="1" value={cantidadEditada} onChange={(event) => setCantidadEditada(event.target.value)} className={inputClass} /></label>
                                <div className="grid grid-cols-2 gap-4">
                                    <label className="block text-sm">Descuento por unidad (Bs)<input required type="number" min="0" max={editando?.precio} step="0.01" value={descuentoBs} onChange={(event) => editarDescuentoBs(event.target.value)} className={inputClass} /></label>
                                    <label className="block text-sm">Descuento (%)<input required type="number" min="0" max="100" step="any" value={descuentoPorcentaje} onChange={(event) => editarDescuentoPorcentaje(event.target.value)} className={inputClass} /></label>
                                </div>
                                <p className="rounded-lg bg-cyan-50 p-3 text-sm text-cyan-900"><strong>Precio unitario:</strong> {bs(editando?.precio)} · <strong>Con descuento:</strong> {bs((editando?.precio ?? 0) - descuentoEditado)}</p>
                                <div className="flex justify-end gap-3 pt-2">
                                    <button type="button" onClick={() => setEditando(null)} className="rounded border border-gray-200 px-4 py-2 text-sm hover:bg-gray-50">Cancelar</button>
                                    <button type="submit" disabled={!edicionValida} className="rounded bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Actualizar</button>
                                </div>
                            </form>
                        </DialogPanel>
                    </div>
                </div>
            </Dialog>
        </AuthenticatedLayout>
    );
}
