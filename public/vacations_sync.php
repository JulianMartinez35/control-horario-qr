<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/vacations.php';

start_app_session();
$user = current_user();

if ($user === null) {
    header('Location: login.php');
    exit;
}

if ($user['role'] !== 'admin') {
    http_response_code(403);
    exit('No tenés permiso para acceder a esta página.');
}

$error = null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            $pdo = database_connection();

            if ($action === 'sync') {
                $message = vacations_sync($pdo, true);
                if ($message === null) {
                    $_SESSION['flash_success'] = 'Vacaciones sincronizadas correctamente.';
                    header('Location: vacations_sync.php');
                    exit;
                }
                $error = $message;
            } elseif ($action === 'import') {
                $file = $_FILES['vacations_file'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                    throw new DomainException('Elegí el archivo JSON descargado del sistema de vacaciones.');
                }
                if ((int) $file['size'] > 2 * 1024 * 1024) {
                    throw new DomainException('El archivo es demasiado grande (máximo 2 MB).');
                }
                $decoded = json_decode((string) file_get_contents((string) $file['tmp_name']), true);
                $requests = is_array($decoded) && isset($decoded['requests']) && is_array($decoded['requests'])
                    ? $decoded['requests']
                    : null;
                if ($requests === null) {
                    throw new DomainException('El archivo no es válido. Tiene que ser el JSON que genera el sistema de vacaciones.');
                }
                $count = vacations_import($pdo, array_values($requests));
                vacations_save_state($pdo, date('Y-m-d H:i:s'), $count, null);
                $_SESSION['flash_success'] = 'Archivo importado: ' . $count . ' vacaciones aprobadas.';
                header('Location: vacations_sync.php');
                exit;
            } else {
                throw new DomainException('Acción no válida.');
            }
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
            $error = 'No se pudo completar la operación. ¿Ya ejecutaste la migración 003 en la base?';
        }
    }
}

$state = null;
$employees = [];
$unmatched = [];
$upcoming = [];
try {
    $pdo = database_connection();
    $state = vacations_state($pdo);
    $employees = $pdo->query('SELECT id, full_name, legajo, active FROM employees ORDER BY active DESC, full_name')->fetchAll();
    $unmatched = $pdo->query(
        'SELECT v.legajo, COUNT(*) AS total
         FROM employee_vacations v
         LEFT JOIN employees e ON e.legajo = v.legajo
         WHERE e.id IS NULL
         GROUP BY v.legajo
         ORDER BY v.legajo'
    )->fetchAll();
    $upcoming = $pdo->query(
        'SELECT v.legajo, v.start_date, v.end_date, e.full_name
         FROM employee_vacations v
         LEFT JOIN employees e ON e.legajo = v.legajo
         WHERE v.end_date >= CURDATE()
         ORDER BY v.start_date, v.legajo
         LIMIT 60'
    )->fetchAll();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $error = $error ?? 'No se pudo leer la información. ¿Ya ejecutaste la migración 003 en la base?';
}

$withoutLegajo = array_filter($employees, static fn (array $row): bool => (int) $row['active'] === 1 && ($row['legajo'] === null || $row['legajo'] === ''));

function vacations_format_date(?string $value): string
{
    return $value === null || $value === '' ? '—' : (new DateTimeImmutable($value))->format('d/m/Y');
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Vacaciones y legajos | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="index.php">Volver al inicio</a> · <a href="employees.php">Empleados</a></p>
        <h1>Vacaciones y legajos</h1>
        <p class="page-subtitle">Las vacaciones aprobadas se traen del sistema de gestión de vacaciones y se relacionan con cada empleado por su número de legajo.</p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <section>
            <h2>Estado de la sincronización</h2>
            <div class="summary-grid">
                <div class="summary-card">Conexión <strong><?= vacations_api_configured() ? 'Configurada' : 'Sin configurar' ?></strong></div>
                <div class="summary-card">Última sincronización <strong><?= $state === null || $state['synced_at'] === null ? 'Nunca' : escape_html((new DateTimeImmutable((string) $state['synced_at']))->format('d/m/Y H:i')) ?></strong></div>
                <div class="summary-card">Vacaciones aprobadas <strong><?= $state === null || $state['last_count'] === null ? '—' : (int) $state['last_count'] ?></strong></div>
            </div>
            <?php if ($state !== null && $state['last_error'] !== null): ?>
                <p role="alert">Último intento fallido (<?= escape_html((new DateTimeImmutable((string) $state['attempted_at']))->format('d/m/Y H:i')) ?>): <?= escape_html((string) $state['last_error']) ?></p>
            <?php endif; ?>
            <form method="post" action="vacations_sync.php">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="sync">
                <button type="submit">Sincronizar ahora</button>
                <small>Además se actualiza sola, como máximo cada <?= VACATIONS_REFRESH_MINUTES ?> minutos, cuando se abre un reporte.</small>
            </form>
        </section>

        <section>
            <h2>Importación manual (plan B)</h2>
            <p>Si la sincronización automática falla, abrí en el navegador el enlace de descarga del sistema de vacaciones (<code>https://gestionvacaciones.gt.tc/api_fichaje.php?download=1&token=integracion-fichaje-vacaciones-2026</code>) y subí acá el archivo que se descarga.</p>
            <form method="post" action="vacations_sync.php" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="action" value="import">
                <p><input type="file" name="vacations_file" accept=".json,application/json" required></p>
                <button type="submit">Importar archivo</button>
            </form>
        </section>

        <section>
            <h2>Revisión de legajos</h2>
            <?php if ($withoutLegajo === []): ?>
                <p>Todos los empleados activos tienen legajo.</p>
            <?php else: ?>
                <p role="alert">Estos empleados activos no tienen legajo, por lo que no se les pueden aplicar vacaciones. Cargalo en <a href="employees.php">Empleados</a>:</p>
                <ul>
                    <?php foreach ($withoutLegajo as $row): ?>
                        <li><?= escape_html((string) $row['full_name']) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($unmatched !== []): ?>
                <p role="alert">Hay vacaciones aprobadas con legajos que no coinciden con ningún empleado del fichaje (revisá que estén escritos igual, con los mismos ceros):</p>
                <ul>
                    <?php foreach ($unmatched as $row): ?>
                        <li>Legajo <strong><?= escape_html((string) $row['legajo']) ?></strong> (<?= (int) $row['total'] ?> <?= (int) $row['total'] === 1 ? 'solicitud' : 'solicitudes' ?>)</li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section>
            <h2>Próximas vacaciones</h2>
            <?php if ($upcoming === []): ?>
                <p>No hay vacaciones aprobadas desde hoy en adelante.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Empleado</th><th>Legajo</th><th>Desde</th><th>Hasta</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($upcoming as $row): ?>
                                <tr>
                                    <td><?= $row['full_name'] === null ? '<em>Sin empleado con ese legajo</em>' : escape_html((string) $row['full_name']) ?></td>
                                    <td><?= escape_html((string) $row['legajo']) ?></td>
                                    <td><?= escape_html(vacations_format_date((string) $row['start_date'])) ?></td>
                                    <td><?= escape_html(vacations_format_date((string) $row['end_date'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
