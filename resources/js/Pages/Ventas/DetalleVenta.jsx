import { useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { FileText, Boxes, Banknote, X, Ban, TriangleAlert } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import ProductoImagen from '@/Components/ProductoImagen';
import AnularVentaModal from './AnularVentaModal';
import { bs, fechaHora, pagos } from './Historial';
import './DetalleVenta.css';

const fecha = (iso) => new Date(`${iso}T12:00:00`).toLocaleDateString('es-BO');
/* Explica el estado de los productos de una venta importada, sin alterar sus importes. */
const avisoDetalles = (venta) => ({
    completo: '',
    completo_con_diferencia_minima: ` La suma de los productos difiere en ${bs(venta.diferencia_detalles)} del total registrado (redondeo del sistema antiguo).`,
    sin_detalles_en_origen: ' El sistema antiguo no registró productos para esta venta; solo se conoce el total pagado.',
    incompleto: ` Los productos registrados en el sistema antiguo no cubren el total (diferencia ${bs(venta.diferencia_detalles)}).`,
    id_duplicado_sin_asignar: ' Su ID original se repite en otra venta y sus productos no pueden asignarse con certeza; quedan pendientes de revisión.',
}[venta.detalles_estado] ?? (venta.detalles_pendientes ? ' Los productos vendidos aún no se han incorporado; solo se conoce el total pagado.' : ''));
/* «10.0000» → «10», «1.5000» → «1.5». */
const porcentaje = (valor) => String(valor).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
const importe = (valor) => (valor === null || valor === undefined ? 'No registrado' : bs(valor));

export default function DetalleVenta({ venta, puede }) {
    const [anulando, setAnulando] = useState(false);
    const anulada = venta.estado === 'anulada';

    return (
        <AuthenticatedLayout>
            <Head title={`Venta ${venta.codigo}`} />
            <nav aria-label="Ruta de navegación" className="mb-4 flex gap-3 text-sm text-slate-600"><Link href={route('dashboard')} className="text-blue-600 underline">Inicio</Link><span>/</span><Link href={route('ventas.historial')} className="text-blue-600 underline">Historial</Link><span>/</span><span>{venta.codigo}</span></nav>
            <section className="sale-detail" aria-labelledby="sale-detail-title">
                <header className="sale-detail-header"><h1 id="sale-detail-title"><FileText size={17} aria-hidden="true" />Venta {venta.codigo} · {venta.sucursal}</h1><Link href={route('ventas.historial')} aria-label="Volver al historial" className="sale-detail-no-print"><X size={18} /></Link></header>
                <div className="sale-detail-body">
                    {anulada && <div role="status" className="mb-4 flex gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"><TriangleAlert size={18} className="shrink-0" aria-hidden="true" /><p><strong>Venta anulada</strong> por {venta.anulada_por ?? '—'} el {venta.anulada_at ? fechaHora(venta.anulada_at) : '—'}. Motivo: {venta.motivo_anulacion}</p></div>}
                    <div className="sale-detail-fields sale-detail-fields-four">{[['Código', venta.codigo], ['Fecha y hora', fechaHora(venta.fecha)], ['Usuario', venta.usuario ?? '—'], ['Tipo de pago', pagos[venta.metodo_pago]?.label ?? venta.metodo_pago]].map(([label, valor]) => <label key={label}>{label}<input readOnly value={valor} /></label>)}</div>
                    <div className="sale-detail-fields sale-detail-fields-three">{[['Cliente', venta.cliente_nombre], ['Documento', venta.cliente_documento], ['Estado', anulada ? 'Anulada' : 'Completada']].map(([label, valor]) => <label key={label}>{label}<input readOnly value={valor} /></label>)}</div>
                    {venta.es_historica && <div role="status" className="mb-4 flex gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700"><TriangleAlert size={18} className="shrink-0" aria-hidden="true" /><p><strong>Venta importada del sistema antiguo</strong> (ID original {venta.codigo_original}).{avisoDetalles(venta)}</p></div>}
                    <h2 className="sale-detail-products-title"><Boxes size={19} aria-hidden="true" />Productos vendidos<span>{venta.detalles.length}</span></h2>
                    <div className="sale-detail-products">{venta.detalles.map((detalle) => <article key={detalle.id} className="sale-detail-product">
                        <div className="sale-detail-product-image"><ProductoImagen src={detalle.imagen_url} alt={detalle.producto} className="h-28 w-28" /></div>
                        <h3>{detalle.producto}{detalle.presentacion && <span className="block font-normal text-gray-500">{detalle.presentacion}</span>}</h3>
                        <p className="sale-detail-price"><Banknote size={16} aria-hidden="true" />{bs(detalle.precio_unitario)}</p>
                        <p className="sale-detail-quantity">Cantidad: {detalle.cantidad}{detalle.lote ? ` · Lote ${detalle.lote}${detalle.vencimiento ? ` (vence ${/^\d{4}-\d{2}-\d{2}$/.test(detalle.vencimiento) ? fecha(detalle.vencimiento) : detalle.vencimiento})` : ''}` : ''}</p>
                        <dl><div><dt>Subtotal:</dt><dd>{bs(detalle.importe_bruto)}</dd></div><div><dt>Descuento{detalle.descuento_porcentaje !== null && Number(detalle.descuento_porcentaje) !== 0 ? ` (${porcentaje(detalle.descuento_porcentaje)} %)` : ''}:</dt><dd>- {bs(detalle.descuento_importe)}</dd></div><div className="sale-detail-product-total"><dt>Total:</dt><dd>{bs(detalle.total_linea)}</dd></div></dl>
                    </article>)}</div>
                    <dl className="sale-detail-totals"><div><dt>Subtotal:</dt><dd>{importe(venta.subtotal)}</dd></div><div><dt>Descuento Total:</dt><dd>{venta.descuento_total === null || venta.descuento_total === undefined ? importe(null) : `- ${bs(venta.descuento_total)}`}</dd></div><div className="sale-detail-grand-total"><dt>Total a Pagar:</dt><dd>{bs(venta.total)}</dd></div></dl>
                </div>
                <footer className="sale-detail-footer sale-detail-no-print">
                    <button type="button" className="sale-detail-pdf" onClick={() => window.print()} title="Guardar como PDF desde el diálogo de impresión"><FileText size={17} aria-hidden="true" />Imprimir / PDF</button>
                    {puede.anular && !anulada && !venta.es_historica && <button type="button" className="sale-detail-delete" onClick={() => setAnulando(true)}><Ban size={17} aria-hidden="true" />Anular venta</button>}
                </footer>
            </section>
            <AnularVentaModal venta={anulando ? venta : null} onClose={() => setAnulando(false)} />
        </AuthenticatedLayout>
    );
}
