# Sistema de Control Horario QR

Aplicación independiente para el control horario de una sola sede.

## Requisitos

- PHP 8.1 o superior (ByetHost anuncia PHP 8.3 en el plan gratuito).
- MySQL compatible con PDO.
- Servidor web con la carpeta pública configurada como raíz del sitio

## Estructura

- `app/`: lógica de la aplicación.
- `config/`: configuración de conexión.
- `public/`: único directorio expuesto por el servidor web.
- `schema.sql`: creación inicial de la base de datos y horarios acordados.

## Base de datos local

1. Crear la base ejecutando `schema.sql` en MySQL.
2. Copiar `.env.example` a `.env` y completar los datos de conexión.
3. Configurar el servidor web para servir `public/`.

### Actualizar una instalación existente

Ejecutar también `migrations/002_employee_pay_day.sql` (agrega el día de cobro de cada empleado, usado en el dashboard de horas extra). Antes de usar la edición de horarios, ejecutar `migrations/001_employee_schedule_history.sql` en la base `control_horario_qr`. La migración conserva el horario actual de cada empleado como punto de partida del historial.

Administración puede dar de alta empleados y asignarles un horario. Los empleados pueden guardar una entrada y una salida por día; el tiempo se calcula como el intervalo completo entre ambas, sin descontar pausas. La cuenta individual autentica a cada empleado.

## Publicar en ByetHost

1. Crear el sitio y una base de datos MySQL desde VistaPanel. ByetHost anuncia PHP 8.3 y MySQL 8 en el plan gratuito; el proyecto requiere PHP 8.1+ y PDO MySQL.
2. Abrir la carpeta web indicada por VistaPanel (normalmente `htdocs`) y subir el contenido de esta carpeta del proyecto. Se puede crear allí `sistema-control-horario-qr/` para publicarlo en una subruta.
3. Mantener `.htaccess` y las carpetas `app`, `config`, `migrations` y `public` en la misma carpeta raíz. Las reglas sirven las páginas de `public` y bloquean el acceso web al código interno y los archivos de configuración. El servidor debe aceptar reglas Apache compatibles con `mod_rewrite`.
4. Crear `.env` en esa carpeta a partir de `.env.example` y completar `DB_HOST`, `DB_NAME`, `DB_USER` y `DB_PASSWORD` con los datos exactos que muestre VistaPanel. Usar el hostname de MySQL del panel, no asumir `localhost`. `DB_PORT` puede permanecer en `3306`. No subir el `.env` local ni publicar sus valores.
5. Desde phpMyAdmin abierto en VistaPanel, seleccionar la base creada e importar `schema.byethost.sql`. Para una instalación existente, no volver a importar el esquema completo; aplicar `migrations/001_employee_schedule_history.sql` solo si aún no está aplicada.
6. Activar o esperar el SSL del dominio/subdominio y abrir el sitio mediante `https://`. `.htaccess` redirige HTTP a HTTPS. La geolocalización requiere HTTPS y permiso del navegador.

### Crear el primer administrador

1. En el `.env` del servidor, completá `ADMIN_SETUP_KEY` con una clave temporal larga, distinta de la contraseña de vPanel.
2. Abrí `https://TU-DOMINIO/setup_admin.php`, ingresá esa clave y elegí el usuario y una contraseña de al menos 12 caracteres.
3. Al terminar, quitá `ADMIN_SETUP_KEY` del `.env` del servidor. La página queda cerrada automáticamente al existir un administrador.
4. Para volver a iniciar sesión, abrí `https://TU-DOMINIO/login.php` y elegí el tipo de acceso “Administración”.

Al abrir la gestión de empleados, si la tabla `schedules` está vacía, el sistema carga automáticamente los tres horarios iniciales para poder dar de alta empleados sin ejecutar consultas manuales.

### Actualizar una instalación existente sin perder datos

- Conservá la base de datos y su `.env` del servidor. Reemplazá los archivos de la aplicación sin borrar la base ni importar de nuevo el esquema.
- Si la aplicación muestra un error de configuración, verificá que las cuatro variables requeridas estén completas y copiadas literalmente desde VistaPanel. La configuración falla de forma explícita si faltan, en vez de intentar conectarse a `127.0.0.1`.
- Si los valores son correctos pero MySQL rechaza la conexión, verificá en VistaPanel el host, usuario, contraseña y base asociados. La conexión real no puede confirmarse hasta que esos datos existan en la cuenta.

El fichaje normal valida en el servidor que el punto informado por el dispositivo esté a no más de 50 metros de Páez 3234 y que la precisión reportada no supere 50 metros. Las coordenadas se reciben únicamente durante el envío del fichaje y no se guardan en las tablas de asistencia. La ubicación del navegador depende del dispositivo y no es un mecanismo infalible contra una ubicación falsificada.

## Reglas acordadas hasta ahora

- Horario general: 07:00–16:00.
- Diseño: 08:00–16:00.
- Una empleada: horario flexible, 6 horas previstas por día laborable, en los mismos días que el resto.
- Fichaje simple de entrada y salida; las pausas se definirán más adelante.
- Las ausencias requieren certificado médico o explicación y aprobación administrativa.
- Las diferencias de la jornada flexible se acumulan como balance de horas.
