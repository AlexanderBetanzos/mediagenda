<?php
/**
 * Acceso a la PLATAFORMA (consola del dueño) — login independiente del panel
 * del consultorio. La primera vez permite crear el primer súper usuario, y ese
 * arranque solo lo puede hacer quien ya es súper-admin del sistema (seguridad).
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/totp.php';
ensure_plataforma_admins_table();
asegurar_totp_plataforma();
$pend2 = $_SESSION['plat_2fa_pend'] ?? null;
if ($pend2 && ($pend2['exp'] ?? 0) < time()) { unset($_SESSION['plat_2fa_pend']); $pend2 = null; }
if (isset($_GET['cancelar2fa'])) { unset($_SESSION['plat_2fa_pend']); redirect('/platform/login'); }
/** Abre la sesión de plataforma ya verificada. */
$entrarPlat = function (array $a) {
    session_regenerate_id(true);
    unset($_SESSION['plat_2fa_pend']);
    $_SESSION['plataforma_admin'] = ['id' => (int) $a['id'], 'nombre' => $a['nombre'], 'email' => $a['email'], 'rol' => $a['rol'] ?? 'super'];
    db()->prepare("UPDATE plataforma_admins SET ultimo_acceso = NOW() WHERE id = ?")->execute([(int) $a['id']]);
    auditar('plataforma_login', 'plataforma_admin', (int) $a['id'], $a['email']);
    redirect('/platform/index');
};

if (platform_admin()) redirect('/platform/index');

$pdo      = db();
$hayAdmin = (int) $pdo->query("SELECT COUNT(*) FROM plataforma_admins")->fetchColumn() > 0;
$modo     = $hayAdmin ? 'login' : 'setup';
$error    = '';
$ok       = isset($_GET['registrado'])
    ? t('¡Cuenta creada! Queda pendiente de que el dueño la apruebe. Te avisará cuando puedas entrar.')
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valido()) {
        $error = csrf_mensaje();
    } elseif ($modo === 'setup') {
        if ($hayAdmin) redirect('/platform/login');
        if (!es_superadmin()) {
            $error = t('Para crear el primer súper usuario debes iniciar sesión como súper-admin del sistema.');
        } else {
            $nombre = trim($_POST['nombre'] ?? '');
            $email  = trim($_POST['email'] ?? '');
            $pass   = $_POST['password'] ?? '';
            $pass2  = $_POST['password2'] ?? '';
            if ($nombre === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = t('Escribe tu nombre y un correo válido.');
            } elseif (strlen($pass) < 8) {
                $error = t('La contraseña debe tener al menos 8 caracteres.');
            } elseif ($pass !== $pass2) {
                $error = t('Las contraseñas no coinciden.');
            } else {
                $ins = $pdo->prepare("INSERT INTO plataforma_admins (nombre, email, password_hash, rol) VALUES (?,?,?,'super')");
                $ins->execute([$nombre, $email, password_hash($pass, PASSWORD_DEFAULT)]);
                session_regenerate_id(true);
                $_SESSION['plataforma_admin'] = ['id' => (int) $pdo->lastInsertId(), 'nombre' => $nombre, 'email' => $email, 'rol' => 'super'];
                auditar('plataforma_setup', 'plataforma_admin', (int) $_SESSION['plataforma_admin']['id'], $email);
                redirect('/platform/index');
            }
        }
    } elseif (login_bloqueado()) {
        $error = t('Demasiados intentos fallidos desde esta conexión. Espera 15 minutos.');
    } elseif ($pend2 && isset($_POST['codigo'])) {
        if (totp_verificar_plataforma((int) $pend2['a']['id'], (string) $_POST['codigo'])) $entrarPlat($pend2['a']);
        auditar('plataforma_login_fallido', 'plataforma_admin', (int) $pend2['a']['id'], '2FA');
        $error = t('El código no es correcto.');
    } else { // login
        $email = trim($_POST['email'] ?? '');
        $pass  = $_POST['password'] ?? '';
        $st = $pdo->prepare("SELECT * FROM plataforma_admins WHERE email = ? LIMIT 1");
        $st->execute([$email]);
        $a = $st->fetch();
        if ($a && password_verify($pass, $a['password_hash'])) {
            if (!$a['activo']) {
                // Socio registrado pero aún no aprobado por el dueño.
                $error = t('Tu cuenta está pendiente de aprobación. El dueño del sistema debe activarla.');
            } elseif (!empty($a['totp_activo'])) {
                $_SESSION['plat_2fa_pend'] = ['a' => ['id' => $a['id'], 'nombre' => $a['nombre'], 'email' => $a['email'], 'rol' => $a['rol'] ?? 'super'], 'exp' => time() + 300];
                $pend2 = $_SESSION['plat_2fa_pend'];
            } else {
                $entrarPlat($a);
            }
        } else {
            auditar('plataforma_login_fallido', 'plataforma_admin', $a ? (int) $a['id'] : null, mb_substr($email, 0, 120), null, ['nombre' => $email]);
            $error = t('Correo o contraseña incorrectos.');
        }
    }
}
?>
<!doctype html>
<html lang="<?= e(idioma_actual()) ?>" class="app-dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= et('Acceso a plataforma') ?> · <?= e(APP_NAME) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= asset('assets/css/style.css') ?>" rel="stylesheet">
    <style>
        html.app-dark { --brand:#2563eb; --brand-dark:#1e40af; }
        body { min-height:100vh; display:flex; align-items:center; justify-content:center; padding:1.5rem; font-family:var(--font-ui); }
        .plat-card { max-width:440px; width:100%; }
        .plat-badge { font-size:.6rem; letter-spacing:1.5px; font-weight:800; padding:.15rem .5rem; border-radius:6px; background:rgba(37,99,235,.18); color:#93c5fd; }
    </style>
</head>
<body>
<?= idioma_selector('', true) ?>
<div class="card plat-card">
    <div class="card-body p-4 p-sm-5">
        <div class="text-center mb-4">
            <div class="display-6" style="color:#2563eb"><i class="bi bi-diagram-3-fill"></i></div>
            <h1 class="h4 mt-2 mb-1"><?= e(APP_NAME) ?> <span class="plat-badge">PLATAFORMA</span></h1>
            <p class="text-muted small mb-0"><?= $modo === 'setup' ? et('Crea el primer súper usuario de la plataforma.') : et('Acceso exclusivo del dueño del sistema.') ?></p>
        </div>

        <?php if ($ok): ?><div class="alert alert-success py-2"><?= e($ok) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>

        <?php if ($modo === 'setup' && !es_superadmin()): ?>
            <div class="alert alert-warning py-2 small">
                <?= et('La plataforma aún no tiene súper usuario. Inicia sesión en el sistema como súper-admin y vuelve a esta página para crearlo.') ?>
            </div>
            <a href="<?= BASE_URL ?>/auth/login" class="btn btn-primary w-100"><i class="bi bi-box-arrow-in-right"></i> <?= et('Iniciar sesión en el sistema') ?></a>
        <?php else: ?>
        <?php if ($pend2): ?>
        <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <div class="text-center mb-3"><i class="bi bi-shield-lock" style="font-size:2rem"></i><div class="fw-semibold"><?= et('Verificación en dos pasos') ?></div>
                <div class="small text-muted"><?= et('Código de 6 dígitos de tu app o un código de respaldo.') ?></div></div>
            <input type="text" name="codigo" class="form-control form-control-lg text-center mb-3" inputmode="numeric" autocomplete="one-time-code" maxlength="9" required autofocus>
            <button class="btn btn-primary w-100"><?= et('Verificar y entrar') ?></button>
            <div class="text-center mt-2"><a href="?cancelar2fa=1" class="small text-muted"><?= et('Cancelar') ?></a></div>
        </form>
        <?php else: ?>
        <form method="post">
            <?= csrf_field() ?>
            <?php if ($modo === 'setup'): ?>
                <div class="mb-3">
                    <label class="form-label"><?= et('Nombre') ?></label>
                    <input type="text" name="nombre" class="form-control" required autofocus>
                </div>
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label"><?= et('Correo') ?></label>
                <input type="email" name="email" class="form-control" required <?= $modo === 'login' ? 'autofocus' : '' ?>>
            </div>
            <div class="mb-3">
                <label class="form-label"><?= et('Contraseña') ?></label>
                <div class="input-group">
                    <input type="password" name="password" class="form-control" required minlength="8">
                    <button class="btn btn-outline-secondary toggle-pass" type="button" tabindex="-1" aria-label="<?= e(t('Mostrar u ocultar contraseña')) ?>"><i class="bi bi-eye"></i></button>
                </div>
            </div>
            <?php if ($modo === 'setup'): ?>
                <div class="mb-3">
                    <label class="form-label"><?= et('Repite la contraseña') ?></label>
                    <div class="input-group">
                        <input type="password" name="password2" class="form-control" required minlength="8">
                        <button class="btn btn-outline-secondary toggle-pass" type="button" tabindex="-1" aria-label="<?= e(t('Mostrar u ocultar contraseña')) ?>"><i class="bi bi-eye"></i></button>
                    </div>
                </div>
            <?php endif; ?>
            <button class="btn btn-primary w-100">
                <?php if ($modo === 'setup'): ?><i class="bi bi-person-plus"></i> <?= et('Crear súper usuario') ?>
                <?php else: ?><i class="bi bi-box-arrow-in-right"></i> <?= et('Entrar') ?><?php endif; ?>
            </button>
        </form>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($modo === 'login'): ?>
            <div class="text-center mt-4 small">
                <?= et('¿Eres socio y aún no tienes cuenta?') ?>
                <a href="<?= BASE_URL ?>/platform/registro" class="text-decoration-none fw-semibold"><?= et('Regístrate') ?></a>
            </div>
        <?php endif; ?>

        <div class="text-center mt-3">
            <a href="<?= BASE_URL ?>/index" class="small text-muted text-decoration-none"><i class="bi bi-arrow-left"></i> <?= et('Volver al sitio') ?></a>
        </div>
    </div>
</div>
<script>
document.querySelectorAll('.toggle-pass').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var inp = btn.closest('.input-group').querySelector('input');
        var ic  = btn.querySelector('i');
        var oculto = inp.getAttribute('type') === 'password';
        inp.setAttribute('type', oculto ? 'text' : 'password');
        ic.className = oculto ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
});
</script>
</body>
</html>
