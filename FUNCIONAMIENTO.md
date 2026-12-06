# Funcionamiento del sistema Farmacias Rebeca

## 1. Propósito y estado actual

Este repositorio contiene una aplicación web para administrar una farmacia con varias sucursales. La interfaz está construida con React e Inertia.js, y el servidor con Laravel. Incluye pantallas para ventas, inventario, caja, operaciones entre sucursales, administración y reportes.

**Importante:** el código tiene dos niveles de avance distintos:

- La autenticación, el perfil y varios endpoints de administración de usuarios guardan cambios en la base de datos.
- La mayoría de las pantallas operativas presentan datos de ejemplo y solo modifican el estado del navegador. Recargar la página descarta esos cambios; no se registra una venta, movimiento de stock, corte de caja, solicitud ni transferencia real.
- Existen migraciones para las entidades operativas, pero no se encontraron modelos, controladores ni servicios de aplicación para conectarlas a las pantallas.

Por lo tanto, el sistema debe considerarse una **base funcional/prototipo**, no un sistema de farmacia listo para registrar operaciones reales.

## 2. Componentes y recorrido de una solicitud

```text
Navegador
  └── React (resources/js) + Inertia
        └── rutas web de Laravel (routes/web.php, routes/auth.php)
              ├── autenticación, perfil y usuarios
              └── páginas operativas (varias aún con datos locales de demostración)
                    └── base de datos configurada en Laravel
```

- **Servidor:** Laravel y PHP 8.3 o superior, según `composer.json`.
- **Interfaz:** React, Inertia.js y Vite, según `package.json`.
- **Base de datos:** la conexión se configura en Laravel mediante `.env`; el proyecto incluye una base SQLite local.
- **Páginas:** `resources/js/Pages`.
- **Diseño autenticado y menú:** `resources/js/Layouts`.
- **Rutas:** `routes/web.php` y `routes/auth.php`.
- **Esquema de datos y datos iniciales:** `database/migrations` y `database/seeders`.

Las páginas protegidas pasan por el middleware `auth`. El middleware de Inertia comparte con la interfaz el usuario actual, su rol, la sucursal, sus permisos y los mensajes flash.

## 3. Acceso, perfiles y permisos

### Inicio de sesión

La raíz `/` redirige al panel si ya existe una sesión; en caso contrario, lleva al inicio de sesión. El formulario autentica con **nombre de usuario y contraseña**, no con correo. Solo permite entrar a usuarios activos. Los intentos fallidos están limitados para evitar intentos repetidos.

Las rutas de autenticación incluyen registro, inicio/cierre de sesión, recuperación de contraseña, verificación de correo y confirmación/cambio de contraseña. El registro público está habilitado en las rutas; debe evaluarse si se desea mantenerlo para el despliegue.

### Roles definidos por los datos iniciales

| Rol | Alcance previsto |
|---|---|
| `superadmin` | Acceso global a sucursales y permisos del sistema. |
| `admin_sucursal` | Administración y operación de su propia sucursal, según los permisos asignados. |
| `cajero` | Consulta de inventario, uso del POS, consulta de ventas propias y corte de caja. |

Los roles y permisos se relacionan mediante `role_permission`. El seeder asigna permisos de usuarios, productos, inventario, ventas, caja, solicitudes, transferencias, reportes, auditoría y configuración. Un usuario inactivo no tiene permisos; el superadministrador activo pasa la comprobación de permisos sin depender de la lista asignada a su rol.

El menú lateral oculta opciones según el rol y los permisos. **Ocultar una opción no reemplaza la autorización del servidor:** en el estado actual, las rutas de usuarios aplican middleware de permisos, mientras que muchas rutas operativas solo exigen inicio de sesión.

## 4. Módulos de la interfaz

| Módulo | Pantalla / ruta | Funcionamiento visible y persistencia actual |
|---|---|---|
| Inicio | `/dashboard` | Para superadmin muestra indicadores, gráfico de ventas, ranking y alertas de stock con datos de ejemplo. Para otros roles muestra bienvenida, sucursal y rol. |
| Ventas / POS | `/ventas/pos` | Catálogo, carrito, cantidades y descuentos; el cobro actualiza el stock solamente en memoria y avisa que la venta es simulada. |
| Ventas / historial | `/ventas/historial` | Lista ventas de ejemplo, permite filtrar y abrir el detalle. Las acciones afectan solo la lista local. |
| Caja | `/caja/corte` | Calcula efectivo esperado, total de ventas y sobrante/faltante a partir de importes de ejemplo. El botón confirma una simulación y no guarda un corte. |
| Inventario | `/inventario` | Busca productos de ejemplo, muestra stock y permite desplegar detalles. Las ediciones/eliminaciones se simulan en el navegador. |
| Inventario / agregar | `/inventario/agregar` | Busca en un catálogo de ejemplo y valida un formulario de producto/lote; el guardado no envía datos al servidor. |
| Solicitudes | `/operaciones/solicitudes` | Muestra solicitudes locales de demostración. La tabla de solicitudes propias está vacía; editar, aprobar o eliminar no persiste. |
| Transferencias | `/operaciones/transferencias` | Permite simular el paso de una solicitud aprobada a transferencia y filtrar fechas. No mueve existencias en la base de datos. |
| Administración / usuarios | `/admin/usuarios` | Hay endpoints de servidor para listar, crear, editar, desactivar y restablecer contraseña. Sin embargo, la página React usa usuarios de ejemplo y sus formularios actuales no llaman a esos endpoints. |
| Administración / sucursales | `/admin/sucursales` | Pantalla compartida con configuración; cambios en sucursales solo se mantienen en el estado del navegador. |
| Administración / configuración | `/admin/configuracion` | Parámetros y sucursales de ejemplo; el guardado confirma una simulación, no actualiza la base de datos. |
| Reportes | `/reportes/ventas`, `/reportes/ranking`, `/reportes/auditoria` | La interfaz ofrece tablas, filtros y resúmenes; los datos mostrados son de ejemplo y no se consultan desde las tablas reales. |
| Perfil | `/profile` | Permite actualizar la información del usuario y contraseña mediante las rutas de perfil de Laravel; también ofrece eliminación de cuenta. |

El diseño de las pantallas operativas refleja flujos esperados, pero no debe interpretarse como evidencia de que esos flujos ya estén conectados a datos reales.

## 5. Gestión de usuarios: flujo actualmente conectado

La sección de usuarios es la excepción más avanzada de administración:

1. El servidor comprueba `ver_usuarios` para entrar al grupo de rutas.
2. `UserController` carga roles y sucursales activas, pagina los usuarios y acepta búsqueda por nombre o usuario.
3. Los administradores que no son superadmin solo consultan usuarios de su sucursal.
4. Crear, editar y restablecer contraseña requieren `crear_usuarios` o `editar_usuarios`; la desactivación requiere `eliminar_usuarios`.
5. Las solicitudes validan nombre, usuario único, correo opcional, contraseña y rol. Para usuarios no superadmin, el servidor fija la sucursal al ámbito del usuario actual.
6. Desactivar un usuario cambia `activo` a falso; no es una eliminación física.

Aunque esas rutas y reglas existen, la pantalla `Admin/Usuarios` usa una colección local. Para utilizar la gestión persistente, hay que conectar sus acciones y props de Inertia con las rutas nombradas `admin.usuarios.*`.

## 6. Datos preparados en la base de datos

Las migraciones definen estas entidades de negocio:

- **Sucursales:** nombre, dirección, teléfono y estado activo.
- **Roles, permisos y `role_permission`:** control de acceso basado en roles.
- **Usuarios:** nombre, usuario, correo opcional, contraseña, rol, sucursal y estado activo.
- **Productos:** código de barras, nombre, principio activo, laboratorio, forma, presentación, precio y estado.
- **Lotes/stock:** producto, sucursal, lote, vencimiento, costo, cantidad y descuento.
- **Ventas y detalle de venta:** sucursal, usuario, cliente, método de pago, importes, estado, productos, lotes y cantidades.
- **Solicitudes y transferencias:** sucursales de origen/destino, producto, lote, cantidad, estado y usuarios participantes.
- **Cortes de caja:** importes por método de pago, caja inicial, efectivo contado, diferencia y observaciones.
- **Auditoría:** usuario, sucursal, acción, entidad, valores anteriores/nuevos e IP.
- **Configuración:** valores identificados por clave.

Que una tabla exista no significa que el módulo ya la esté usando. En el código revisado, las clases de modelo presentes son `User`, `Role`, `Permission` y `Sucursal`; las rutas de negocio para ventas, productos, lotes, solicitudes, transferencias, cortes y reportes aún no implementan operaciones persistentes.

## 7. Flujo de negocio esperado y brecha actual

El modelo de datos apunta a este proceso:

1. Crear sucursales, usuarios y permisos.
2. Registrar productos y lotes con cantidad y vencimiento por sucursal.
3. Consultar existencias y vender productos desde el POS.
4. Descontar los lotes vendidos y guardar venta y detalle.
5. Registrar el corte de caja contra los pagos recibidos.
6. Solicitar existencias a otra sucursal, aprobar la solicitud y ejecutar el traslado.
7. Consultar reportes y registrar eventos relevantes en auditoría.

Actualmente, los pasos 2 a 7 están representados principalmente por interfaz y esquema. Antes de operar con información real, deben agregarse las acciones del servidor, validaciones de negocio, transacciones de base de datos, permisos por ruta, control de lotes/vencimientos y pruebas de los flujos completos.

## 8. Preparación y ejecución local

Requisitos indicados por el proyecto: PHP 8.3+, Composer, Node.js/npm y una base de datos configurada.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
npm install
npm run build
php artisan serve
```

Configura primero `.env` con la conexión de base de datos y, si se utilizan, los parámetros de correo. `php artisan db:seed` carga sucursales, roles, permisos y usuarios de demostración. Los seeders actuales están pensados para inicializar una base vacía, no para ejecutarse repetidamente sobre una base ya poblada. Las credenciales de los seeders son solo para desarrollo: deben reemplazarse y nunca reutilizarse en producción.

Durante desarrollo, en lugar de `npm run build`, se puede ejecutar `npm run dev` en otra terminal para que Vite sirva los recursos.

## 9. Pruebas existentes

El proyecto usa PHPUnit. Para ejecutar las pruebas de la gestión de usuarios:

```bash
php artisan test --compact tests/Feature/Admin/UserManagementTest.php
```

La suite también contiene pruebas de autenticación, perfil, restablecimiento de contraseña y verificación de correo. Las pruebas existentes no sustituyen pruebas end-to-end de los módulos operativos, que todavía no están conectados a persistencia.

## 10. Referencias del código

- [Rutas web](./routes/web.php) y [rutas de autenticación](./routes/auth.php).
- [Modelo de usuario y comprobación de permisos](./app/Models/User.php).
- [Middleware de permisos](./app/Http/Middleware/EnsureUserHasPermission.php) y [middleware de superadmin](./app/Http/Middleware/EnsureIsSuperadmin.php).
- [Controlador de usuarios](./app/Http/Controllers/Admin/UserController.php) y [validaciones de administración](./app/Http/Requests/Admin).
- [Pantallas React](./resources/js/Pages) y [menú lateral](./resources/js/Layouts/Sidebar.jsx).
- [Migraciones](./database/migrations) y [seeders](./database/seeders).
