<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';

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

$timezone = new DateTimeZone(date_default_timezone_get());
$today = new DateTimeImmutable('today', $timezone);
$error = null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);

$evidenceLabels = ['explanation' => 'Explicación', 'medical_certificate' => 'Certificado médico'];

function justification_month(mixed $value, DateTimeImmutable $fallback, DateTimeZone $timezone): DateTimeImmutable
{
    if (is_string($value)) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value . '-01', $timezone);
        if ($parsed !== false && $parsed->format('Y-m') === $value) {
            return $parsed;
        }
    }

    return $fallback->modify('first day of this month');
}

$month = justification_month($_POST['month'] ?? $_GET['month'] ?? null, $today, $timezone);
$formEmployeeId = '';
$formDate = $today->format('Y-m-d');
$formType = 'explanation';
$formText = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'save');
    $formEmployeeId = (string) ($_POST['employee_id'] ?? '');
    $formDate = is_string($_POST['absence_date'] ?? null) ? $_POST['absence_date'] : '';
    $formType = (string) ($_POST['evidence_type'] ?? 'explanation');
    $formText = trim((string) ($_POST['explanation'] ?? ''));
    $employeeId = filter_var($formEmployeeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $formDate, $timezone);
    $dateIsValid = $parsedDate !== false && $parsedDate->format('Y-m-d') === $formDate;

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } elseif ($employeeId === false || !$dateIsValid) {
        $error = 'Elegí un empleado y una fecha válidos.';
    } elseif ($action === 'delete') {
        try {
            $delete = database_connection()->prepare('DELETE FROM absences WHERE employee_id = :employee_id AND absence_date = :absence_date');
            $delete->execute(['employee_id' => (int) $employeeId, 'absence_date' => $formDate]);
            $_SESSION['flash_success'] = 'Justificación eliminada.';
            header('Location: justifications.php?month=' . rawurlencode($parsedDate->format('Y-m')));
            exit;
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
            $error = 'No se pudo eliminar la justificación.';
        }
    } elseif (!isset($evidenceLabels[$formType])) {
        $error = 'Elegí el tipo de justificación.';
    } elseif ($formText === '' || mb_strlen($formText) > 300) {
        $error = 'Escribí la justificación (hasta 300 caracteres).';
    } else {
        try {
            $pdo = database_connection();
            $employeeCheck = $pdo->prepare('SELECT id, full_name FROM employees WHERE id = :id');
            $employeeCheck->execute(['id' => (int) $employeeId]);
            $employeeRow = $employeeCheck->fetch();
            if ($employeeRow === false) {
                throw new DomainException('El empleado no existe.');
            }

            // Cargada por administración: queda aprobada y a nombre de quien la registró.
            $save = $pdo->prepare(
                "INSERT INTO absences
                    (employee_id, absence_date, explanation, evidence_type, status, reviewed_by_admin_id, reviewed_at)
                 VALUES (:employee_id, :absence_date, :explanation, :evidence_type, 'approved', :admin_id, :reviewed_at)
                 ON DUPLICATE KEY UPDATE
                    explanation = :explanation_new, evidence_type = :evidence_type_new, status = 'approved',
                    reviewed_by_admin_id = :admin_id_new, reviewed_at = :reviewed_at_new"
            );
            $now = (new DateTimeImmutable('now', $timezone))->format('Y-m-d H:i:s');
            $save->execute([
                'employee_id' => (int) $employeeId,
                'absence_date' => $formDate,
                'explanation' => $formText,
                'evidence_type' => $formType,
                'admin_id' => (int) $user['id'],
                'reviewed_at' => $now,
                'explanation_new' => $formText,
                'evidence_type_new' => $formType,
                'admin_id_new' => (int) $user['id'],
                'reviewed_at_new' => $now,
            ]);

            $_SESSION['flash_success'] = 'Justificación guardada para ' . $employeeRow['full_name'] . ' el ' . $parsedDate->format('d/m/Y') . '.';
            header('Location: justifications.php?month=' . rawurlencode($parsedDate->format('Y-m')));
            exit;
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
            $error = 'No se pudo guardar la justificación. Intentá nuevamente.';
        }
    }
} else {
    // Permite abrir el formulario ya cargado para corregir una justificación existente.
    $presetEmployee = filter_var($_GET['employee_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $presetDate = is_string($_GET['date'] ?? null) ? $_GET['date'] : '';
    $presetParsed = DateTimeImmutable::createFromFormat('!Y-m-d', $presetDate, $timezone);
    if ($presetEmployee !== false && $presetParsed !== false && $presetParsed->format('Y-m-d') === $presetDate) {
        $formEmployeeId = (string) $presetEmployee;
        $formDate = $presetDate;
    }
}

$employees = [];
$items = [];
try {
    $pdo = database_connection();
    $employees = $pdo->query('SELECT id, full_name, active FROM employees ORDER BY active DESC, full_name')->fetchAll();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $formEmployeeId !== '') {
        $existing = $pdo->prepare('SELECT explanation, evidence_type FROM absences WHERE employee_id = :employee_id AND absence_date = :absence_date');
        $existing->execute(['employee_id' => (int) $formEmployeeId, 'absence_date' => $formDate]);
        $existingRow = $existing->fetch();
        if ($existingRow !== false) {
            $formText = (string) $existingRow['explanation'];
            $formType = (string) $existingRow['evidence_type'];
        }
    }

    $list = $pdo->prepare(
        'SELECT a.employee_id, a.absence_date, a.explanation, a.evidence_type, e.full_name
         FROM absences a INNER JOIN employees e ON e.id = a.employee_id
         WHERE a.absence_date BETWEEN :month_start AND :month_end
         ORDER BY a.absence_date DESC, e.full_name'
    );
    $list->execute(['month_start' => $month->format('Y-m-01'), 'month_end' => $month->format('Y-m-t')]);
    $items = $list->fetchAll();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $error = $error ?? 'No se pudo cargar la información. Revisá la conexión con la base de datos.';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Justificaciones | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="attendance.php">Volver a asistencias</a></p>
        <h1>Justificar ausencias y novedades</h1>
        <p class="page-subtitle">Lo que cargues acá aparece en la columna Observación del informe mensual (PDF y planilla). Solo hay una justificación por empleado y día: si cargás otra, reemplaza la anterior.</p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <section>
            <h2>Cargar justificación</h2>
            <form method="post" action="justifications.php">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <input type="hidden" name="month" value="<?= escape_html($month->format('Y-m')) ?>">
                <p>
                    <label for="employee_id">Empleado</label><br>
                    <select id="employee_id" name="employee_id" required>
                        <option value="">Elegí un empleado</option>
                        <?php foreach ($employees as $employee): ?>
                            <option value="<?= (int) $employee['id'] ?>" <?= $formEmployeeId === (string) $employee['id'] ? 'selected' : '' ?>>
                                <?= escape_html($employee['full_name']) ?><?= (int) $employee['active'] === 1 ? '' : ' (inactivo)' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p>
                    <label for="absence_date">Fecha</label><br>
                    <input id="absence_date" name="absence_date" type="date" required value="<?= escape_html($formDate) ?>">
                </p>
                <p>
                    <label for="evidence_type">Tipo</label><br>
                    <select id="evidence_type" name="evidence_type" required>
                        <?php foreach ($evidenceLabels as $value => $label): ?>
                            <option value="<?= escape_html($value) ?>" <?= $formType === $value ? 'selected' : '' ?>><?= escape_html($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p>
                    <label for="explanation">Justificación (se muestra en el PDF)</label><br>
                    <input id="explanation" name="explanation" maxlength="300" required value="<?= escape_html($formText) ?>" placeholder="Ej.: Certificado médico, faltó por enfermedad">
                </p>
                <button type="submit">Guardar justificación</button>
            </form>
        </section>

        <section>
            <h2>Justificaciones de <?= escape_html($month->format('m/Y')) ?></h2>
            <form class="date-filter" method="get" action="justifications.php">
                <p>
                    <label for="month_filter">Mes</label><br>
                    <input id="month_filter" name="month" type="month" value="<?= escape_html($month->format('Y-m')) ?>" required>
                </p>
                <button type="submit" class="secondary">Ver mes</button>
            </form>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Fecha</th><th>Empleado</th><th>Tipo</th><th>Justificación</th><th>Acción</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($items === []): ?>
                            <tr><td colspan="5">No hay justificaciones cargadas en este mes.</td></tr>
                        <?php else: ?>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?= escape_html((new DateTimeImmutable((string) $item['absence_date']))->format('d/m/Y')) ?></td>
                                    <td><?= escape_html($item['full_name']) ?></td>
                                    <td><?= escape_html($evidenceLabels[$item['evidence_type']] ?? $item['evidence_type']) ?></td>
                                    <td><?= escape_html($item['explanation']) ?></td>
                                    <td>
                                        <a class="button-link secondary action-link" href="justifications.php?month=<?= escape_html($month->format('Y-m')) ?>&amp;employee_id=<?= (int) $item['employee_id'] ?>&amp;date=<?= escape_html((string) $item['absence_date']) ?>">Editar</a>
                                        <form method="post" action="justifications.php" style="display:inline" onsubmit="return confirm('¿Eliminar esta justificación?');">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="month" value="<?= escape_html($month->format('Y-m')) ?>">
                                            <input type="hidden" name="employee_id" value="<?= (int) $item['employee_id'] ?>">
                                            <input type="hidden" name="absence_date" value="<?= escape_html((string) $item['absence_date']) ?>">
                                            <button type="submit" class="secondary action-link">Eliminar</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</body>
</html>
