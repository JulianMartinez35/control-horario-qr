<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/app/auth.php';

$user = current_user();

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <h1>Sistema de Control Horario QR</h1>
        <?php if ($user === null): ?>
            <p>Ingresá con tu cuenta para continuar.</p>
            <p><a href="login.php">Ingresar</a></p>
        <?php else: ?>
            <p>Hola, <?= escape_html($user['name']) ?>.</p>
            <p>Sesión iniciada como <?= $user['role'] === 'admin' ? 'administración' : 'empleado' ?>.</p>
            <?php if ($user['role'] === 'admin'): ?>
                <p><a href="attendance.php">Ver asistencias</a></p>
                <p><a href="employee_dashboard.php">Horas extra por empleado</a></p>
                <p><a href="employees.php">Administrar empleados</a></p>
                <p><a href="schedules.php">Cambiar horarios</a></p>
                <p><a href="justifications.php">Justificar ausencias y novedades</a></p>
            <?php else: ?>
                <p><a href="clock.php">Registrar entrada o salida</a></p>
            <?php endif; ?>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <button type="submit">Cerrar sesión</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
