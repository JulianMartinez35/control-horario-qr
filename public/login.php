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
    <link rel="stylesheet" href="assets/app.css?v=2">
    <title>Ingresar | Sistema de Control Horario QR</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap');

        body.auth-page {
            margin: 0;
            min-height: 100dvh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(16px, 3vw, 36px) clamp(12px, 2.5vw, 22px);
            font-family: "Inter", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            color: #15201a;
            background:
                radial-gradient(circle at 12% 0%, rgba(45, 82, 61, 0.09) 0%, transparent 45%),
                radial-gradient(circle at 90% 10%, rgba(110, 140, 102, 0.08) 0%, transparent 40%),
                linear-gradient(180deg, #f3f6f3 0%, #eaf0ea 100%);
        }

        main.auth-shell {
            width: min(100%, 450px);
            margin: 0 auto;
            padding: clamp(24px, 4vw, 38px) clamp(20px, 4vw, 36px);
            background: #ffffff;
            border: 1px solid #dde5dd;
            border-radius: 22px;
            box-shadow:
                0 1px 2px rgba(18, 32, 24, 0.04),
                0 18px 42px -12px rgba(21, 38, 28, 0.11);
            animation: authFadeIn 0.35s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        main.auth-shell::before {
            content: none !important;
            display: none !important;
        }

        @keyframes authFadeIn {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .auth-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding-bottom: 18px;
            margin-bottom: 22px;
            border-bottom: 1px solid #e9efe9;
        }

        .auth-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: #2d523d;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.13em;
            text-transform: uppercase;
        }

        .auth-brand-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #e9f2eb;
            color: #2d523d;
        }

        .auth-header {
            margin-bottom: 22px;
        }

        .auth-header h1 {
            margin: 0 0 6px;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.55rem, 3.2vw, 1.9rem);
            font-weight: 700;
            letter-spacing: -0.025em;
            line-height: 1.18;
            color: #15201a;
        }

        .auth-subtitle {
            margin: 0;
            color: #5f6e65;
            font-size: 0.92rem;
            line-height: 1.45;
        }

        .auth-alert {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin: 0 0 18px;
            padding: 12px 14px;
            border-radius: 11px;
            color: #9e2a2b;
            background: #fdf2f1;
            border: 1px solid #efc8c5;
            font-size: 0.9rem;
            font-weight: 500;
            line-height: 1.45;
        }

        .auth-alert::before {
            content: "!";
            flex: 0 0 20px;
            width: 20px;
            height: 20px;
            margin-top: 1px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #9e2a2b;
            color: #ffffff;
            font-size: 0.76rem;
            font-weight: 800;
        }

        .auth-form {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .auth-field {
            margin: 0;
        }

        .auth-field label {
            display: block;
            margin-bottom: 7px;
            color: #26352c;
            font-size: 0.86rem;
            font-weight: 600;
        }

        .auth-input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .auth-input-icon {
            position: absolute;
            left: 13px;
            color: #6f7f75;
            pointer-events: none;
            display: inline-flex;
        }

        .auth-form input,
        .auth-form select {
            width: 100%;
            min-height: 46px;
            padding: 10px 14px 10px 40px;
            color: #15201a;
            background-color: #fbfdfb;
            border: 1px solid #c9d4c9;
            border-radius: 11px;
            font: inherit;
            font-size: 0.95rem;
            box-shadow: inset 0 1px 2px rgba(21, 32, 26, 0.03);
            transition: border-color 0.18s ease, box-shadow 0.18s ease, background-color 0.18s ease;
        }

        .auth-form input:hover,
        .auth-form select:hover {
            border-color: #93a693;
            background-color: #ffffff;
        }

        .auth-form input:focus,
        .auth-form select:focus {
            outline: none;
            background-color: #ffffff;
            border-color: #2d523d;
            box-shadow: 0 0 0 4px rgba(45, 82, 61, 0.16);
        }

        .auth-form input:-webkit-autofill {
            -webkit-box-shadow: 0 0 0 1000px #fbfdfb inset;
            -webkit-text-fill-color: #15201a;
            transition: background-color 5000s ease-in-out 0s;
        }

        .auth-submit {
            display: inline-flex;
            width: 100%;
            min-height: 48px;
            margin-top: 4px;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px 20px;
            color: #ffffff;
            font: inherit;
            font-size: 0.97rem;
            font-weight: 600;
            background: linear-gradient(180deg, #356048 0%, #274a37 100%);
            border: 1px solid #274a37;
            border-radius: 11px;
            box-shadow: 0 8px 20px -6px rgba(34, 64, 47, 0.36);
            cursor: pointer;
            transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }

        .auth-submit:hover {
            background: linear-gradient(180deg, #2d523d 0%, #1f3d2d 100%);
            border-color: #1f3d2d;
            box-shadow: 0 12px 24px -6px rgba(26, 52, 37, 0.42);
            transform: translateY(-1px);
        }

        .auth-submit:active {
            transform: translateY(0) scale(0.99);
        }

        .auth-footer {
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px solid #e9efe9;
            text-align: center;
        }

        .auth-back-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: 999px;
            background: #f5f8f5;
            border: 1px solid #dfe7df;
            color: #48574e;
            font-size: 0.85rem;
            font-weight: 600;
            text-decoration: none;
            transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease, transform 0.18s ease;
        }

        .auth-back-link:hover {
            background: #e9f2eb;
            border-color: #c9decb;
            color: #2d523d;
            transform: translateX(-1px);
        }

        @media (max-width: 640px) {
            main.auth-shell {
                padding: 22px 18px;
                border-radius: 16px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>
<body class="auth-page">
    <main class="auth-shell">
        <header class="auth-topbar">
            <div class="auth-brand">
                <span class="auth-brand-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                </span>
                <span>Black Olive · Asistencia Personal</span>
            </div>
        </header>

        <div class="auth-header">
            <h1>Ingresar</h1>
            <p class="auth-subtitle">Accedé con tu usuario y contraseña para continuar.</p>
        </div>

        <?php if ($error !== null): ?>
            <p class="auth-alert" role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <form class="auth-form" method="post" action="login.php">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="next" value="<?= escape_html($nextPage) ?>">

            <p class="auth-field">
                <label for="account_type">Tipo de acceso</label>
                <span class="auth-input-wrap">
                    <span class="auth-input-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    </span>
                    <select id="account_type" name="account_type" required>
                        <option value="employee" <?= ($_POST['account_type'] ?? '') === 'employee' ? 'selected' : '' ?>>Empleado</option>
                        <option value="admin" <?= ($_POST['account_type'] ?? '') === 'admin' ? 'selected' : '' ?>>Administración</option>
                    </select>
                </span>
            </p>

            <p class="auth-field">
                <label for="username">Usuario</label>
                <span class="auth-input-wrap">
                    <span class="auth-input-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </span>
                    <input id="username" name="username" autocomplete="username" required value="<?= escape_html($username) ?>">
                </span>
            </p>

            <p class="auth-field">
                <label for="password">Contraseña</label>
                <span class="auth-input-wrap">
                    <span class="auth-input-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    </span>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </span>
            </p>

            <button class="auth-submit" type="submit">
                <span>Ingresar</span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </button>
        </form>

        <footer class="auth-footer">
            <a class="auth-back-link" href="index.php">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                <span>Volver al inicio</span>
            </a>
        </footer>
    </main>
</body>
</html>