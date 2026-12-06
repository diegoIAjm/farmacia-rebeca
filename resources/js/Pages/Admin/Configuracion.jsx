import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import { Store, Settings, Plus, Pencil, Power, Save, X } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Input from '@/Components/Input';
import Modal from '@/Components/Modal';

const sucursalVacia = { nombre: '', direccion: '', telefono: '' };
const inputClass = 'mt-2 block w-full text-sm focus:border-teal-500 focus:ring-teal-500';
const greenButton = 'inline-flex items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60';
const tabs = [{ id: 'sucursales', ruta: 'admin.sucursales', label: 'Sucursales', icon: Store }, { id: 'parametros', ruta: 'admin.configuracion', label: 'Parámetros del Sistema', icon: Settings }];

function Error({ mensaje }) {
    return mensaje ? <span role="alert" className="mt-1 block text-xs font-normal text-rose-600">{mensaje}</span> : null;
}

export default function Configuracion({ tab, sucursales, parametros }) {
    const [modal, setModal] = useState(null);
    const sucursalForm = useForm(sucursalVacia);
    const parametrosForm = useForm({ empresa: parametros.empresa, margen: parametros.margen, stock_bajo: parametros.stock_bajo, stock_critico: parametros.stock_critico });

    const abrir = (tipo, sucursal = null) => {
        sucursalForm.clearErrors();
        sucursalForm.setData(sucursal ? { nombre: sucursal.nombre, direccion: sucursal.direccion ?? '', telefono: sucursal.telefono ?? '' } : sucursalVacia);
        setModal({ tipo, sucursal });
    };
    const cerrar = () => setModal(null);
    const guardarSucursal = (event) => {
        event.preventDefault();
        const opciones = { preserveScroll: true, onSuccess: cerrar };
        if (modal.tipo === 'editar') sucursalForm.put(route('admin.sucursales.update', modal.sucursal.id), opciones);
        else sucursalForm.post(route('admin.sucursales.store'), opciones);
    };
    const cambiarEstado = () => router.post(route('admin.sucursales.toggle', modal.sucursal.id), {}, { preserveScroll: true, onSuccess: cerrar });
    const guardarParametros = (event) => {
        event.preventDefault();
        parametrosForm.put(route('admin.configuracion.update'), { preserveScroll: true });
    };
    const campoParametro = (name) => ({ name, value: parametrosForm.data[name], onChange: (event) => parametrosForm.setData(name, event.target.value) });

    return (
        <AuthenticatedLayout>
            <Head title="Administración Global" />
            <div className="mx-auto max-w-screen-2xl space-y-6">
                <header><h1 className="text-2xl font-bold tracking-tight text-gray-800">Administración Global</h1><p className="mt-1 text-sm text-gray-500">Gestiona tus sucursales y los parámetros del sistema.</p></header>
                <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                    <nav aria-label="Administración Global" className="flex overflow-x-auto border-b border-gray-100 px-4 sm:px-6">{tabs.map(({ id, ruta, label, icon: Icon }) => <Link key={id} href={route(ruta)} aria-current={tab === id ? 'page' : undefined} className={`inline-flex shrink-0 items-center gap-2 border-b-2 px-4 py-5 text-sm font-semibold transition ${tab === id ? 'border-teal-600 text-teal-600' : 'border-transparent text-gray-400 hover:text-gray-600'}`}><Icon size={18} aria-hidden="true" />{label}</Link>)}</nav>
                    {tab === 'sucursales' && <div className="p-5 sm:p-6">
                        <div className="mb-6 flex flex-wrap items-center justify-between gap-4"><div><h2 className="text-lg font-semibold text-gray-800">Sucursales</h2><p className="mt-1 text-sm text-gray-400">{sucursales.length} sucursales registradas</p></div><button type="button" onClick={() => abrir('crear')} className={greenButton}><Plus size={18} aria-hidden="true" />Nueva Sucursal</button></div>
                        <div className="overflow-x-auto rounded-lg border border-gray-100"><table className="w-full min-w-[800px] text-left text-sm"><thead className="bg-gray-50 text-xs text-gray-500"><tr>{['Nombre', 'Dirección', 'Teléfono', 'Usuarios', 'Estado', 'Acciones'].map((label) => <th key={label} scope="col" className="px-4 py-4 font-semibold">{label}</th>)}</tr></thead>
                            <tbody className="divide-y divide-gray-100">{sucursales.map((sucursal) => <tr key={sucursal.id} className="hover:bg-gray-50/60"><td className="px-4 py-5 font-semibold text-gray-700">{sucursal.nombre}</td><td className="px-4 py-5 text-gray-500">{sucursal.direccion || '—'}</td><td className="px-4 py-5 text-gray-500">{sucursal.telefono || '—'}</td><td className="px-4 py-5 text-gray-500">{sucursal.users_count}</td><td className="px-4 py-5"><span className={`rounded-full px-2.5 py-1 text-xs font-medium ${sucursal.activa ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}>{sucursal.activa ? 'Activa' : 'Inactiva'}</span></td><td className="px-4 py-5"><div className="flex gap-2"><button type="button" onClick={() => abrir('editar', sucursal)} className="inline-flex items-center gap-1.5 rounded-lg bg-blue-50 px-3 py-2 text-xs font-medium text-blue-600 hover:bg-blue-100"><Pencil size={15} aria-hidden="true" />Editar</button><button type="button" onClick={() => abrir('estado', sucursal)} className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-medium ${sucursal.activa ? 'bg-rose-50 text-rose-600 hover:bg-rose-100' : 'bg-emerald-50 text-emerald-600 hover:bg-emerald-100'}`}><Power size={15} aria-hidden="true" />{sucursal.activa ? 'Desactivar' : 'Activar'}</button></div></td></tr>)}</tbody>
                        </table></div>
                        {!sucursales.length && <p className="p-10 text-center text-sm text-gray-400">Aún no hay sucursales. Crea la primera.</p>}
                    </div>}
                    {tab === 'parametros' && <div className="p-5 sm:p-6">
                        <h2 className="text-lg font-semibold text-gray-800">Parámetros del Sistema</h2><p className="mt-1 text-sm text-gray-400">Configuración compartida por todas las sucursales.</p>
                        <form onSubmit={guardarParametros} className="mt-6 max-w-3xl"><div className="grid gap-6 sm:grid-cols-2">
                            <label className="text-sm font-medium text-gray-600 sm:col-span-2">Nombre de la empresa<Input required {...campoParametro('empresa')} className={inputClass} /><Error mensaje={parametrosForm.errors.empresa} /></label>
                            <label className="text-sm font-medium text-gray-600">Moneda<Input readOnly value={parametros.moneda} className={`${inputClass} bg-gray-50`} /></label>
                            <label className="text-sm font-medium text-gray-600">Margen de ganancia sugerido (%)<Input required type="number" min="0" step="0.01" {...campoParametro('margen')} className={inputClass} /><span className="mt-1 block text-xs font-normal text-gray-400">Se usa para sugerir el precio de venta al ingresar inventario.</span><Error mensaje={parametrosForm.errors.margen} /></label>
                            <label className="text-sm font-medium text-gray-600">Umbral de stock bajo<Input required type="number" min="1" step="1" {...campoParametro('stock_bajo')} className={inputClass} /><Error mensaje={parametrosForm.errors.stock_bajo} /></label>
                            <label className="text-sm font-medium text-gray-600">Umbral de stock crítico<Input required type="number" min="0" step="1" {...campoParametro('stock_critico')} className={inputClass} /><span className="mt-1 block text-xs font-normal text-gray-400">Se aplica a productos que no tienen un stock mínimo propio.</span><Error mensaje={parametrosForm.errors.stock_critico} /></label>
                        </div><button type="submit" disabled={parametrosForm.processing} className="mt-7 inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-60"><Save size={17} aria-hidden="true" />Guardar cambios</button></form>
                    </div>}
                </section>
            </div>
            <Modal show={Boolean(modal)} onClose={cerrar} maxWidth="lg"><div className="max-h-[85dvh] overflow-y-auto p-6"><div className="mb-5 flex justify-between gap-3"><DialogTitle className="text-xl font-bold text-gray-800">{modal?.tipo === 'crear' ? 'Nueva Sucursal' : modal?.tipo === 'editar' ? 'Editar Sucursal' : modal?.sucursal.activa ? 'Desactivar Sucursal' : 'Activar Sucursal'}</DialogTitle><button type="button" onClick={cerrar} aria-label="Cerrar ventana" className="rounded p-1 text-gray-400 hover:bg-gray-100"><X size={20} /></button></div>
                {modal?.tipo === 'estado'
                    ? <div><p className="text-sm text-gray-600">¿{modal.sucursal.activa ? 'Desactivar' : 'Activar'} <strong>{modal.sucursal.nombre}</strong>?{modal.sucursal.activa && ' Dejará de aparecer en los selectores de sucursal. Sus ventas e inventario se conservan.'}</p><div className="mt-6 flex justify-end gap-3"><button type="button" onClick={cerrar} className="rounded-lg border px-4 py-2 text-sm">Cancelar</button><button type="button" onClick={cambiarEstado} className={`rounded-lg px-4 py-2 text-sm text-white ${modal.sucursal.activa ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'}`}>Confirmar</button></div></div>
                    : <form onSubmit={guardarSucursal} className="space-y-5">{[{ name: 'nombre', label: 'Nombre *', required: true }, { name: 'direccion', label: 'Dirección' }, { name: 'telefono', label: 'Teléfono', type: 'tel' }].map(({ name, label, type, required }) => <label key={name} className="block text-sm font-medium text-gray-600">{label}<Input required={required} isFocused={name === 'nombre'} type={type || 'text'} name={name} value={sucursalForm.data[name]} onChange={(event) => sucursalForm.setData(name, event.target.value)} className={inputClass} /><Error mensaje={sucursalForm.errors[name]} /></label>)}<div className="flex justify-end gap-3 pt-2"><button type="button" onClick={cerrar} className="rounded-lg border px-4 py-2 text-sm">Cancelar</button><button type="submit" disabled={sucursalForm.processing} className={greenButton}>Guardar sucursal</button></div></form>}
            </div></Modal>
        </AuthenticatedLayout>
    );
}
