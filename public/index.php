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
    <link rel="stylesheet" href="assets/app.css?v=2">
    <title>Sistema de Control Horario QR</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap');

        body.hub-page {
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

        main.hub-shell {
            width: min(100%, <?= $user === null ? '480px' : '840px' ?>);
            margin: 0 auto;
            padding: clamp(22px, 3.6vw, 38px) clamp(18px, 3.8vw, 40px);
            background: #ffffff;
            border: 1px solid #dde5dd;
            border-radius: 22px;
            box-shadow:
                0 1px 2px rgba(18, 32, 24, 0.04),
                0 18px 42px -12px rgba(21, 38, 28, 0.11);
            animation: hubFadeIn 0.35s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        main.hub-shell::before {
            content: none !important;
            display: none !important;
        }

        @keyframes hubFadeIn {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .hub-topbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding-bottom: 18px;
            margin-bottom: 24px;
            border-bottom: 1px solid #e9efe9;
        }

        .hub-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: #2d523d;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 0.74rem;
            font-weight: 700;
            letter-spacing: 0.13em;
            text-transform: uppercase;
        }

        .hub-brand-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #e9f2eb;
            color: #2d523d;
        }

        .hub-user-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 5px 12px 5px 8px;
            border-radius: 999px;
            background: #f5f8f5;
            border: 1px solid #dce5dc;
            font-size: 0.82rem;
            color: #34443b;
        }

        .hub-user-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #2f7a4d;
            box-shadow: 0 0 0 3px rgba(47, 122, 77, 0.16);
        }

        .hub-role-tag {
            padding: 2px 8px;
            border-radius: 999px;
            background: #e6f1e8;
            color: #264a36;
            font-size: 0.74rem;
            font-weight: 650;
        }

        .hub-header {
            margin-bottom: 24px;
        }

        .hub-header h1 {
            margin: 0 0 6px;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.55rem, 3.2vw, 2rem);
            font-weight: 700;
            letter-spacing: -0.025em;
            line-height: 1.18;
            color: #15201a;
        }

        .hub-subtitle {
            margin: 0;
            color: #5f6e65;
            font-size: 0.96rem;
            line-height: 1.5;
        }

        .hub-actions {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .hub-card {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 17px 18px;
            background: #fbfdfb;
            border: 1px solid #dfe7df;
            border-radius: 14px;
            color: #15201a;
            text-decoration: none;
            box-shadow: 0 2px 8px -2px rgba(21, 38, 28, 0.05);
            transition:
                transform 0.2s cubic-bezier(0.22, 1, 0.36, 1),
                box-shadow 0.2s cubic-bezier(0.22, 1, 0.36, 1),
                border-color 0.2s cubic-bezier(0.22, 1, 0.36, 1),
                background-color 0.2s cubic-bezier(0.22, 1, 0.36, 1);
        }

        .hub-card:hover {
            color: #15201a;
            background: #ffffff;
            border-color: #2d523d;
            box-shadow: 0 12px 24px -8px rgba(26, 52, 37, 0.14);
            transform: translateY(-2px);
        }

        .hub-card-icon {
            flex: 0 0 42px;
            width: 42px;
            height: 42px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 11px;
            background: #e9f2eb;
            color: #2d523d;
            transition: transform 0.2s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease;
        }

        .hub-card:hover .hub-card-icon {
            background: #dcebdd;
            transform: scale(1.04);
        }

        .hub-card-body {
            min-width: 0;
            flex: 1 1 auto;
        }

        .hub-card-title {
            display: block;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 0.97rem;
            font-weight: 700;
            line-height: 1.25;
            color: inherit;
        }

        .hub-card-desc {
            display: block;
            margin-top: 3px;
            font-size: 0.81rem;
            line-height: 1.35;
            color: #64736a;
        }

        .hub-card-arrow {
            flex: 0 0 auto;
            color: #7c8b82;
            transition: transform 0.2s cubic-bezier(0.22, 1, 0.36, 1), color 0.2s ease;
        }

        .hub-card:hover .hub-card-arrow {
            color: #2d523d;
            transform: translateX(4px);
        }

        .hub-card.hub-card-primary {
            grid-column: 1 / -1;
            padding: 19px 20px;
            background: linear-gradient(135deg, #356048 0%, #274a37 100%);
            border-color: #274a37;
            color: #ffffff;
            box-shadow: 0 10px 24px -8px rgba(34, 64, 47, 0.38);
        }

        .hub-card.hub-card-primary:hover {
            color: #ffffff;
            background: linear-gradient(135deg, #2d523d 0%, #1f3d2d 100%);
            border-color: #1f3d2d;
            box-shadow: 0 14px 28px -8px rgba(26, 52, 37, 0.45);
        }

        .hub-card.hub-card-primary .hub-card-icon {
            background: rgba(255, 255, 255, 0.16);
            color: #ffffff;
        }

        .hub-card.hub-card-primary:hover .hub-card-icon {
            background: rgba(255, 255, 255, 0.24);
        }

        .hub-card.hub-card-primary .hub-card-desc {
            color: rgba(255, 255, 255, 0.82);
        }

        .hub-card.hub-card-primary .hub-card-arrow {
            color: rgba(255, 255, 255, 0.88);
        }

        .hub-login-btn {
            display: inline-flex;
            width: 100%;
            min-height: 48px;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px 20px;
            border-radius: 11px;
            background: linear-gradient(180deg, #356048 0%, #274a37 100%);
            border: 1px solid #274a37;
            color: #ffffff;
            font-weight: 600;
            font-size: 0.96rem;
            text-decoration: none;
            box-shadow: 0 6px 18px -4px rgba(34, 64, 47, 0.3);
            transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }

        .hub-login-btn:hover {
            color: #ffffff;
            background: linear-gradient(180deg, #2d523d 0%, #1f3d2d 100%);
            transform: translateY(-1px);
            box-shadow: 0 10px 22px -6px rgba(34, 64, 47, 0.4);
        }

        .hub-footer {
            display: flex;
            justify-content: flex-end;
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px solid #e9efe9;
        }

        .hub-footer form {
            margin: 0;
        }

        .hub-logout-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 40px;
            padding: 8px 16px;
            border-radius: 10px;
            background: #ffffff;
            border: 1px solid #cbd5cb;
            color: #48574e;
            font: inherit;
            font-size: 0.88rem;
            font-weight: 600;
            cursor: pointer;
            box-shadow: none;
            transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease;
        }

        .hub-logout-btn:hover {
            background: #fdf2f1;
            border-color: #efc8c5;
            color: #9e2a2b;
            transform: none;
            box-shadow: none;
        }

        @media (max-width: 640px) {
            main.hub-shell {
                padding: 20px 16px;
                border-radius: 16px;
            }
            .hub-actions {
                grid-template-columns: 1fr;
            }
            .hub-footer {
                justify-content: stretch;
            }
            .hub-footer form,
            .hub-logout-btn {
                width: 100%;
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
<body class="hub-page">
    <main class="hub-shell">
        <header class="hub-topbar">
            <div class="hub-brand">
                <span class="hub-brand-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                </span>
                <span>Black Olive · Asistencia Personal</span>
            </div>
            <?php if ($user !== null): ?>
                <div class="hub-user-pill">
                    <span class="hub-user-dot" aria-hidden="true"></span>
                    <span>Hola, <strong><?= escape_html($user['name']) ?></strong></span>
                    <span class="hub-role-tag"><?= $user['role'] === 'admin' ? 'Administración' : 'Empleado' ?></span>
                </div>
            <?php endif; ?>
        </header>

        <div class="hub-header">
            <h1>Sistema de Control Horario QR</h1>
            <?php if ($user === null): ?>
                <p class="hub-subtitle">Ingresá con tu cuenta para continuar.</p>
            <?php else: ?>
                <p class="hub-subtitle">
                    <?= $user['role'] === 'admin'
                        ? 'Panel de administración · Elegí el módulo con el que querés trabajar.'
                        : 'Sesión iniciada como empleado · Registrá tu jornada laboral.' ?>
                </p>
            <?php endif; ?>
        </div>

        <?php if ($user === null): ?>
            <a class="hub-login-btn" href="login.php">
                <span>Ingresar</span>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </a>
        <?php else: ?>
            <nav class="hub-actions" aria-label="Accesos principales">
                <?php if ($user['role'] === 'admin'): ?>
                    <a class="hub-card hub-card-primary" href="attendance.php">
                        <span class="hub-card-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/><path d="m9 16 2 2 4-4"/></svg>
                        </span>
                        <span class="hub-card-body">
                            <span class="hub-card-title">Ver asistencias</span>
                            <span class="hub-card-desc">Control diario de entradas, salidas, exportación a Excel e informe PDF</span>
                        </span>
                        <svg class="hub-card-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </a>

                    <a class="hub-card" href="employee_dashboard.php">
                        <span class="hub-card-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>
                        </span>
                        <span class="hub-card-body">
                            <span class="hub-card-title">Horas extra por empleado</span>
                            <span class="hub-card-desc">Totales por período de cobro y balance neto</span>
                        </span>
                        <svg class="hub-card-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </a>

                    <a class="hub-card" href="employees.php">
                        <span class="hub-card-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        </span>
                        <span class="hub-card-body">
                            <span class="hub-card-title">Administrar empleados</span>
                            <span class="hub-card-desc">Altas, edición, cuentas activas y días de cobro</span>
                        </span>
                        <svg class="hub-card-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </a>

                    <a class="hub-card" href="schedules.php">
                        <span class="hub-card-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                        </span>
                        <span class="hub-card-body">
                            <span class="hub-card-title">Cambiar horarios</span>
                            <span class="hub-card-desc">Turnos fijos, horarios flexibles y fecha de vigencia</span>
                        </span>
                        <svg class="hub-card-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </a>

                    <a class="hub-card" href="justifications.php">
                        <span class="hub-card-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                        </span>
                        <span class="hub-card-body">
                            <span class="hub-card-title">Justificar ausencias y novedades</span>
                            <span class="hub-card-desc">Certificados médicos y observaciones del informe mensual</span>
                        </span>
                        <svg class="hub-card-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </a>
                <?php else: ?>
                    <a class="hub-card hub-card-primary" href="clock.php">
                        <span class="hub-card-icon" aria-hidden="true">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v3h-3M14 20h3v1M20 20h1v1"/></svg>
                        </span>
                        <span class="hub-card-body">
                            <span class="hub-card-title">Registrar entrada o salida</span>
                            <span class="hub-card-desc">Fichaje diario con validación de ubicación</span>
                        </span>
                        <svg class="hub-card-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                    </a>
                <?php endif; ?>
            </nav>

            <footer class="hub-footer">
                <form method="post" action="logout.php">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <button class="hub-logout-btn" type="submit">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                        <span>Cerrar sesión</span>
                    </button>
                </form>
            </footer>
        <?php endif; ?>
    </main>
</body>
</html>