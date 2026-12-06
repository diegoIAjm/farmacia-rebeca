import { PackageOpen } from 'lucide-react';

/* Imagen del producto o, si no tiene, un ícono genérico del mismo tamaño. */
export default function ProductoImagen({ src, alt = '', className = 'h-24 w-24' }) {
    if (src) return <img src={src} alt={alt} loading="lazy" className={`${className} rounded-md object-contain`} />;

    return <span className={`${className} flex items-center justify-center rounded-md bg-amber-50 text-amber-600`}><PackageOpen aria-hidden="true" strokeWidth={1.15} className="h-3/4 w-3/4" /></span>;
}
