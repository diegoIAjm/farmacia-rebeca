import { useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import Sidebar from './Sidebar';
import AyudaFlotante from '@/Components/Ayuda/AyudaFlotante';

function Icon({ path }) {
    return <svg aria-hidden="true" className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path strokeLinecap="round" strokeLinejoin="round" d={path} /></svg>;
}

export default function AuthenticatedLayout({ header, children, contentClassName = 'p-4 lg:p-6' }) {
    const { auth, flash } = usePage().props;
    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [shortcutsOpen, setShortcutsOpen] = useState(false);
    const [fullscreen, setFullscreen] = useState(false);
    const [fullscreenError, setFullscreenError] = useState('');
    const [flashDialog, setFlashDialog] = useState({ open: false, type: 'success', message: '' });

    const toggleSidebar = () => {
        if (window.matchMedia('(min-width: 1024px)').matches) setCollapsed((value) => !value);
        else setSidebarOpen((value) => !value);
    };

    useEffect(() => {
        const onFullscreen = () => setFullscreen(Boolean(document.fullscreenElement));
        const onKeyDown = (event) => {
            if (event.altKey && event.code === 'KeyM') {
                event.preventDefault();
                toggleSidebar();
            }
        };
        document.addEventListener('fullscreenchange', onFullscreen);
        window.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('fullscreenchange', onFullscreen);
            window.removeEventListener('keydown', onKeyDown);
        };
    }, []);

    useEffect(() => {
        if (flash?.success || flash?.error) {
            setFlashDialog({
                open: true,
                type: flash?.success ? 'success' : 'error',
                message: flash?.success || flash?.error,
            });
        }
    }, [flash?.success, flash?.error]);

    const toggleFullscreen = async () => {
        try {
            setFullscreenError('');
            if (document.fullscreenElement) await document.exitFullscreen();
            else if (document.documentElement.requestFullscreen) await document.documentElement.requestFullscreen();
            else setFullscreenError('Este navegador no permite activar la pantalla completa.');
        } catch {
            setFullscreenError('No se pudo activar la pantalla completa.');
        }
    };
    const buttonClass = 'rounded-lg p-2.5 text-gray-500 transition hover:bg-teal-50 hover:text-teal-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600';

    return (
        <div className="flex h-dvh min-h-0 overflow-hidden bg-[#f5f6f8] text-gray-700">
            <Sidebar open={sidebarOpen} onClose={() => setSidebarOpen(false)} collapsed={collapsed} />
            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex h-16 shrink-0 items-center justify-between border-b border-gray-100 bg-white px-4 lg:px-6">
                    <div>
                        <button type="button" aria-label="Alternar menú lateral" aria-expanded={sidebarOpen} onClick={toggleSidebar} className={`${buttonClass} lg:hidden`}><Icon path="M4 6h16M4 12h16M4 18h16" /></button>
                        <button type="button" aria-label="Alternar menú lateral" aria-expanded={!collapsed} aria-controls="desktop-sidebar" onClick={toggleSidebar} className={`${buttonClass} hidden lg:block`}><Icon path="M4 6h16M4 12h16M4 18h16" /></button>
                    </div>
                    <div className="flex items-center gap-2 sm:gap-4">
                        <button type="button" aria-label="Ver atajos de teclado" title="Atajos de teclado" onClick={() => setShortcutsOpen(true)} className={buttonClass}><Icon path="M3 5h18v14H3zM6 9h.01M10 9h.01M14 9h.01M18 9h.01M6 12h.01M10 12h.01M14 12h.01M18 12h.01M8 15h8" /></button>
                        <Link href={route('profile.edit')} aria-label={`Perfil de ${auth?.user?.nombre || 'Administradora'}`} title={auth?.user?.nombre || 'Administradora'} className={buttonClass}><Icon path="M20 21v-2a7 7 0 00-14 0v2M16 7a4 4 0 11-8 0 4 4 0 018 0z" /></Link>
                        <button type="button" aria-label={fullscreen ? 'Salir de pantalla completa' : 'Pantalla completa'} aria-pressed={fullscreen} onClick={toggleFullscreen} className={buttonClass}><Icon path="M8 3H3v5M16 3h5v5M21 16v5h-5M3 16v5h5" /></button>
                    </div>
                </header>
                <main className={`min-h-0 flex-1 overflow-y-auto ${contentClassName}`}>
                    {header && <div className="mb-6 text-lg font-semibold text-gray-700">{header}</div>}
                    {flash?.success && <div role="status" className="mb-4 rounded-lg border border-teal-100 bg-teal-50 px-4 py-3 text-sm text-teal-700">{flash.success}</div>}
                    {flash?.error && <div role="alert" className="mb-4 rounded-lg border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-700">{flash.error}</div>}
                    {fullscreenError && <p role="status" className="mb-4 text-sm text-gray-600">{fullscreenError}</p>}
                    {children}
                    {/* Espacio para que el botón flotante de ayuda no tape lo último de la página. */}
                    <div aria-hidden="true" className="h-20" />
                </main>
            </div>
            <AyudaFlotante />
            <Dialog open={shortcutsOpen} onClose={setShortcutsOpen} className="relative z-[60]">
                <div className="fixed inset-0 bg-slate-900/30" aria-hidden="true" />
                <div className="fixed inset-0 flex items-center justify-center p-4">
                    <DialogPanel className="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl">
                        <DialogTitle className="text-lg font-semibold">Atajos de teclado</DialogTitle>
                        <p className="mt-4 text-sm text-gray-600"><kbd className="rounded border px-2 py-1">Alt + M</kbd> Alternar menú lateral</p>
                        <p className="mt-4 text-sm text-gray-600"><kbd className="rounded border px-2 py-1">Esc</kbd> Cerrar ventanas</p>
                        <p className="mt-4 text-sm text-gray-600"><kbd className="rounded border px-2 py-1">← →</kbd> Pasos de la ayuda</p>
                        <button type="button" onClick={() => setShortcutsOpen(false)} className="mt-6 rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">Cerrar</button>
                    </DialogPanel>
                </div>
            </Dialog>
            <Dialog open={flashDialog.open} onClose={() => setFlashDialog((actual) => ({ ...actual, open: false }))} className="relative z-[70]">
                <div className="fixed inset-0 bg-slate-900/30" aria-hidden="true" />
                <div className="fixed inset-0 flex items-center justify-center p-4">
                    <DialogPanel className="w-full max-w-md rounded-2xl bg-white p-6 text-center shadow-xl">
                        <div className={`mx-auto flex h-14 w-14 items-center justify-center rounded-full ${flashDialog.type === 'success' ? 'bg-emerald-100 text-emerald-600' : 'bg-red-100 text-red-600'}`}>
                            {flashDialog.type === 'success' ? <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="h-7 w-7" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 3" /></svg> : <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="h-7 w-7" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M12 9v4m0 4h.01M5.07 19h13.86A2.07 2.07 0 0021 16.93V7.07A2.07 2.07 0 0018.93 5H5.07A2.07 2.07 0 003 7.07v9.86A2.07 2.07 0 005.07 19z" /></svg>}
                        </div>
                        <DialogTitle className="mt-4 text-xl font-semibold text-gray-800">{flashDialog.type === 'success' ? '¡Registro realizado con éxito!' : 'Ha ocurrido un problema'}</DialogTitle>
                        <p className="mt-2 text-sm text-gray-600">{flashDialog.message}</p>
                        <button type="button" onClick={() => setFlashDialog((actual) => ({ ...actual, open: false }))} className={`mt-6 rounded-lg px-4 py-2 text-sm font-medium text-white transition ${flashDialog.type === 'success' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-red-600 hover:bg-red-700'}`}>Aceptar</button>
                    </DialogPanel>
                </div>
            </Dialog>
        </div>
    );
}
