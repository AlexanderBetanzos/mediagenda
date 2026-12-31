<?php
require_once __DIR__ . '/../includes/functions.php';
require_login();
require_modulo('pacientes');
try { db()->exec("ALTER TABLE pacientes ADD COLUMN IF NOT EXISTS foto VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}

$errores = [];
$p = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $p = $_POST;
    // Primer y segundo apellido por separado (NOM-024); "apellidos" se arma con ellos.
    if (isset($p['primer_apellido'])) $p['apellidos'] = trim($p['primer_apellido'] . ' ' . ($p['segundo_apellido'] ?? ''));

    if (trim($p['nombre'] ?? '') === '')    $errores[] = t('El nombre es obligatorio.');
    if (trim($p['apellidos'] ?? '') === '') $errores[] = t('Los apellidos son obligatorios.');

    if (!$errores) {
        $campos = paciente_post_campos($p);
        $cols   = array_keys($campos);
        $ph     = implode(',', array_fill(0, count($cols) + 1, '?'));
        $stmt = db()->prepare(
            'INSERT INTO pacientes (consultorio_id, ' . implode(', ', $cols) . ") VALUES ($ph)"
        );
        $stmt->execute(array_merge([tenant_id()], array_values($campos)));
        $nuevoId = (int) db()->lastInsertId();
        // La foto va en su propia tabla y necesita el id, así que se guarda ya
        // insertado el paciente.
        guardar_foto_paciente($_FILES['foto'] ?? null, $nuevoId);
        auditar('crear', 'paciente', $nuevoId, trim(($p['nombre'] ?? '') . ' ' . ($p['apellidos'] ?? '')));
        flash('Paciente registrado correctamente.');
        redirect('/pacientes/ver?id=' . $nuevoId);
    }
}

$titulo = t('Nuevo paciente');
$activo = 'pacientes';
include __DIR__ . '/../includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/pacientes/index"><?= et('Pacientes') ?></a></li>
        <li class="breadcrumb-item active"><?= et('Nuevo') ?></li>
    </ol>
</nav>
<h1 class="h3 mb-3 d-flex align-items-center gap-2"><?= et('Nuevo paciente') ?> <?= ayuda_btn('pacientes.nuevo') ?></h1>

<?php if ($errores): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errores as $e) echo '<li>' . e(aviso((string) $e)) . '</li>'; ?></ul></div>
<?php endif; ?>

<form method="post" class="pf-form" enctype="multipart/form-data">
    <div>
        <?= csrf_field() ?>
        <?php include __DIR__ . '/_form.php'; ?>
    </div>
    <div class="pf-bar">
        <span class="pf-bar-txt"><i class="bi bi-shield-lock"></i> <?= et('Tus datos viajan cifrados') ?></span>
        <a href="<?= BASE_URL ?>/pacientes/index" class="btn btn-light"><?= et('Cancelar') ?></a>
        <button class="btn btn-primary px-4"><i class="bi bi-check-lg"></i> <?= et('Guardar') ?></button>
    </div>
</form>

<?php include __DIR__ . '/../includes/footer.php'; ?>
