<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';

start_app_session();

$setupKey = app_env('ADMIN_SETUP_KEY', '');
$error = null;
$created = false;
$username = '';

if ($setupKey === '') {
    http_response_code(404);
    exit('No encontrado.');
}

try {
    $pdo = database_connection();
    $adminCount = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(503);
    exit('No se pudo verificar la configuración. Revisá la conexión con la base de datos.');
}

if ($adminCount > 0) {
    http_response_code(410);
    exit('La creación inicial ya se completó. Ingresá desde <a href="login.php">la página de acceso</a>.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $submittedKey = (string) ($_POST['setup_key'] ?? '');

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Volvé a cargar la página.';
    } elseif (!hash_equals($setupKey, $submittedKey)) {
        $error = 'La clave temporal no coincide.';
    } elseif (strlen($username) < 3 || strlen($username) > 80) {
        $error = 'El usuario debe tener entre 3 y 80 caracteres.';
    } elseif (strlen($password) < 12) {
        $error = 'Elegí una contraseña de al menos 12 caracteres.';
    } else {
        try {
            $pdo->beginTransaction();
            $pdo->exec(
                "INSERT INTO app_settings (setting_key, setting_value) VALUES ('admin_setup_lock', '1') " .
                'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'admin_setup_lock' FOR UPDATE");
            $adminCount = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();

            if ($adminCount > 0) {
                $pdo->rollBack();
                http_response_code(410);
                exit('La creación inicial ya se completó. Ingresá desde <a href="login.php">la página de acceso</a>.');
            }

            $statement = $pdo->prepare(
                'INSERT INTO admin_users (username, password_hash) VALUES (:username, :password_hash)'
            );
            $statement->execute([
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            $adminId = (int) $pdo->lastInsertId();
            $pdo->commit();

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => $adminId,
                'name' => $username,
                'role' => 'admin',
            ];
            unset($_SESSION['csrf_token']);
            $created = true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log($exception->getMessage());
            $error = 'No se pudo crear el administrador. Revisá que el usuario no esté repetido e intentá otra vez.';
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
    <title>Crear administrador | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <?php if ($created): ?>
            <h1>Administrador creado</h1>
            <p>Ya iniciaste sesión. Quitá `ADMIN_SETUP_KEY` del archivo `.env` del servidor.</p>
            <p><a href="index.php">Ir al sistema</a></p>
        <?php else: ?>
            <h1>Crear primer administrador</h1>
            <p>Esta página solo funciona mientras todavía no exista una cuenta administrativa.</p>
            <?php if ($error !== null): ?>
                <p role="alert"><?= escape_html($error) ?></p>
            <?php endif; ?>
            <form method="post" action="setup_admin.php">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <p>
                    <label for="setup_key">Clave temporal del archivo .env</label><br>
                    <input id="setup_key" name="setup_key" type="password" autocomplete="off" required>
                </p>
                <p>
                    <label for="username">Usuario administrador</label><br>
                    <input id="username" name="username" autocomplete="username" required minlength="3" maxlength="80" value="<?= escape_html($username) ?>">
                </p>
                <p>
                    <label for="password">Contraseña (mínimo 12 caracteres)</label><br>
                    <input id="password" name="password" type="password" autocomplete="new-password" required minlength="12">
                </p>
                <button type="submit">Crear administrador</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
