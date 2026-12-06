import {
    LayoutDashboard, ShoppingCart, ScanBarcode, Pencil, CreditCard, ReceiptText, History, Filter, Ban, Printer,
    Store, Wallet, Calculator, Scale, Boxes, PackagePlus, ImagePlus, Tags, Layers, Send, Inbox, Truck,
    Users, KeyRound, UserCheck, Building2, Settings, BarChart3, Trophy, ShieldCheck, Search, UserCog, Lock,
    TrendingUp, AlertTriangle, Eye, CalendarClock, Lightbulb,
} from 'lucide-react';

/*
 * Ayuda contextual: qué explica el botón de ayuda en cada pantalla (por nombre de ruta).
 * Cada módulo tiene un color, un resumen y pasos; "consejo" es opcional.
 */
export const ayudaPorRuta = {
    dashboard: {
        titulo: 'Inicio',
        icono: LayoutDashboard,
        color: '#0d9488',
        resumen: 'Tu resumen del día de un vistazo: cuánto se vendió, quién vendió más y qué productos hay que reponer.',
        pasos: [
            { icono: TrendingUp, titulo: 'Indicadores del día', texto: 'Las tarjetas de arriba muestran lo vendido hoy en cada sucursal y el total del mes. Las ventas anuladas no se cuentan.' },
            { icono: BarChart3, titulo: 'Gráfico de 7 días', texto: 'Compara las ventas diarias de la última semana. Pasa el mouse sobre una barra para ver el monto exacto.' },
            { icono: Trophy, titulo: 'Ranking de vendedores', texto: 'Quién vendió más hoy, con su sucursal y cantidad de ventas.' },
            { icono: AlertTriangle, titulo: 'Stock crítico', texto: 'Productos con pocas unidades vigentes. Repónlos desde Inventario o pídelos a otra sucursal en Operaciones → Solicitudes.' },
        ],
    },
    'ventas.pos': {
        titulo: 'Punto de venta (POS)',
        icono: ShoppingCart,
        color: '#059669',
        resumen: 'Aquí se cobra al cliente en el mostrador. Cada venta descuenta el stock y queda registrada en el historial y en la caja.',
        pasos: [
            { icono: ScanBarcode, titulo: 'Busca o escanea', texto: 'Escribe el nombre, principio activo o código. Con lector de código de barras, escanea y presiona Enter: el producto entra directo al carrito.' },
            { icono: ShoppingCart, titulo: 'Arma el carrito', texto: 'Toca una tarjeta para agregarla. Usa + y − para la cantidad. Nunca te deja pasar del stock disponible.' },
            { icono: Pencil, titulo: 'Descuentos', texto: 'Con “Editar” cambias la cantidad o pones un descuento por unidad, en Bs o en %. Si el lote ya tiene descuento, se aplica solo.' },
            { icono: CreditCard, titulo: 'Cliente y pago', texto: 'El cliente y el CI/NIT son opcionales (por defecto “Público en General”). Elige efectivo, tarjeta o QR; en efectivo te calcula el cambio.' },
            { icono: ReceiptText, titulo: 'Cobrar', texto: 'Al cobrar se vende primero el lote que vence antes. Luego aparece “Ver comprobante” para imprimirlo.' },
        ],
        consejo: 'Las tarjetas con borde rojo “Vence pronto” tienen un lote que vence en menos de 90 días: conviene ofrecerlas primero.',
    },
    'ventas.historial': {
        titulo: 'Historial de ventas',
        icono: History,
        color: '#0284c7',
        resumen: 'Todas las ventas registradas en la sucursal, para consultarlas, reimprimirlas o anularlas.',
        pasos: [
            { icono: Filter, titulo: 'Filtra', texto: 'Busca por código, cliente o CI y filtra por fechas, vendedor, tipo de pago o estado. Presiona “Filtrar” para aplicar.' },
            { icono: Eye, titulo: 'Ver detalle', texto: 'Abre el comprobante con los productos, lotes, descuentos y total de la venta.' },
            { icono: Ban, titulo: 'Anular', texto: 'Si tienes permiso, puedes anular una venta indicando el motivo. Las unidades vuelven al inventario y deja de contar en caja y reportes.' },
        ],
        consejo: 'Los cajeros solo ven sus propias ventas; los administradores ven las de toda la sucursal.',
    },
    'ventas.show': {
        titulo: 'Detalle de venta',
        icono: ReceiptText,
        color: '#0284c7',
        resumen: 'El comprobante completo de una venta: quién la hizo, a quién, cómo pagó y qué productos y lotes salieron.',
        pasos: [
            { icono: ReceiptText, titulo: 'Revisa los datos', texto: 'Arriba están el código, la fecha, el usuario y el método de pago. Abajo, cada producto con su lote y vencimiento.' },
            { icono: Printer, titulo: 'Imprime o guarda en PDF', texto: '“Imprimir / PDF” abre el diálogo de impresión; elige tu impresora o “Guardar como PDF”.' },
            { icono: Ban, titulo: 'Anular', texto: 'Si el cliente devolvió todo, anula la venta con su motivo. Queda registrado quién y cuándo la anuló.' },
        ],
    },
    'ventas.sucursales': {
        titulo: 'Ventas por sucursal',
        icono: Store,
        color: '#7c3aed',
        resumen: 'Compara cuánto vende cada sucursal: total, número de ventas y ticket promedio.',
        pasos: [
            { icono: CalendarClock, titulo: 'Elige el período', texto: 'Hoy, esta semana, este mes, este año o todo el historial.' },
            { icono: Trophy, titulo: 'Lee el ranking', texto: 'Las sucursales se ordenan de mayor a menor venta. Solo cuentan las ventas completadas.' },
        ],
    },
    'caja.corte': {
        titulo: 'Corte de caja',
        icono: Wallet,
        color: '#d97706',
        resumen: 'Al terminar tu turno, cuadra el dinero de la caja contra lo que vendiste en el sistema.',
        pasos: [
            { icono: CalendarClock, titulo: 'Tu turno', texto: 'El turno empieza al inicio del día o en tu último corte de hoy. El resumen muestra tus ventas por efectivo, tarjeta y QR.' },
            { icono: Wallet, titulo: 'Caja inicial', texto: 'Escribe con cuánto dinero empezaste (el cambio que había en la caja).' },
            { icono: Calculator, titulo: 'Efectivo contado', texto: 'Cuenta los billetes y monedas que hay ahora y escribe el total.' },
            { icono: Scale, titulo: 'Sobrante o faltante', texto: 'El sistema compara lo contado con lo esperado (caja inicial + ventas en efectivo). Verde: cuadra; rojo: falta dinero.' },
        ],
        consejo: 'Las ventas anuladas no suman en el corte. Anota en observaciones cualquier diferencia que sepas explicar.',
    },
    'inventario.index': {
        titulo: 'Inventario',
        icono: Boxes,
        color: '#0f766e',
        resumen: 'Todos los productos de la sucursal con su precio, stock y lotes.',
        pasos: [
            { icono: Search, titulo: 'Busca', texto: 'Por nombre, código de barras o principio activo. Si eres superadmin, cambia de sucursal arriba a la derecha.' },
            { icono: AlertTriangle, titulo: 'Estado del stock', texto: 'CRÍTICO, BAJO o NORMAL según el stock mínimo del producto o los umbrales de Configuración.' },
            { icono: Layers, titulo: 'Ver lotes', texto: 'El ojo muestra cada lote con su vencimiento, precio de compra y cantidad. Desde ahí puedes ajustar un lote o darlo de baja (con motivo).' },
            { icono: ImagePlus, titulo: 'Editar producto', texto: 'Cambia nombre, código, laboratorio o la imagen del producto. Estos datos se ven igual en todas las sucursales.' },
            { icono: Tags, titulo: 'Precio de venta', texto: 'El lápiz cambia el precio de venta y el stock mínimo solo en esta sucursal.' },
        ],
    },
    'inventario.agregar': {
        titulo: 'Agregar producto',
        icono: PackagePlus,
        color: '#0f766e',
        resumen: 'Registra la mercadería que llega: un producto nuevo o un lote nuevo de uno que ya existe.',
        pasos: [
            { icono: Search, titulo: '¿Ya existe?', texto: 'Búscalo arriba. Si aparece, selecciónalo y solo llenas el lote. Si no, completa los datos y se creará nuevo.' },
            { icono: ImagePlus, titulo: 'Imagen', texto: 'Sube una foto del producto (JPG, PNG o WEBP, máx. 4 MB). Se verá en el POS y en el inventario.' },
            { icono: Layers, titulo: 'Lote y cantidad', texto: 'Escribe el número de lote, la fecha de vencimiento y cuántas unidades ingresan.' },
            { icono: Tags, titulo: 'Precios', texto: 'Precio de compra al laboratorio y precio de venta al cliente. Te sugerimos un precio según el margen configurado.' },
        ],
        consejo: 'Si ingresas el mismo lote otra vez con el mismo vencimiento y precio, las unidades se suman a ese lote.',
    },
    'operaciones.solicitudes': {
        titulo: 'Solicitudes',
        icono: Send,
        color: '#2563eb',
        resumen: '¿Te falta un producto? Pídeselo a otra sucursal que lo tenga.',
        pasos: [
            { icono: Send, titulo: 'Pide un producto', texto: 'Elige el producto, la sucursal y la cantidad, y envía la solicitud.' },
            { icono: Inbox, titulo: 'Responde pedidos', texto: 'Aquí también ves lo que otras sucursales te piden. Apruébalo si puedes enviarlo o recházalo.' },
            { icono: History, titulo: 'Seguimiento', texto: 'Revisa el estado de tus solicitudes: pendiente, aprobada, rechazada o cancelada.' },
        ],
        consejo: 'Una solicitud aprobada pasa a Transferencias para enviarse.',
    },
    'operaciones.transferencias': {
        titulo: 'Transferencias',
        icono: Truck,
        color: '#2563eb',
        resumen: 'El envío físico de productos entre sucursales, con control de lo que sale y lo que llega.',
        pasos: [
            { icono: Truck, titulo: 'Enviar', texto: 'Las solicitudes aprobadas aparecen “por enviar”. Al enviarlas, el stock sale de tu sucursal.' },
            { icono: Inbox, titulo: 'Recibir', texto: 'Cuando llegue la mercadería, cuenta lo que llegó y presiona “Confirmar llegada”. Recién ahí entra a tu inventario.' },
            { icono: History, titulo: 'Historial', texto: 'Consulta las transferencias enviadas y recibidas con sus observaciones.' },
        ],
    },
    'admin.usuarios.index': {
        titulo: 'Usuarios',
        icono: Users,
        color: '#9333ea',
        resumen: 'Quién puede entrar al sistema, con qué rol y en qué sucursal trabaja.',
        pasos: [
            { icono: UserCog, titulo: 'Crear usuario', texto: 'Nombre, usuario para iniciar sesión, contraseña, rol y sucursal. Todos menos el superadmin necesitan una sucursal.' },
            { icono: KeyRound, titulo: 'Resetear clave', texto: 'Genera una contraseña temporal que aparece arriba de la página. Entrégala y pide que la cambien en “Mi perfil”.' },
            { icono: UserCheck, titulo: 'Activar o desactivar', texto: 'Un usuario desactivado no puede entrar, pero su historial de ventas se conserva.' },
        ],
    },
    'admin.sucursales': {
        titulo: 'Sucursales',
        icono: Building2,
        color: '#9333ea',
        resumen: 'Las farmacias de la cadena. Cada una tiene su propio inventario, precios, caja y usuarios.',
        pasos: [
            { icono: Building2, titulo: 'Crear o editar', texto: 'Nombre, dirección y teléfono de la sucursal.' },
            { icono: Ban, titulo: 'Desactivar', texto: 'Una sucursal inactiva deja de aparecer en los selectores. Sus ventas e inventario no se borran.' },
        ],
    },
    'admin.configuracion': {
        titulo: 'Configuración',
        icono: Settings,
        color: '#9333ea',
        resumen: 'Parámetros que usan todas las sucursales.',
        pasos: [
            { icono: Tags, titulo: 'Margen sugerido', texto: 'Porcentaje de ganancia que se usa para sugerir el precio de venta al ingresar inventario.' },
            { icono: AlertTriangle, titulo: 'Umbrales de stock', texto: 'Stock crítico y stock bajo para los productos que no tienen un mínimo propio. Definen las alertas del inicio y del inventario.' },
        ],
    },
    'reportes.ventas': {
        titulo: 'Reporte de ventas',
        icono: BarChart3,
        color: '#4f46e5',
        resumen: 'Total vendido, transacciones y ticket promedio por sucursal en el período que elijas.',
        pasos: [
            { icono: CalendarClock, titulo: 'Elige las fechas', texto: 'Por defecto muestra el mes actual. Cambia “Desde” y “Hasta” y presiona Filtrar.' },
            { icono: Printer, titulo: 'Exporta', texto: '“Exportar a PDF” abre la impresión solo con el reporte.' },
        ],
        consejo: 'Solo se cuentan ventas completadas; las anuladas no suman.',
    },
    'reportes.ranking': {
        titulo: 'Ranking de vendedores',
        icono: Trophy,
        color: '#4f46e5',
        resumen: 'Quién vendió más en el período, con su total y número de ventas.',
        pasos: [
            { icono: Filter, titulo: 'Filtra', texto: 'Elige el período y, si ves varias sucursales, una en particular.' },
            { icono: Trophy, titulo: 'Compara', texto: 'El primero de la lista lleva el trofeo. Útil para metas y comisiones.' },
        ],
    },
    'reportes.auditoria': {
        titulo: 'Auditoría',
        icono: ShieldCheck,
        color: '#475569',
        resumen: 'El registro de todo lo que pasa en el sistema: quién hizo qué, cuándo y desde dónde. No se puede editar ni borrar.',
        pasos: [
            { icono: Search, titulo: 'Busca', texto: 'Filtra por texto, usuario, sucursal o fechas.' },
            { icono: Eye, titulo: 'Antes y después', texto: 'En los cambios puedes ver el valor anterior y el nuevo, por ejemplo un precio o un ajuste de lote.' },
        ],
    },
    'profile.edit': {
        titulo: 'Mi perfil',
        icono: UserCog,
        color: '#0d9488',
        resumen: 'Tus datos personales y tu contraseña.',
        pasos: [
            { icono: UserCog, titulo: 'Tus datos', texto: 'Actualiza tu nombre y, si quieres, tu email.' },
            { icono: Lock, titulo: 'Contraseña', texto: 'Si te dieron una clave temporal, cámbiala aquí por una que solo tú conozcas.' },
        ],
    },
};

export const ayudaGeneral = {
    titulo: 'Ayuda',
    icono: Lightbulb,
    color: '#0d9488',
    resumen: 'Usa el menú de la izquierda para moverte entre los módulos. En cada pantalla, este botón te explica qué puedes hacer ahí.',
    pasos: [
        { icono: LayoutDashboard, titulo: 'El menú', texto: 'Solo ves los módulos que tu rol tiene permitidos. Alt + M lo oculta o lo muestra.' },
    ],
};

/* Módulos del menú, para la pestaña "Todos los módulos" (mismos permisos que el menú lateral). */
export const modulos = [
    { ruta: 'dashboard', permiso: null },
    { ruta: 'ventas.pos', permiso: 'usar_pos' },
    { ruta: 'ventas.historial', permiso: 'ver_ventas_propias' },
    { ruta: 'ventas.sucursales', soloSuperadmin: true },
    { ruta: 'caja.corte', permiso: 'hacer_corte_caja' },
    { ruta: 'inventario.index', permiso: 'ver_inventario' },
    { ruta: 'inventario.agregar', permiso: 'crear_productos' },
    { ruta: 'operaciones.solicitudes', permiso: 'crear_solicitudes' },
    { ruta: 'operaciones.transferencias', permiso: 'recibir_transferencias' },
    { ruta: 'admin.usuarios.index', permiso: 'ver_usuarios' },
    { ruta: 'admin.sucursales', soloSuperadmin: true },
    { ruta: 'admin.configuracion', soloSuperadmin: true },
    { ruta: 'reportes.ventas', permiso: 'ver_reportes_sucursal' },
    { ruta: 'reportes.ranking', permiso: 'ver_reportes_sucursal' },
    { ruta: 'reportes.auditoria', soloSuperadmin: true },
];
