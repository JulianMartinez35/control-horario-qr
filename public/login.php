<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';

start_app_session();

$existingUser = current_user();
$requestedPage = (string) ($_GET['next'] ?? 'index.php') === 'clock.php' ? 'clock.php' : 'index.php';

if ($existingUser !== null) {
    $destination = $existingUser['role'] === 'employee' ? $requestedPage : 'index.php';
    header('Location: ' . $destination);
    exit;
}

$error = null;
$username = '';
$nextPage = (string) ($_GET['next'] ?? 'index.php');
$nextPage = $nextPage === 'clock.php' ? 'clock.php' : 'index.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $accountType = (string) ($_POST['account_type'] ?? '');
    $nextPage = (string) ($_POST['next'] ?? 'index.php') === 'clock.php' ? 'clock.php' : 'index.php';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'La sesión del formulario venció. Volvé a intentarlo.';
    } elseif ($username === '' || $password === '' || !in_array($accountType, ['employee', 'admin'], true)) {
        $error = 'Revisá el usuario, la contraseña y el tipo de acceso.';
    } else {
        try {
            $table = $accountType === 'admin' ? 'admin_users' : 'employees';
            $nameColumn = $accountType === 'admin' ? 'username' : 'full_name';
            $statement = database_connection()->prepare(
                "SELECT id, {$nameColumn} AS display_name, username, password_hash FROM {$table} WHERE username = :username AND active = 1 LIMIT 1"
            );
            $statement->execute(['username' => $username]);
            $account = $statement->fetch();

            if ($account !== false && password_verify($password, $account['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id' => (int) $account['id'],
                    'name' => $account['display_name'],
                    'role' => $accountType,
                ];
                unset($_SESSION['csrf_token']);

                header('Location: ' . ($accountType === 'employee' ? $nextPage : 'index.php'));
                exit;
            }

            $error = 'No se pudo iniciar sesión con esos datos.';
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
            $error = 'No se pudo conectar con el sistema. Intentá nuevamente más tarde.';
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Ingresar | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <h1>Ingresar</h1>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>
        <form method="post" action="login.php">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="next" value="<?= escape_html($nextPage) ?>">
            <p>
                <label for="account_type">Tipo de acceso</label><br>
                <select id="account_type" name="account_type" required>
                    <option value="employee" <?= ($_POST['account_type'] ?? '') === 'employee' ? 'selected' : '' ?>>Empleado</option>
                    <option value="admin" <?= ($_POST['account_type'] ?? '') === 'admin' ? 'selected' : '' ?>>Administración</option>
                </select>
            </p>
            <p>
                <label for="username">Usuario</label><br>
                <input id="username" name="username" autocomplete="username" required value="<?= escape_html($username) ?>">
            </p>
            <p>
                <label for="password">Contraseña</label><br>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </p>
            <button type="submit">Ingresar</button>
        </form>
        <p><a href="index.php">Volver al inicio</a></p>
    </main>
</body>
</html>
