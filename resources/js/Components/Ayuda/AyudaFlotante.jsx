import { useEffect, useMemo, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { Dialog, DialogPanel, DialogTitle, Transition, TransitionChild } from '@headlessui/react';
import { CircleHelp, X, ChevronLeft, ChevronRight, Lightbulb, Compass, LayoutGrid, ArrowRight } from 'lucide-react';
import { ayudaGeneral, ayudaPorRuta, modulos } from './contenidoAyuda';
import './AyudaFlotante.css';

const CLAVE_VISTA = 'farmacia-ayuda-vista';

const leerVista = () => { try { return localStorage.getItem(CLAVE_VISTA) === '1'; } catch { return true; } };
const marcarVista = () => { try { localStorage.setItem(CLAVE_VISTA, '1'); } catch { /* sin almacenamiento: no pasa nada */ } };
const esRutaActual = (nombre) => { try { return route().current(nombre); } catch { return false; } };

/* Botón de ayuda flotante: explica la pantalla actual con un recorrido animado paso a paso. */
export default function AyudaFlotante() {
    const { props: { auth }, url } = usePage();
    const rutaActual = useMemo(() => Object.keys(ayudaPorRuta).find(esRutaActual) ?? null, [url]);
    const [abierto, setAbierto] = useState(false);
    const [pestana, setPestana] = useState('pantalla');
    const [rutaMostrada, setRutaMostrada] = useState(rutaActual);
    const [paso, setPaso] = useState(0);
    const [direccion, setDireccion] = useState('adelante');
    const [yaVista, setYaVista] = useState(leerVista);

    const ayuda = ayudaPorRuta[rutaMostrada] ?? ayudaGeneral;
    const total = ayuda.pasos.length;
    const pasoActual = ayuda.pasos[paso];
    const IconoModulo = ayuda.icono;
    const IconoPaso = pasoActual.icono;
    const esUltimo = paso === total - 1;

    const permisos = auth?.permisos ?? [];
    const esSuperadmin = auth?.user?.es_superadmin ?? false;
    const modulosVisibles = modulos.filter((modulo) => (modulo.soloSuperadmin ? esSuperadmin : !modulo.permiso || esSuperadmin || permisos.includes(modulo.permiso)));

    const abrir = () => {
        setRutaMostrada(rutaActual);
        setPestana('pantalla');
        setPaso(0);
        setDireccion('adelante');
        setAbierto(true);
        if (!yaVista) { marcarVista(); setYaVista(true); }
    };
    const irAPaso = (destino) => {
        if (destino < 0 || destino >= total || destino === paso) return;
        setDireccion(destino > paso ? 'adelante' : 'atras');
        setPaso(destino);
    };
    const verModulo = (ruta) => {
        setRutaMostrada(ruta);
        setPaso(0);
        setDireccion('adelante');
        setPestana('pantalla');
    };

    useEffect(() => {
        if (!abierto || pestana !== 'pantalla') return undefined;
        const alPresionar = (event) => {
            if (event.key === 'ArrowRight') irAPaso(paso + 1);
            if (event.key === 'ArrowLeft') irAPaso(paso - 1);
        };
        window.addEventListener('keydown', alPresionar);
        return () => window.removeEventListener('keydown', alPresionar);
    }, [abierto, pestana, paso, total]);

    const pestanaClase = (id) => `flex flex-1 items-center justify-center gap-1.5 rounded-lg py-2 text-xs font-semibold transition ${pestana === id ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500 hover:text-gray-700'}`;

    return (
        <div className="ayuda-flotante">
            <div className="fixed bottom-5 right-5 z-40 flex flex-row-reverse items-center gap-3">
                <button type="button" onClick={abrir} aria-label="Abrir ayuda de esta pantalla" className={`ayuda-boton relative flex h-14 w-14 items-center justify-center rounded-full bg-gradient-to-br from-teal-500 to-emerald-600 text-white transition hover:scale-105 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-teal-600 ${yaVista ? '' : 'ayuda-boton-nuevo'}`}>
                    {!yaVista && <span aria-hidden="true" className="absolute inset-0 animate-ping rounded-full bg-teal-400 opacity-40" />}
                    <CircleHelp size={28} strokeWidth={2.2} aria-hidden="true" className="ayuda-boton-icono relative" />
                </button>
                <span aria-hidden="true" className="ayuda-etiqueta hidden rounded-full bg-gray-900/85 px-3 py-1.5 text-xs font-medium text-white shadow-lg sm:block">¿Necesitas ayuda?</span>
            </div>

            <Transition show={abierto}>
                <Dialog onClose={setAbierto} className="relative z-[80]">
                    <TransitionChild enter="ease-out duration-300" enterFrom="opacity-0" enterTo="opacity-100" leave="ease-in duration-200" leaveFrom="opacity-100" leaveTo="opacity-0">
                        <div className="fixed inset-0 bg-slate-900/25 backdrop-blur-[2px]" aria-hidden="true" />
                    </TransitionChild>

                    <TransitionChild enter="ease-out duration-300" enterFrom="opacity-0 translate-y-10 scale-90" enterTo="opacity-100 translate-y-0 scale-100" leave="ease-in duration-200" leaveFrom="opacity-100 translate-y-0 scale-100" leaveTo="opacity-0 translate-y-10 scale-90">
                        <DialogPanel className="fixed inset-x-3 bottom-3 flex max-h-[calc(100dvh-1.5rem)] origin-bottom-right flex-col overflow-hidden rounded-3xl bg-white shadow-2xl ring-1 ring-black/5 sm:inset-x-auto sm:bottom-24 sm:right-5 sm:w-[410px] sm:max-h-[calc(100dvh-8rem)]">
                            <header className="relative shrink-0 overflow-hidden px-6 pb-6 pt-5 text-white" style={{ background: `linear-gradient(135deg, ${ayuda.color}, ${ayuda.color}cc)` }}>
                                <span aria-hidden="true" className="ayuda-burbuja -right-8 -top-10 h-36 w-36" />
                                <span aria-hidden="true" className="ayuda-burbuja -bottom-12 right-16 h-24 w-24" />
                                <button type="button" onClick={() => setAbierto(false)} aria-label="Cerrar ayuda" className="absolute right-3 top-3 rounded-full p-2 text-white/80 transition hover:rotate-90 hover:bg-white/20 hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-white"><X size={20} aria-hidden="true" /></button>
                                <div key={rutaMostrada ?? 'general'} className="ayuda-aparecer relative flex items-center gap-4 pr-8">
                                    <span className="ayuda-cabecera-icono flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-white/20 shadow-inner ring-1 ring-white/30"><IconoModulo size={28} aria-hidden="true" /></span>
                                    <div className="min-w-0">
                                        <p className="text-[11px] font-semibold uppercase tracking-widest text-white/75">{rutaMostrada === rutaActual ? 'Estás en' : 'Módulo'}</p>
                                        <DialogTitle className="truncate text-xl font-bold leading-tight">{ayuda.titulo}</DialogTitle>
                                    </div>
                                </div>
                                <p key={`resumen-${rutaMostrada}`} className="ayuda-aparecer relative mt-3 text-sm leading-relaxed text-white/90">{ayuda.resumen}</p>
                            </header>

                            <div role="tablist" aria-label="Secciones de ayuda" className="relative z-10 mx-5 -mt-4 flex shrink-0 gap-1 rounded-xl bg-gray-100 p-1 shadow-sm ring-4 ring-white">
                                <button type="button" role="tab" aria-selected={pestana === 'pantalla'} onClick={() => setPestana('pantalla')} className={pestanaClase('pantalla')}><Compass size={14} aria-hidden="true" />Paso a paso</button>
                                <button type="button" role="tab" aria-selected={pestana === 'modulos'} onClick={() => setPestana('modulos')} className={pestanaClase('modulos')}><LayoutGrid size={14} aria-hidden="true" />Todos los módulos</button>
                            </div>

                            {pestana === 'pantalla' && <div role="tabpanel" className="flex min-h-0 flex-1 flex-col overflow-y-auto px-6 pb-5 pt-5">
                                <div className="mb-4 h-1.5 overflow-hidden rounded-full bg-gray-100" role="progressbar" aria-valuemin={1} aria-valuemax={total} aria-valuenow={paso + 1} aria-label="Progreso de la ayuda">
                                    <div className="h-full rounded-full transition-all duration-500 ease-out" style={{ width: `${((paso + 1) / total) * 100}%`, backgroundColor: ayuda.color }} />
                                </div>

                                <article key={`${rutaMostrada}-${paso}`} aria-live="polite" className={`${direccion === 'adelante' ? 'ayuda-paso-adelante' : 'ayuda-paso-atras'} rounded-2xl border border-gray-100 bg-gradient-to-b from-gray-50 to-white p-5`}>
                                    <div className="flex items-start gap-4">
                                        <span className="ayuda-paso-icono flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-white shadow-md" style={{ backgroundColor: ayuda.color }}><IconoPaso size={24} aria-hidden="true" /></span>
                                        <div className="min-w-0">
                                            <p className="text-[11px] font-semibold uppercase tracking-wider text-gray-400">Paso {paso + 1} de {total}</p>
                                            <h3 className="mt-0.5 text-base font-bold text-gray-800">{pasoActual.titulo}</h3>
                                        </div>
                                    </div>
                                    <p className="mt-3 text-sm leading-relaxed text-gray-600">{pasoActual.texto}</p>
                                </article>

                                {ayuda.consejo && esUltimo && <p className="ayuda-aparecer mt-4 flex gap-2.5 rounded-xl border border-amber-100 bg-amber-50 p-3 text-xs leading-relaxed text-amber-800"><Lightbulb size={16} className="mt-0.5 shrink-0 text-amber-500" aria-hidden="true" /><span><strong>Consejo:</strong> {ayuda.consejo}</span></p>}

                                <div className="mt-auto flex items-center justify-between gap-3 pt-5">
                                    <button type="button" onClick={() => irAPaso(paso - 1)} disabled={paso === 0} className="inline-flex items-center gap-1 rounded-xl px-3 py-2 text-sm font-medium text-gray-500 transition hover:bg-gray-100 disabled:invisible"><ChevronLeft size={17} aria-hidden="true" />Anterior</button>
                                    <div className="flex items-center gap-1.5">{ayuda.pasos.map((item, indice) => <button key={item.titulo} type="button" onClick={() => irAPaso(indice)} aria-label={`Ir al paso ${indice + 1}: ${item.titulo}`} aria-current={indice === paso ? 'step' : undefined} className="h-2 rounded-full transition-all duration-300" style={{ width: indice === paso ? 22 : 8, backgroundColor: indice === paso ? ayuda.color : '#d1d5db' }} />)}</div>
                                    {esUltimo
                                        ? <button type="button" onClick={() => setAbierto(false)} className="inline-flex items-center gap-1 rounded-xl px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:brightness-110" style={{ backgroundColor: ayuda.color }}>¡Entendido!</button>
                                        : <button type="button" onClick={() => irAPaso(paso + 1)} className="inline-flex items-center gap-1 rounded-xl px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:brightness-110" style={{ backgroundColor: ayuda.color }}>Siguiente<ChevronRight size={17} aria-hidden="true" /></button>}
                                </div>
                                {rutaMostrada && rutaMostrada !== rutaActual && <Link href={route(rutaMostrada)} className="mt-3 inline-flex items-center justify-center gap-1 self-center text-xs font-semibold underline-offset-2 hover:underline" style={{ color: ayuda.color }}>Ir a {ayuda.titulo}<ArrowRight size={14} aria-hidden="true" /></Link>}
                            </div>}

                            {pestana === 'modulos' && <div role="tabpanel" className="min-h-0 flex-1 overflow-y-auto px-5 pb-5 pt-4">
                                <p className="mb-3 px-1 text-xs text-gray-500">Toca un módulo para ver cómo funciona.</p>
                                <ul className="space-y-2">{modulosVisibles.map((modulo, indice) => {
                                    const info = ayudaPorRuta[modulo.ruta];
                                    const Icono = info.icono;
                                    const actual = modulo.ruta === rutaActual;
                                    return <li key={modulo.ruta} className="ayuda-aparecer" style={{ animationDelay: `${indice * 35}ms` }}>
                                        <button type="button" onClick={() => verModulo(modulo.ruta)} className={`group flex w-full items-center gap-3 rounded-2xl border p-3 text-left transition hover:-translate-y-0.5 hover:shadow-md ${actual ? 'border-teal-200 bg-teal-50/60' : 'border-gray-100 bg-white'}`}>
                                            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-white transition group-hover:scale-110" style={{ backgroundColor: info.color }}><Icono size={19} aria-hidden="true" /></span>
                                            <span className="min-w-0 flex-1"><span className="flex items-center gap-2 text-sm font-semibold text-gray-800">{info.titulo}{actual && <span className="rounded-full bg-teal-600 px-2 py-0.5 text-[10px] font-semibold text-white">Aquí estás</span>}</span><span className="mt-0.5 line-clamp-2 block text-xs text-gray-500">{info.resumen}</span></span>
                                            <ChevronRight size={17} className="shrink-0 text-gray-300 transition group-hover:translate-x-0.5 group-hover:text-gray-500" aria-hidden="true" />
                                        </button>
                                    </li>;
                                })}</ul>
                            </div>}
                        </DialogPanel>
                    </TransitionChild>
                </Dialog>
            </Transition>
        </div>
    );
}
