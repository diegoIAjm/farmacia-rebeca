import { useForm } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import Modal from '@/Components/Modal';

/* Pide el motivo y anula la venta; el stock vuelve a sus lotes. */
export default function AnularVentaModal({ venta, onClose }) {
    const form = useForm({ motivo: '' });
    const cerrar = () => { form.reset(); form.clearErrors(); onClose(); };
    const enviar = (event) => {
        event.preventDefault();
        form.post(route('ventas.anular', venta.id), { preserveScroll: true, onSuccess: cerrar });
    };

    return (
        <Modal show={Boolean(venta)} onClose={cerrar} maxWidth="md">
            {venta && <form onSubmit={enviar} className="p-6">
                <DialogTitle className="text-lg font-semibold text-gray-800">Anular venta {venta.codigo}</DialogTitle>
                <p className="mt-3 text-sm text-gray-600">Las unidades vendidas vuelven al inventario y la venta deja de contar en caja y reportes. No se puede deshacer.</p>
                <label className="mt-4 block text-sm font-medium text-gray-600">Motivo *
                    <textarea required minLength={5} rows={3} autoFocus value={form.data.motivo} onChange={(event) => form.setData('motivo', event.target.value)} placeholder="Ej: El cliente devolvió el producto" className="mt-1 block w-full rounded-md border-gray-300 text-sm focus:border-rose-500 focus:ring-rose-500" />
                </label>
                {form.errors.motivo && <p role="alert" className="mt-1 text-xs text-red-600">{form.errors.motivo}</p>}
                <div className="mt-6 flex justify-end gap-3">
                    <button type="button" onClick={cerrar} className="rounded border px-4 py-2 text-sm">Cancelar</button>
                    <button type="submit" disabled={form.processing} className="rounded bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-60">Anular venta</button>
                </div>
            </form>}
        </Modal>
    );
}
