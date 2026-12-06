import { Link } from '@inertiajs/react';

/* Paginación de un paginador de Laravel ({ links, from, to, total }). */
export default function Paginacion({ paginador, etiqueta = 'registros', preserveState = false }) {
    if (!paginador) return null;
    const { links = [], from, to, total } = paginador;

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-3 text-xs text-gray-500">
            <p>Mostrando {from ?? 0}-{to ?? 0} de {total} {etiqueta}</p>
            {links.length > 3 && (
                <nav aria-label={`Paginación de ${etiqueta}`} className="flex flex-wrap">
                    {links.map((link, index) => {
                        const label = link.label.replace('&laquo; Previous', '‹').replace('Next &raquo;', '›').replace('&laquo;', '‹').replace('&raquo;', '›');
                        const clase = `min-w-8 border border-gray-200 px-2.5 py-1.5 text-center ${index === 0 ? 'rounded-l' : ''} ${index === links.length - 1 ? 'rounded-r' : ''} ${link.active ? 'border-blue-600 bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'}`;
                        return link.url
                            ? <Link key={index} href={link.url} preserveScroll preserveState={preserveState} aria-current={link.active ? 'page' : undefined} className={clase}>{label}</Link>
                            : <span key={index} className={`${clase} cursor-default opacity-50`}>{label}</span>;
                    })}
                </nav>
            )}
        </div>
    );
}
