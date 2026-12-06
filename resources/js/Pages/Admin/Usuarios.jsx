import { useEffect, useRef, useState } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { DialogTitle } from '@headlessui/react';
import { Plus, Search, Pencil, KeyRound, Trash2, X, UserCheck, Users } from 'lucide-react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import Paginacion from '@/Components/Paginacion';

const badges = {
    superadmin: 'bg-purple-50 text-purple-700 ring-purple-100',
    admin_sucursal: 'bg-blue-50 text-blue-700 ring-blue-100',
    cajero: 'bg-gray-100 text-gray-600 ring-gray-200',
};
const emptyForm = { nombre: '', username: '', email: '', password: '', role_id: '', sucursal_id: '' };
const inputClass = 'mt-2 block w-full rounded-lg border-gray-200 text-sm text-gray-700 focus:border-teal-500 focus:ring-teal-500 disabled:bg-gray-100 disabled:text-gray-400';
const greenButton = 'inline-flex items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60';
const fechaHora = (iso) => (iso ? new Date(iso).toLocaleString('es-BO', { timeZone: 'America/La_Paz', hour12: false }) : 'Sin acceso todavía');

function Error({ mensaje }) {
    return mensaje ? <span role="alert" className="mt-1 block text-xs font-normal text-rose-600">{mensaje}</span> : null;
}

export default function Usuarios({ usuarios, roles, sucursales, filters, puede }) {
    const { auth } = usePage().props;
    const [filtros, setFiltros] = useState({ search: filters.search ?? '', sucursal_id: filters.sucursal_id ?? '', role_id: filters.role_id ?? '' });
    const [modal, setModal] = useState(null);
    const form = useForm(emptyForm);
    const primeraCarga = useRef(true);
    const esSuperadmin = auth?.user?.es_superadmin;
    const rolSuperadmin = roles.find((rol) => rol.nombre === 'superadmin');
    const eligioSuperadmin = rolSuperadmin && String(form.data.role_id) === String(rolSuperadmin.id);

    useEffect(() => {
        if (primeraCarga.current) { primeraCarga.current = false; return; }
        const timer = setTimeout(() => router.get(route('admin.usuarios.index'), Object.fromEntries(Object.entries(filtros).filter(([, valor]) => valor !== '')), { preserveState: true, replace: true }), 300);
        return () => clearTimeout(timer);
    }, [filtros]);

    const abrir = (tipo, user = null) => {
        form.clearErrors();
        form.setData(user ? { nombre: user.nombre, username: user.username, email: user.email ?? '', password: '', role_id: String(user.role_id ?? ''), sucursal_id: String(user.sucursal_id ?? '') } : { ...emptyForm, role_id: String(roles.find((rol) => rol.nombre === 'cajero')?.id ?? '') });
        setModal({ tipo, user });
    };
    const cerrar = () => setModal(null);
    const opciones = { preserveScroll: true, onSuccess: cerrar };
    const guardar = (event) => {
        event.preventDefault();
        form.transform((datos) => ({ ...datos, sucursal_id: eligioSuperadmin ? null : datos.sucursal_id || null }));
        if (modal.tipo === 'editar') form.put(route('admin.usuarios.update', modal.user.id), opciones);
        else form.post(route('admin.usuarios.store'), opciones);
    };
    const cambiarEstado = () => {
        if (modal.user.activo) router.delete(route('admin.usuarios.destroy', modal.user.id), opciones);
        else router.post(route('admin.usuarios.activate', modal.user.id), {}, opciones);
    };
    const resetear = () => router.post(route('admin.usuarios.reset-password', modal.user.id), {}, opciones);
    const actualizar = (event) => form.setData(event.target.name, event.target.value);

    return (
        <AuthenticatedLayout>
            <Head title="Gestión de Usuarios" />
            <div className="mx-auto max-w-screen-2xl space-y-6">
                <header className="flex flex-wrap items-center justify-between gap-4"><div><h1 className="text-2xl font-bold tracking-tight text-gray-800">Gestión de Usuarios</h1><p className="mt-1 text-sm text-gray-500">Administra quién entra al sistema y en qué sucursal trabaja.</p></div>{puede.crear && <button type="button" onClick={() => abrir('crear')} className={greenButton}><Plus size={19} aria-hidden="true" />Nuevo Usuario</button>}</header>
                <section aria-label="Listado de usuarios" className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                    <div className="grid gap-4 border-b border-gray-100 p-5 md:grid-cols-[minmax(0,2fr)_minmax(160px,1fr)_minmax(160px,1fr)]">
                        <div className="relative"><label htmlFor="user-search" className="sr-only">Buscar por nombre o usuario</label><Search size={19} aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" /><input id="user-search" type="search" value={filtros.search} onChange={(event) => setFiltros((actual) => ({ ...actual, search: event.target.value }))} placeholder="Buscar por nombre o usuario..." className="w-full rounded-lg border-gray-200 py-2.5 pl-10 text-sm focus:border-teal-500 focus:ring-teal-500" /></div>
                        {esSuperadmin ? <select aria-label="Filtrar por sucursal" value={filtros.sucursal_id} onChange={(event) => setFiltros((actual) => ({ ...actual, sucursal_id: event.target.value }))} className="rounded-lg border-gray-200 text-sm text-gray-600 focus:border-teal-500 focus:ring-teal-500"><option value="">Todas las sucursales</option>{sucursales.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}</select> : <span />}
                        <select aria-label="Filtrar por rol" value={filtros.role_id} onChange={(event) => setFiltros((actual) => ({ ...actual, role_id: event.target.value }))} className="rounded-lg border-gray-200 text-sm text-gray-600 focus:border-teal-500 focus:ring-teal-500"><option value="">Todos los roles</option>{roles.map((rol) => <option key={rol.id} value={rol.id}>{rol.etiqueta}</option>)}</select>
                    </div>
                    <div className="overflow-x-auto"><table className="w-full min-w-[1050px] text-left text-sm"><thead className="border-b border-gray-100 bg-gray-50 text-xs text-gray-500"><tr>{['Nombre', 'Usuario', 'Rol', 'Sucursal', 'Estado', 'Último acceso', 'Acciones'].map((heading) => <th key={heading} scope="col" className="px-5 py-4 font-semibold">{heading}</th>)}</tr></thead>
                        <tbody className="divide-y divide-gray-100">{usuarios.data.map((user) => <tr key={user.id} className="hover:bg-gray-50/60">
                            <td className="px-5 py-5 font-semibold text-gray-700">{user.nombre}</td>
                            <td className="px-5 py-5 text-gray-500">{user.username}</td>
                            <td className="px-5 py-5"><span className={`rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset ${badges[user.rol] ?? badges.cajero}`}>{user.rol_etiqueta ?? '—'}</span></td>
                            <td className="px-5 py-5 text-gray-500">{user.sucursal || 'Global'}</td>
                            <td className="px-5 py-5"><span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium ${user.activo ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}><span className={`h-1.5 w-1.5 rounded-full ${user.activo ? 'bg-emerald-500' : 'bg-gray-400'}`} />{user.activo ? 'Activo' : 'Inactivo'}</span></td>
                            <td className="whitespace-nowrap px-5 py-5 text-xs text-gray-500">{fechaHora(user.ultimo_acceso)}</td>
                            <td className="px-5 py-5"><div className="flex items-center gap-2">
                                {puede.editar && <button type="button" onClick={() => abrir('editar', user)} aria-label={`Editar a ${user.nombre}`} title="Editar" className="rounded-lg bg-blue-50 p-2 text-blue-600 hover:bg-blue-100"><Pencil size={17} aria-hidden="true" /></button>}
                                {puede.editar && <button type="button" onClick={() => abrir('reset', user)} aria-label={`Resetear clave de ${user.nombre}`} title="Resetear clave" className="rounded-lg bg-amber-50 p-2 text-amber-600 hover:bg-amber-100"><KeyRound size={17} aria-hidden="true" /></button>}
                                {puede.desactivar && user.id !== auth?.user?.id && <button type="button" onClick={() => abrir('estado', user)} aria-label={`${user.activo ? 'Desactivar' : 'Activar'} a ${user.nombre}`} title={user.activo ? 'Desactivar' : 'Activar'} className={`rounded-lg p-2 ${user.activo ? 'bg-rose-50 text-rose-600 hover:bg-rose-100' : 'bg-emerald-50 text-emerald-600 hover:bg-emerald-100'}`}>{user.activo ? <Trash2 size={17} aria-hidden="true" /> : <UserCheck size={17} aria-hidden="true" />}</button>}
                            </div></td>
                        </tr>)}
                        {!usuarios.data.length && <tr><td colSpan={7} className="px-5 py-16 text-center text-gray-400"><Users size={30} className="mx-auto mb-3" aria-hidden="true" />No hay usuarios que coincidan con los filtros.</td></tr>}</tbody>
                    </table></div>
                    <div className="px-5 pb-4"><Paginacion paginador={usuarios} etiqueta="usuarios" /></div>
                </section>
            </div>
            <Modal show={Boolean(modal)} onClose={cerrar} maxWidth={modal?.tipo === 'estado' || modal?.tipo === 'reset' ? 'md' : '2xl'}>
                <div className="max-h-[85dvh] overflow-y-auto p-6 sm:p-8"><div className="mb-6 flex items-center justify-between gap-3"><DialogTitle className="text-xl font-bold text-gray-800">{{ crear: 'Nuevo Usuario', editar: 'Editar Usuario', reset: 'Resetear Clave', estado: modal?.user?.activo ? 'Desactivar Usuario' : 'Activar Usuario' }[modal?.tipo]}</DialogTitle><button type="button" onClick={cerrar} aria-label="Cerrar ventana" className="rounded p-1 text-gray-400 hover:bg-gray-100"><X size={21} /></button></div>
                    {modal?.tipo === 'estado' && <div><p className="text-sm leading-relaxed text-gray-600">¿{modal.user.activo ? 'Desactivar' : 'Activar'} a <strong>{modal.user.nombre}</strong>?{modal.user.activo && ' No podrá iniciar sesión; su historial de ventas se conserva.'}</p><div className="mt-6 flex justify-end gap-3"><button type="button" onClick={cerrar} className="rounded-lg border px-4 py-2 text-sm text-gray-600">Cancelar</button><button type="button" onClick={cambiarEstado} className={`rounded-lg px-4 py-2 text-sm font-semibold text-white ${modal.user.activo ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'}`}>{modal.user.activo ? 'Desactivar' : 'Activar'}</button></div></div>}
                    {modal?.tipo === 'reset' && <div><p className="text-sm leading-relaxed text-gray-600">Se generará una contraseña temporal para <strong>{modal.user.nombre}</strong> y se mostrará arriba de la página. Entrégasela y pídele que la cambie desde su perfil.</p><div className="mt-6 flex justify-end gap-3"><button type="button" onClick={cerrar} className="rounded-lg border px-4 py-2 text-sm text-gray-600">Cancelar</button><button type="button" onClick={resetear} className="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">Generar clave</button></div></div>}
                    {(modal?.tipo === 'crear' || modal?.tipo === 'editar') && <form onSubmit={guardar}>
                        <div className="grid gap-5 sm:grid-cols-2">
                            <label className="text-sm font-medium text-gray-600">Nombre completo<input autoFocus required name="nombre" value={form.data.nombre} onChange={actualizar} autoComplete="name" className={inputClass} /><Error mensaje={form.errors.nombre} /></label>
                            <label className="text-sm font-medium text-gray-600">Nombre de usuario<input required name="username" value={form.data.username} onChange={actualizar} autoComplete="off" pattern="[a-zA-Z0-9_.\-]+" title="Usa letras, números, puntos, guiones o guiones bajos." className={inputClass} /><Error mensaje={form.errors.username} /></label>
                            <label className="text-sm font-medium text-gray-600 sm:col-span-2">Email <span className="font-normal text-gray-400">(opcional)</span><input name="email" type="email" value={form.data.email} onChange={actualizar} autoComplete="email" className={inputClass} /><Error mensaje={form.errors.email} /></label>
                        </div>
                        <label className="mt-5 block text-sm font-medium text-gray-600">Contraseña<input required={modal.tipo === 'crear'} type="password" name="password" minLength={6} value={form.data.password} onChange={actualizar} autoComplete="new-password" className={inputClass} /><span className="mt-1 block text-xs font-normal text-gray-400">{modal.tipo === 'editar' ? 'Deja vacío para mantener la clave actual. ' : ''}Mínimo 6 caracteres.</span><Error mensaje={form.errors.password} /></label>
                        <div className="mt-5 grid gap-5 sm:grid-cols-2">
                            <label className="text-sm font-medium text-gray-600">Rol<select required name="role_id" value={form.data.role_id} onChange={actualizar} className={inputClass}>{roles.map((rol) => <option key={rol.id} value={rol.id}>{rol.etiqueta}</option>)}</select><Error mensaje={form.errors.role_id} /></label>
                            {esSuperadmin && <label className="text-sm font-medium text-gray-600">Sucursal<select required={!eligioSuperadmin} disabled={eligioSuperadmin} name="sucursal_id" value={eligioSuperadmin ? '' : form.data.sucursal_id} onChange={actualizar} className={inputClass}><option value="">{eligioSuperadmin ? 'Global · Todas las sucursales' : 'Seleccionar sucursal'}</option>{sucursales.map((sucursal) => <option key={sucursal.id} value={sucursal.id}>{sucursal.nombre}</option>)}</select><Error mensaje={form.errors.sucursal_id} /></label>}
                        </div>
                        <div className="mt-7 flex justify-end gap-3"><button type="button" onClick={cerrar} className="rounded-lg border border-gray-200 px-4 py-2.5 text-sm text-gray-600 hover:bg-gray-50">Cancelar</button><button type="submit" disabled={form.processing} className={greenButton}>Guardar usuario</button></div>
                    </form>}
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
