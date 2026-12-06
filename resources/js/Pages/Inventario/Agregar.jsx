import { useEffect, useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Search, Info, Boxes, Barcode, QrCode, Pill, Layers, CalendarDays, DollarSign, Percent, Save, FlaskConical, Store, Tag, X, ImagePlus, Tablets } from 'lucide-react';
import ProductoImagen from '@/Components/ProductoImagen';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './Agregar.css';

const normalize = (value) => (value ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const fechaEnDias = (dias) => {
    const date = new Date();
    date.setDate(date.getDate() + dias);
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/La_Paz', year: 'numeric', month: '2-digit', day: '2-digit' }).format(date);
};
const vacio = { producto_id: null, nombre: '', codigo_barras: '', principio_activo: '', forma_farmaceutica: '', presentacion: '', imagen: null, laboratorio_id: '', laboratorio_nombre: '', lote: '', vencimiento: fechaEnDias(365), precio_compra: '', precio_venta: '', cantidad: '', descuento_porcentaje: '0' };

function Field({ label, icon: Icon, required, help, error, ...props }) {
    return <div className="add-product-field"><label htmlFor={props.id}><Icon size={13} aria-hidden="true" />{label}{required && <span className="add-product-required">*</span>}</label><input {...props} required={required} aria-invalid={Boolean(error)} aria-describedby={help || error ? `${props.id}-help` : undefined} />{(error || help) && <p id={`${props.id}-help`} className={error ? 'add-product-error' : undefined}>{error || help}</p>}</div>;
}

export default function Agregar({ productos, laboratorios, sucursales, sucursal_actual, margen }) {
    const { auth } = usePage().props;
    const esSuperadmin = sucursales.length > 0;
    const [search, setSearch] = useState('');
    const form = useForm({ ...vacio, sucursal_id: esSuperadmin ? String(sucursales[0]?.id ?? '') : '' });
    const { data, setData, errors } = form;
    const sucursalId = esSuperadmin ? Number(data.sucursal_id) : sucursal_actual?.id;
    const seleccionado = productos.find((producto) => producto.id === data.producto_id);
    const [vistaPrevia, setVistaPrevia] = useState(null);
    const precioSugerido = Number(data.precio_compra) > 0 ? (Number(data.precio_compra) * (1 + margen / 100)).toFixed(2) : null;
    const results = search.trim() ? productos.filter((producto) => normalize(`${producto.nombre} ${producto.codigo_barras} ${producto.principio_activo}`).includes(normalize(search.trim()))).slice(0, 30) : [];

    const update = (event) => setData(event.target.name, event.target.value);

    useEffect(() => {
        if (!data.imagen) { setVistaPrevia(null); return undefined; }
        const url = URL.createObjectURL(data.imagen);
        setVistaPrevia(url);
        return () => URL.revokeObjectURL(url);
    }, [data.imagen]);
    const elegir = (producto) => {
        setData((actual) => ({
            ...actual,
            producto_id: producto.id,
            nombre: producto.nombre,
            codigo_barras: producto.codigo_barras ?? '',
            principio_activo: producto.principio_activo ?? '',
            forma_farmaceutica: producto.forma_farmaceutica ?? '',
            presentacion: producto.presentacion ?? '',
            laboratorio_id: producto.laboratorio_id ? String(producto.laboratorio_id) : '',
            laboratorio_nombre: '',
            precio_venta: producto.precios?.[sucursalId] ?? actual.precio_venta,
        }));
        setSearch('');
    };
    const quitarSeleccion = () => setData((actual) => ({ ...actual, ...vacio, lote: actual.lote, vencimiento: actual.vencimiento, precio_compra: actual.precio_compra, cantidad: actual.cantidad }));
    const guardar = (event) => {
        event.preventDefault();
        form.transform((valores) => ({ ...valores, laboratorio_id: valores.laboratorio_id || null }));
        form.post(route('inventario.store'), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => form.setData((actual) => ({ ...vacio, sucursal_id: actual.sucursal_id })),
        });
    };

    return (
        <AuthenticatedLayout contentClassName="p-0">
            <Head title="Ingresar al inventario" />
            <div className="add-product-page">
                <nav aria-label="Ruta de navegación" className="add-product-breadcrumb"><Link href={route('dashboard')}>Inicio</Link><span aria-hidden="true">/</span><Link href={route('inventario.index')}>Inventario</Link><span aria-hidden="true">/</span><span>Ingresar</span></nav>
                <section className="add-product-card" aria-labelledby="add-product-title">
                    <header className="add-product-header"><h1 id="add-product-title">Ingresar producto al inventario</h1><span>{auth?.user?.nombre}</span></header>
                    <div className="add-product-search"><label htmlFor="existing-product" className="sr-only">Buscar producto por nombre o código</label><input id="existing-product" type="search" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Buscar producto existente por nombre, código, principio activo..." aria-controls={search.trim() ? 'product-search-results' : undefined} /><Search size={19} aria-hidden="true" />
                        {search.trim() && <div id="product-search-results" className="add-product-results"><p className="sr-only" role="status">{results.length} productos encontrados</p>{results.map((producto) => <button key={producto.id} type="button" onClick={() => elegir(producto)}><strong>{producto.nombre}</strong><span>{producto.codigo_barras || 'Sin código'}</span></button>)}{!results.length && <p>No existe. Completa el formulario para crear el producto nuevo.</p>}</div>}
                    </div>
                    <p className="add-product-search-help"><Info size={14} aria-hidden="true" />Si el producto ya existe, selecciónalo; si no, se creará con los datos del formulario.</p>
                    <form onSubmit={guardar}>
                        <div className="add-product-columns">
                            <section className="add-product-section"><h2><Info size={17} aria-hidden="true" />Producto</h2><div className="add-product-stock-fields">
                                {seleccionado && <p className="add-product-selected">Producto existente: <strong>{seleccionado.nombre}</strong><button type="button" onClick={quitarSeleccion} aria-label="Quitar producto seleccionado"><X size={14} /></button></p>}
                                <Field id="product-name" name="nombre" label="Nombre del producto" icon={Pill} required={!data.producto_id} disabled={Boolean(data.producto_id)} value={data.nombre} onChange={update} placeholder="Ej: PARACETAMOL 500MG" error={errors.nombre} />
                                <Field id="product-barcode" name="codigo_barras" label="Código de barras" icon={QrCode} disabled={Boolean(data.producto_id)} value={data.codigo_barras} onChange={update} placeholder="Ej: 7750012345678" error={errors.codigo_barras} />
                                <Field id="product-active" name="principio_activo" label="Principio activo" icon={Barcode} disabled={Boolean(data.producto_id)} value={data.principio_activo} onChange={update} placeholder="Ej: Paracetamol" error={errors.principio_activo} />
                                <Field id="product-form" name="forma_farmaceutica" label="Forma farmacéutica" icon={Tablets} disabled={Boolean(data.producto_id)} value={data.forma_farmaceutica} onChange={update} placeholder="Ej: Comprimidos, Jarabe, Crema" error={errors.forma_farmaceutica} list="formas-farmaceuticas" />
                                <datalist id="formas-farmaceuticas">{['Comprimidos', 'Cápsulas', 'Jarabe', 'Suspensión', 'Gotas', 'Crema', 'Pomada', 'Inyectable', 'Sobres', 'Dispositivo'].map((forma) => <option key={forma} value={forma} />)}</datalist>
                                <Field id="product-presentation" name="presentacion" label="Presentación" icon={Boxes} disabled={Boolean(data.producto_id)} value={data.presentacion} onChange={update} placeholder="Ej: Caja x 100 tabletas" error={errors.presentacion} />
                                <div className="add-product-field"><label htmlFor="product-image"><ImagePlus size={13} aria-hidden="true" />Imagen del producto {seleccionado?.imagen_url ? '(reemplaza la actual)' : '(opcional)'}</label>
                                    <div className="mt-2 flex items-center gap-3">
                                        <ProductoImagen src={vistaPrevia ?? seleccionado?.imagen_url} alt="Vista previa de la imagen" className="h-20 w-20 shrink-0 border border-gray-200" />
                                        <div className="min-w-0 flex-1 text-xs text-gray-500">
                                            <input key={data.imagen ? 'con-imagen' : 'sin-imagen'} id="product-image" type="file" accept="image/jpeg,image/png,image/webp" onChange={(event) => setData('imagen', event.target.files[0] ?? null)} className="block w-full text-xs file:mr-3 file:rounded file:border-0 file:bg-teal-50 file:px-3 file:py-2 file:text-teal-700 hover:file:bg-teal-100" style={{ height: 'auto', borderBottom: 0, padding: 0 }} />
                                            <p className="mt-1">JPG, PNG o WEBP · máximo 4 MB.</p>
                                            {data.imagen && <button type="button" onClick={() => setData('imagen', null)} className="mt-1 text-red-600 underline">Quitar imagen elegida</button>}
                                        </div>
                                    </div>
                                    {errors.imagen && <p className="add-product-error">{errors.imagen}</p>}
                                </div>
                                <div className="add-product-field"><label htmlFor="product-lab"><FlaskConical size={13} aria-hidden="true" />Laboratorio (a quién se compra)</label>
                                    <select id="product-lab" name="laboratorio_id" value={data.laboratorio_id} onChange={update}><option value="">— Nuevo o sin laboratorio —</option>{laboratorios.map((lab) => <option key={lab.id} value={lab.id}>{lab.nombre}</option>)}</select>
                                    {!data.laboratorio_id && <input name="laboratorio_nombre" value={data.laboratorio_nombre} onChange={update} placeholder="Escribe el nombre si es un laboratorio nuevo" aria-label="Nombre de laboratorio nuevo" />}
                                    {errors.laboratorio_id && <p className="add-product-error">{errors.laboratorio_id}</p>}
                                </div>
                            </div></section>
                            <section className="add-product-section"><h2><Boxes size={18} aria-hidden="true" />Ingreso y precios</h2><div className="add-product-stock-fields">
                                {esSuperadmin
                                    ? <div className="add-product-field"><label htmlFor="product-branch"><Store size={13} aria-hidden="true" />Sucursal<span className="add-product-required">*</span></label><select id="product-branch" name="sucursal_id" required value={data.sucursal_id} onChange={(event) => setData((actual) => ({ ...actual, sucursal_id: event.target.value, precio_venta: seleccionado?.precios?.[event.target.value] ?? actual.precio_venta }))}>{sucursales.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}</select>{errors.sucursal_id && <p className="add-product-error">{errors.sucursal_id}</p>}</div>
                                    : <p className="add-product-selected"><Store size={14} aria-hidden="true" />Sucursal: <strong>{sucursal_actual?.nombre ?? 'Sin sucursal asignada'}</strong></p>}
                                <Field id="product-batch" name="lote" label="Lote" icon={Layers} required value={data.lote} onChange={update} placeholder="Número de lote" error={errors.lote} />
                                <Field id="product-expiry" name="vencimiento" label="Vencimiento" icon={CalendarDays} required type="date" min={fechaEnDias(1)} value={data.vencimiento} onChange={update} error={errors.vencimiento} />
                                <Field id="product-quantity" name="cantidad" label="Cantidad (unidades)" icon={Boxes} required type="number" min="1" step="1" value={data.cantidad} onChange={update} placeholder="0" error={errors.cantidad} />
                                <Field id="product-cost" name="precio_compra" label="Precio de compra al laboratorio (Bs c/u)" icon={DollarSign} required type="number" min="0" step="0.0001" value={data.precio_compra} onChange={update} placeholder="0.00" error={errors.precio_compra} />
                                <Field id="product-price" name="precio_venta" label="Precio de venta al cliente en esta sucursal (Bs)" icon={Tag} required type="number" min="0" step="0.01" value={data.precio_venta} onChange={update} placeholder="0.00" error={errors.precio_venta} help={seleccionado?.precios?.[sucursalId] !== undefined ? `Precio actual en la sucursal: Bs ${Number(seleccionado.precios[sucursalId]).toFixed(2)}. Si lo cambias, se actualiza para todo el producto en esta sucursal.` : precioSugerido ? `Sugerido con ${margen}% de margen: Bs ${precioSugerido}` : undefined} />
                                <Field id="product-discount" name="descuento_porcentaje" label="Descuento del lote (%)" icon={Percent} type="number" min="0" max="100" step="0.01" value={data.descuento_porcentaje} onChange={update} help="Opcional - 0% si no aplica" error={errors.descuento_porcentaje} />
                            </div></section>
                        </div>
                        <div className="add-product-actions"><button type="submit" disabled={form.processing}><Save size={17} aria-hidden="true" />{form.processing ? 'Guardando…' : 'Registrar ingreso'}</button></div>
                    </form>
                </section>
                <footer className="add-product-footer">Copyright © 2026 MMG DIGITAL SYSTEM</footer>
            </div>
        </AuthenticatedLayout>
    );
}
