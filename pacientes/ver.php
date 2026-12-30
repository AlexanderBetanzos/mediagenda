<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ia.php';
require_once __DIR__ . '/../includes/ece.php';
require_login();
asegurar_ece();

$u  = current_user();
$id = (int) ($_GET['id'] ?? $_POST['paciente_id'] ?? 0);

// Self-healing: signos vitales ampliados (glucosa, FC, SpO2, FR) en la consulta.
try {
    db()->exec("ALTER TABLE consultas
        ADD COLUMN IF NOT EXISTS glucosa DECIMAL(5,1) DEFAULT NULL,
        ADD COLUMN IF NOT EXISTS frecuencia_cardiaca SMALLINT DEFAULT NULL,
        ADD COLUMN IF NOT EXISTS saturacion TINYINT DEFAULT NULL,
        ADD COLUMN IF NOT EXISTS frecuencia_respiratoria TINYINT DEFAULT NULL");
} catch (Throwable $e) { /* MySQL viejo / ya existen */ }

// Self-healing: medicamentos actuales del paciente (lista estructurada).
try {
    db()->exec("CREATE TABLE IF NOT EXISTS paciente_medicamentos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        consultorio_id INT NOT NULL DEFAULT 1,
        paciente_id INT NOT NULL,
        nombre VARCHAR(160) NOT NULL,
        dosis VARCHAR(80) DEFAULT NULL,
        frecuencia VARCHAR(80) DEFAULT NULL,
        via VARCHAR(40) DEFAULT NULL,
        inicio DATE DEFAULT NULL,
        activo TINYINT(1) NOT NULL DEFAULT 1,
        suspendido_en DATE DEFAULT NULL,
        notas VARCHAR(255) DEFAULT NULL,
        creado_por INT DEFAULT NULL,
        creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_pacmed (paciente_id, activo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable $e) { /* ya existe */ }

$stmt = db()->prepare('SELECT * FROM pacientes WHERE id = ? AND consultorio_id = ?');
$stmt->execute([$id, tenant_id()]);
$p = $stmt->fetch();
if (!$p) { http_response_code(404); die('Paciente no encontrado.'); }

/* Bitácora de acceso al expediente (quién lo abrió y cuándo): una entrada por
   persona y paciente cada 30 minutos, para no llenar la tabla con recargas. */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $__k = 'vio_pac_' . $id;
    if (($_SESSION[$__k] ?? 0) < time() - 1800) { $_SESSION[$__k] = time(); auditar('ver', 'paciente', $id); }
}

/* --- Alta de consulta (expediente). Solo médicos y admin. --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'consulta') {
    verify_csrf();
    if (!has_role('medico', 'admin')) { http_response_code(403); die('Sin permiso.'); }

    $numOrNull = fn($k) => (isset($_POST[$k]) && $_POST[$k] !== '') ? $_POST[$k] : null;
    $stmt = db()->prepare(
        'INSERT INTO consultas
         (consultorio_id, paciente_id, medico_id, motivo, exploracion, diagnostico, tratamiento, receta,
          peso, estatura, presion, temperatura, glucosa, frecuencia_cardiaca, saturacion, frecuencia_respiratoria, notas, pronostico)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $stmt->execute([
        tenant_id(), $id, $u['id'],
        trim($_POST['motivo'] ?? '') ?: null,
        trim($_POST['exploracion'] ?? '') ?: null,
        trim($_POST['diagnostico'] ?? '') ?: null,
        trim($_POST['tratamiento'] ?? '') ?: null,
        trim($_POST['receta'] ?? '') ?: null,
        $numOrNull('peso'),
        $numOrNull('estatura'),
        trim($_POST['presion'] ?? '') ?: null,
        $numOrNull('temperatura'),
        $numOrNull('glucosa'),
        $numOrNull('frecuencia_cardiaca'),
        $numOrNull('saturacion'),
        $numOrNull('frecuencia_respiratoria'),
        trim($_POST['notas'] ?? '') ?: null,
        trim($_POST['pronostico'] ?? '') ?: null,
    ]);
    $consulta_id = (int) db()->lastInsertId();
    // Códigos CIE-10 elegidos en el diagnóstico, aparte, para reportes por diagnóstico.
    try {
        require_once __DIR__ . '/../includes/cie10.php';
        if ($cods = cie10_extraer($_POST['diagnostico'] ?? null)) {
            db()->prepare('UPDATE consultas SET cie10 = ? WHERE id = ? AND consultorio_id = ?')->execute([$cods, $consulta_id, tenant_id()]);
        }
    } catch (Throwable $e) { /* el catálogo nunca debe impedir guardar la consulta */ }
    // Sello de integridad (NOM-024): se calcula ya con el CIE-10 guardado.
    ece_sellar($consulta_id);
    auditar('crear', 'consulta', $consulta_id, 'Paciente #' . $id);

    // Adjunto opcional ligado a esta consulta.
    $r = guardar_archivo_expediente($_FILES['archivo'] ?? null, $id, $u['id'], $_POST['descripcion'] ?? '', $consulta_id);
    if ($r['estado'] === 'error') {
        flash('Consulta guardada, pero el archivo no se adjuntó: ' . $r['mensaje'], 'warning');
    } else {
        flash('Consulta agregada al expediente.');
    }
    redirect('/pacientes/ver?id=' . $id);
}

/* --- Firmar una nota con la e.firma de su autor. --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'firmar_consulta') {
    verify_csrf();
    $cid = (int) ($_POST['consulta_id'] ?? 0);
    try {
        ece_firmar($cid, (int) $u['id'], (string) ($_POST['efirma_pass'] ?? ''));
        auditar('firmar', 'consulta', $cid, 'Paciente #' . $id);
        flash('Nota firmada con tu e.firma.');
    } catch (Throwable $e) {
        auditar('firmar_fallido', 'consulta', $cid, mb_substr($e->getMessage(), 0, 120));
        flash($e->getMessage(), 'danger');
    }
    redirect('/pacientes/ver?id=' . $id);
}

/* --- Nota aclaratoria: la nota original no se toca (NOM-004). --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'aclarar_consulta') {
    verify_csrf();
    if (!has_role('medico', 'admin')) { http_response_code(403); die('Sin permiso.'); }
    $cid = (int) ($_POST['consulta_id'] ?? 0);
    try {
        ece_aclarar($cid, (int) $u['id'], (string) ($_POST['texto'] ?? ''));
        auditar('aclarar', 'consulta', $cid, 'Paciente #' . $id);
        flash('Nota aclaratoria agregada. La nota original se conserva tal cual.');
    } catch (Throwable $e) { flash($e->getMessage(), 'danger'); }
    redirect('/pacientes/ver?id=' . $id);
}

/* --- Medicamentos actuales: alta y suspensión. Solo médicos y admin. --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'med_add') {
    verify_csrf();
    if (!has_role('medico', 'admin')) { http_response_code(403); die('Sin permiso.'); }
    $nombre = trim($_POST['med_nombre'] ?? '');
    if ($nombre !== '') {
        db()->prepare('INSERT INTO paciente_medicamentos
            (consultorio_id, paciente_id, nombre, dosis, frecuencia, via, inicio, notas, creado_por)
            VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([tenant_id(), $id, mb_substr($nombre,0,160),
                trim($_POST['med_dosis'] ?? '') ?: null,
                trim($_POST['med_frecuencia'] ?? '') ?: null,
                trim($_POST['med_via'] ?? '') ?: null,
                ($_POST['med_inicio'] ?? '') ?: null,
                trim($_POST['med_notas'] ?? '') ?: null,
                $u['id']]);
        auditar('crear', 'medicamento', (int) db()->lastInsertId(), $nombre . ' · Paciente #' . $id);
        flash('Medicamento agregado.');
    }
    redirect('/pacientes/ver?id=' . $id . '#tab-meds');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'med_baja') {
    verify_csrf();
    if (!has_role('medico', 'admin')) { http_response_code(403); die('Sin permiso.'); }
    db()->prepare('UPDATE paciente_medicamentos SET activo = 0, suspendido_en = CURDATE()
                   WHERE id = ? AND paciente_id = ? AND consultorio_id = ?')
        ->execute([(int) ($_POST['med_id'] ?? 0), $id, tenant_id()]);
    flash('Medicamento suspendido.');
    redirect('/pacientes/ver?id=' . $id . '#tab-meds');
}

/* --- Subir archivo al expediente. Solo médicos y admin. --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'subir_archivo') {
    verify_csrf();
    if (!has_role('medico', 'admin')) { http_response_code(403); die('Sin permiso.'); }

    $r = guardar_archivo_expediente($_FILES['archivo'] ?? null, $id, $u['id'], $_POST['descripcion'] ?? '');
    if ($r['estado'] === 'vacio') {
        flash('Selecciona un archivo para subir.', 'warning');
    } else {
        if ($r['estado'] === 'ok') { auditar('subir', 'archivo', $id, $_FILES['archivo']['name'] ?? null); }
        flash($r['mensaje'], $r['estado'] === 'ok' ? 'success' : 'danger');
    }
    redirect('/pacientes/ver?id=' . $id);
}

/* --- Borrar archivo del expediente. Solo médicos y admin. --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'borrar_archivo') {
    verify_csrf();
    if (!has_role('medico', 'admin')) { http_response_code(403); die('Sin permiso.'); }

    $aid  = (int) ($_POST['archivo_id'] ?? 0);
    $stmt = db()->prepare('SELECT * FROM archivos WHERE id = ? AND paciente_id = ? AND consultorio_id = ?');
    $stmt->execute([$aid, $id, tenant_id()]);
    if ($a = $stmt->fetch()) {
        $ruta = archivo_dir($id) . '/' . basename($a['nombre_guardado']);
        if (is_file($ruta)) { @unlink($ruta); }
        db()->prepare('DELETE FROM archivos WHERE id = ? AND consultorio_id = ?')
            ->execute([$aid, tenant_id()]);
        auditar('borrar', 'archivo', $aid, $a['nombre_original'] ?? null);
        flash('Archivo eliminado.');
    }
    redirect('/pacientes/ver?id=' . $id);
}

/* --- Portal del paciente: habilitar acceso / cambiar contraseña. Staff. --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'portal') {
    verify_csrf();
    if (!has_role('admin', 'medico', 'recepcion')) { http_response_code(403); die('Sin permiso.'); }

    // Provisionar acceso requiere el módulo; desactivarlo siempre se permite.
    if (($_POST['sub'] ?? '') !== 'desactivar') { require_modulo('portal'); }

    if (($_POST['sub'] ?? '') === 'desactivar') {
        db()->prepare('UPDATE pacientes SET portal_activo = 0 WHERE id = ? AND consultorio_id = ?')
            ->execute([$id, tenant_id()]);
        auditar('portal_desactivar', 'paciente', $id);
        flash('Acceso al portal desactivado.');
    } else {
        $pw = $_POST['portal_password'] ?? '';
        if (!$p['email']) {
            flash('El paciente necesita un correo para acceder al portal.', 'warning');
        } elseif (strlen($pw) < 6) {
            flash('La contraseña del portal debe tener al menos 6 caracteres.', 'warning');
        } else {
            db()->prepare('UPDATE pacientes SET portal_password_hash = ?, portal_activo = 1 WHERE id = ? AND consultorio_id = ?')
                ->execute([password_hash($pw, PASSWORD_BCRYPT), $id, tenant_id()]);
            auditar('portal_provision', 'paciente', $id);
            flash('Acceso al portal activado. Comparte la contraseña con el paciente.');
        }
    }
    redirect('/pacientes/ver?id=' . $id);
}

// Citas del paciente
$citas = db()->prepare(
    'SELECT c.*, u.nombre AS med_nombre FROM citas c
     JOIN usuarios u ON u.id = c.medico_id
     WHERE c.paciente_id = ? AND c.consultorio_id = ? ORDER BY c.fecha DESC, c.hora DESC'
);
$citas->execute([$id, tenant_id()]);
$citas = $citas->fetchAll();

// Consultas (expediente). Con búsqueda: en un expediente de años, encontrar
// "¿cuándo le di amoxicilina?" a ojo es imposible.
$qExp   = trim((string) ($_GET['q'] ?? ''));
$sqlExp = 'SELECT co.*, u.nombre AS med_nombre FROM consultas co
           JOIN usuarios u ON u.id = co.medico_id
           WHERE co.paciente_id = ? AND co.consultorio_id = ?';
$parExp = [$id, tenant_id()];
if ($qExp !== '') {
    $sqlExp .= ' AND (co.motivo LIKE ? OR co.exploracion LIKE ? OR co.diagnostico LIKE ?
                      OR co.tratamiento LIKE ? OR co.receta LIKE ? OR co.notas LIKE ?)';
    $like = "%$qExp%";
    array_push($parExp, $like, $like, $like, $like, $like, $like);
}
$sqlExp .= ' ORDER BY co.fecha DESC';
ece_sellar_pendientes($id);   // notas guardadas antes de que existiera el sello
$cons = db()->prepare($sqlExp);
$cons->execute($parExp);
$cons = $cons->fetchAll();
$aclaraciones = ece_aclaraciones(array_column($cons, 'id'));
$miEfirma = has_role('medico', 'admin') ? ece_efirma((int) $u['id']) : null;

// Total real (para no decir "Expediente (2)" cuando hay 40 y estás filtrando).
$totCons = db()->prepare('SELECT COUNT(*) FROM consultas WHERE paciente_id = ? AND consultorio_id = ?');
$totCons->execute([$id, tenant_id()]);
$totCons = (int) $totCons->fetchColumn();

/* ── Signos vitales: series para gráficas de evolución (todas las consultas) ── */
try {
    $vsq = db()->prepare("SELECT fecha, peso, estatura, presion, temperatura, glucosa, frecuencia_cardiaca, saturacion
                          FROM consultas WHERE paciente_id = ? AND consultorio_id = ? ORDER BY fecha ASC");
    $vsq->execute([$id, tenant_id()]);
    $vsRows = $vsq->fetchAll();
} catch (Throwable $e) {
    $vsq = db()->prepare("SELECT fecha, peso, estatura, presion, temperatura FROM consultas WHERE paciente_id = ? AND consultorio_id = ? ORDER BY fecha ASC");
    $vsq->execute([$id, tenant_id()]);
    $vsRows = $vsq->fetchAll();
}
$vsLabels = [];
$vsSeries = ['peso'=>[], 'imc'=>[], 'sistolica'=>[], 'diastolica'=>[], 'glucosa'=>[], 'temperatura'=>[], 'fc'=>[], 'spo2'=>[]];
foreach ($vsRows as $r) {
    $vsLabels[] = date('d/m/y', strtotime($r['fecha']));
    $vsSeries['peso'][] = ($r['peso'] ?? null) !== null ? (float) $r['peso'] : null;
    $imcV = imc($r['peso'] ?? 0, $r['estatura'] ?? 0);
    $vsSeries['imc'][] = $imcV ? round((float) $imcV['valor'], 1) : null;
    $sis = $dia = null;
    if (!empty($r['presion']) && preg_match('#(\d{2,3})\s*/\s*(\d{2,3})#', $r['presion'], $m)) { $sis = (int) $m[1]; $dia = (int) $m[2]; }
    $vsSeries['sistolica'][]  = $sis;
    $vsSeries['diastolica'][] = $dia;
    $vsSeries['glucosa'][]     = ($r['glucosa'] ?? null) !== null ? (float) $r['glucosa'] : null;
    $vsSeries['temperatura'][] = ($r['temperatura'] ?? null) !== null ? (float) $r['temperatura'] : null;
    $vsSeries['fc'][]          = ($r['frecuencia_cardiaca'] ?? null) !== null ? (int) $r['frecuencia_cardiaca'] : null;
    $vsSeries['spo2'][]        = ($r['saturacion'] ?? null) !== null ? (int) $r['saturacion'] : null;
}
$vsHas = fn($k) => count(array_filter($vsSeries[$k], fn($x) => $x !== null)) > 0;
$vsAny = $vsHas('peso') || $vsHas('imc') || $vsHas('sistolica') || $vsHas('glucosa')
      || $vsHas('temperatura') || $vsHas('fc') || $vsHas('spo2');

/* Medicamentos actuales del paciente (activos primero). */
$meds = [];
try {
    $mq = db()->prepare('SELECT * FROM paciente_medicamentos WHERE paciente_id = ? AND consultorio_id = ?
                         ORDER BY activo DESC, nombre');
    $mq->execute([$id, tenant_id()]);
    $meds = $mq->fetchAll();
} catch (Throwable $e) { $meds = []; }
$medsActivos = array_values(array_filter($meds, fn($m) => (int) $m['activo'] === 1));

/* Consentimientos informados firmados del paciente. */
$consents = [];
try {
    $cq = db()->prepare('SELECT id, titulo, creado_en FROM consentimientos
                         WHERE paciente_id = ? AND consultorio_id = ? ORDER BY creado_en DESC');
    $cq->execute([$id, tenant_id()]);
    $consents = $cq->fetchAll();
} catch (Throwable $e) { $consents = []; }

/* Resumen "de un vistazo" de las verticales que tienen datos. */
$resVert = resumen_verticales($id);

// Archivos del expediente
$archivos = db()->prepare(
    'SELECT a.*, u.nombre AS sub_nombre FROM archivos a
     LEFT JOIN usuarios u ON u.id = a.subido_por
     WHERE a.paciente_id = ? AND a.consultorio_id = ? ORDER BY a.creado_en DESC'
);
$archivos->execute([$id, tenant_id()]);
$archivos = $archivos->fetchAll();

// Agrupa los archivos por consulta para mostrarlos dentro de cada tarjeta.
$archivos_por_consulta = [];
foreach ($archivos as $a) {
    if ($a['consulta_id']) { $archivos_por_consulta[$a['consulta_id']][] = $a; }
}

// Resumen clínico: lo que un médico necesita saber ANTES de entrar, calculado
// con lo que ya está capturado. Sin IA: aquí no hay nada que adivinar.
$resumen = paciente_resumen($id, $p);

// Documentos emitidos (constancias, incapacidades…).
$documentos = [];
if (modulo_activo('documentos')) {
    $sd = db()->prepare('SELECT d.*, u.nombre AS medico_nombre FROM documentos d
                         LEFT JOIN usuarios u ON u.id = d.medico_id
                         WHERE d.paciente_id = ? AND d.consultorio_id = ?
                         ORDER BY d.fecha DESC, d.id DESC');
    $sd->execute([$id, tenant_id()]);
    $documentos = $sd->fetchAll();
}

// Graduaciones (óptica). El historial es el valor clínico: se ve cómo avanza
// la miopía año con año, así que se listan todas, de la más nueva a la más vieja.
$graduaciones = [];
if (modulo_activo('optica') && giro_aplica('optica')) {
    $sg = db()->prepare('SELECT * FROM optica_graduaciones WHERE paciente_id = ? AND consultorio_id = ?
                         ORDER BY fecha DESC, id DESC');
    $sg->execute([$id, tenant_id()]);
    $graduaciones = $sg->fetchAll();
}

// Plantillas de consulta (para pre-llenar el formulario; solo médico/admin).
// Se agrupan por especialidad en el selector. La consulta es resiliente por si
// la columna `especialidad` aún no existe (migración no aplicada).
$plantillas = [];
if (has_role('medico', 'admin')) {
    try {
        $stp = db()->prepare('SELECT nombre, especialidad, motivo, exploracion, diagnostico, tratamiento, receta, notas
                              FROM plantillas_consulta WHERE consultorio_id = ?
                              ORDER BY (especialidad IS NULL), especialidad, nombre');
        $stp->execute([tenant_id()]);
        $plantillas = $stp->fetchAll();
    } catch (Throwable $e) {
        $stp = db()->prepare('SELECT nombre, motivo, exploracion, diagnostico, tratamiento, receta, notas
                              FROM plantillas_consulta WHERE consultorio_id = ? ORDER BY nombre');
        $stp->execute([tenant_id()]);
        $plantillas = $stp->fetchAll();
    }
}

// IMC automático: de la consulta más reciente que tenga peso y estatura.
$bmi = null;
foreach ($cons as $co) { if (($b = imc($co['peso'] ?? 0, $co['estatura'] ?? 0))) { $bmi = $b; break; } }

$titulo = $p['nombre'] . ' ' . $p['apellidos'];
$activo = 'pacientes';
include __DIR__ . '/../includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/pacientes/index"><?= et('Pacientes') ?></a></li>
        <li class="breadcrumb-item active"><?= e($p['nombre'].' '.$p['apellidos']) ?></li>
    </ol>
</nav>

<div class="ficha-hero d-flex flex-wrap justify-content-between align-items-start mb-3 gap-3">
    <div class="d-flex align-items-center gap-3 min-w-0">
        <span class="ficha-av"><?= avatar_paciente((int) $p['id'], $p['nombre'], $p['apellidos'], ($p['foto_mime'] ?? null) ?: ($p['foto'] ?? null), 84) ?></span>
        <div>
        <?php if (es_veterinaria()): /* Ficha de mascota: especie, raza y su dueño. */ ?>
        <h1 class="h3 mb-1">
            <?= e($p['nombre']) ?>
            <?php if (!empty($p['especie'])): ?><span class="badge bg-primary align-middle"><?= e(t($p['especie'])) ?></span><?php endif; ?>
        </h1>
        <div class="text-muted">
            <?= e(implode(' · ', array_filter([edad($p['fecha_nacimiento']), mascota_resumen($p), $p['color'] ?? '',
                isset($p['esterilizado']) && $p['esterilizado'] !== null ? ((int) $p['esterilizado'] ? t('Esterilizado') : t('Sin esterilizar')) : '']))) ?>
        </div>
        <div class="small mt-1">
            <i class="bi bi-person-heart text-brand"></i> <?= et('Propietario') ?>: <strong><?= e(mascota_propietario($p) ?: '—') ?></strong>
            <?php if (!empty($p['telefono'])): ?> · <a href="tel:<?= e(preg_replace('/\s+/', '', $p['telefono'])) ?>" class="text-decoration-none"><?= e($p['telefono']) ?></a><?php endif; ?>
            <?php if (!empty($p['microchip'])): ?> · <?= et('Microchip') ?> <?= e($p['microchip']) ?><?php endif; ?>
        </div>
        <?php else: ?>
        <h1 class="h3 mb-1">
            <?= e($p['nombre'].' '.$p['apellidos']) ?>
            <?php if (giro_usa_tipo_dental()): ?>
            <span class="badge bg-<?= $p['tipo'] === 'dental' ? 'info' : 'primary' ?> align-middle">
                <?= e(tipo_paciente_label($p['tipo'])) ?>
            </span>
            <?php endif; ?>
        </h1>
        <span class="text-muted">
            <?= e(edad($p['fecha_nacimiento'])) ?> ·
            <?= $p['sexo'] === 'F' ? et('Femenino') : ($p['sexo'] === 'M' ? et('Masculino') : et('Sexo n/d')) ?>
            <?php if (!empty($p['tipo_sangre'])): ?> · <span class="badge bg-danger-subtle text-danger border"><i class="bi bi-droplet-half"></i> <?= e($p['tipo_sangre']) ?></span><?php endif; ?>
            <?php if ($bmi): ?> · <span class="badge bg-<?= $bmi['color'] ?>-subtle text-<?= $bmi['color'] ?> border" title="<?= et('Índice de masa corporal (última consulta)') ?>">IMC <?= $bmi['valor'] ?> · <?= e(t($bmi['categoria'])) ?></span><?php endif; ?>
        </span>
        <?php endif; ?>
        </div>
    </div>
    <?php
    /* Acciones ordenadas: lo de todos los días a la vista (WhatsApp, cita,
       receta y la herramienta principal de la especialidad) y el resto en
       "Más acciones", agrupado por tipo. Antes eran 13 botones sueltos. */
    require_once __DIR__ . '/../includes/paciente_wa.php';
    $waMsg = paciente_wa_mensaje($p);
    $waUrl = wa_link($p['telefono'] ?? '', $waMsg);
    $pid   = '?paciente_id=' . $id;
    $esp   = [];   // [url, icono, etiqueta]
    if (modulo_activo('especialidades') && has_role('medico', 'admin')) {
        foreach (giro_accesos() as [$ruta, $lbl, $ic]) {
            if ($ruta === '/optica/graduacion' && modulo_activo('optica')) continue;
            if ($ruta === '/crecimiento/index' && es_veterinaria()) continue;
            $esp[$ruta] = [BASE_URL . $ruta . $pid, $ic, t($lbl)];
        }
        if ($p['tipo'] === 'dental' && giro_aplica('odontograma')) {
            $esp['/dental/index'] = [BASE_URL . '/dental/index' . $pid, 'bi-clipboard2-heart', t('Expediente dental')];
            $esp['/dental/carta'] = [BASE_URL . '/dental/carta' . $pid, 'bi-emoji-smile', t('Carta dental')];
        }
        if (giro_aplica('crecimiento')) $esp['/crecimiento/index'] = [BASE_URL . '/crecimiento/index' . $pid, 'bi-graph-up-arrow', t('Crecimiento')];
    }
    $esp = array_values($esp);
    $principal = array_shift($esp);   // la herramienta de la especialidad va al frente
    $cobros = $estudios = [];
    if (modulo_activo('facturacion'))  $cobros[]   = [BASE_URL . '/facturacion/create' . $pid, 'bi-receipt', t('Nuevo cobro')];
    if (modulo_activo('presupuestos')) $cobros[]   = [BASE_URL . '/presupuestos/index' . $pid, 'bi-clipboard2-check', t('Presupuestos')];
    if (modulo_activo('laboratorio') && giro_aplica('laboratorio'))   $estudios[] = [BASE_URL . '/laboratorio/index' . $pid, 'bi-eyedropper', t('Laboratorio')];
    if (modulo_activo('imagenologia') && giro_aplica('imagenologia')) $estudios[] = [BASE_URL . '/imagenologia/index' . $pid, 'bi-soundwave', t('Ultrasonidos')];
    if (modulo_activo('optica') && giro_aplica('optica'))             $estudios[] = [BASE_URL . '/optica/graduacion' . $pid, 'bi-eyeglasses', t('Graduación')];
    $yaVac = ($principal[0] ?? '') === BASE_URL . '/vacunacion/paciente' . $pid
          || in_array(BASE_URL . '/vacunacion/paciente' . $pid, array_column($esp, 0), true);
    if (modulo_activo('expediente') && !$yaVac) $estudios[] = [BASE_URL . '/vacunacion/paciente' . $pid, 'bi-shield-plus', t('Vacunas')];
    if (modulo_activo('expediente') && giro_aplica('hospitalizacion')) $estudios[] = [BASE_URL . '/hospitalizacion/index' . $pid, 'bi-hospital', t('Hospitalizar')];
    $grupos = array_filter([t('Cobros') => $cobros, t('Estudios') => $estudios, t('Especialidad') => $esp]);
    ?>
    <div class="ficha-acc">
        <div class="btn-group">
            <?php if ($waUrl): ?>
            <a href="<?= e($waUrl) ?>" target="_blank" rel="noopener" class="btn btn-success"><i class="bi bi-whatsapp"></i> WhatsApp</a>
            <?php else: ?>
            <span class="btn btn-outline-secondary disabled" title="<?= e(t('Agrega su teléfono para mandarle WhatsApp')) ?>"><i class="bi bi-whatsapp"></i> <?= et('Sin teléfono') ?></span>
            <?php endif; ?>
            <button type="button" class="btn <?= $waUrl ? 'btn-success' : 'btn-outline-secondary' ?> dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e(t('Más opciones de WhatsApp')) ?>"></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#waPreviewModal"><i class="bi bi-eye me-2"></i><?= et('Vista previa del mensaje') ?></button></li>
            </ul>
        </div>
        <a href="<?= BASE_URL ?>/citas/create<?= $pid ?>" class="btn btn-primary"><i class="bi bi-calendar-plus"></i> <?= et('Cita') ?></a>
        <?php if (has_role('medico', 'admin') && modulo_activo('recetas')): ?>
        <a href="<?= BASE_URL ?>/recetas/create<?= $pid ?>" class="btn btn-outline-primary"><i class="bi bi-capsule"></i> <?= et('Receta') ?></a>
        <?php endif; ?>
        <?php if ($principal): ?>
        <a href="<?= e($principal[0]) ?>" class="btn btn-outline-primary"><i class="bi <?= $principal[1] ?>"></i> <?= e($principal[2]) ?></a>
        <?php endif; ?>
        <?php if ($grupos): ?>
        <div class="dropdown">
            <button type="button" class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-grid"></i> <?= et('Más acciones') ?></button>
            <ul class="dropdown-menu dropdown-menu-end ficha-mas">
                <?php $primero = true; foreach ($grupos as $tit => $items): ?>
                    <?php if (!$primero): ?><li><hr class="dropdown-divider"></li><?php endif; $primero = false; ?>
                    <li><h6 class="dropdown-header"><?= e($tit) ?></h6></li>
                    <?php foreach ($items as [$mUrl, $ic, $lbl]): ?>
                    <li><a class="dropdown-item" href="<?= e($mUrl) ?>"><i class="bi <?= $ic ?> me-2"></i><?= e($lbl) ?></a></li>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/pacientes/edit?id=<?= $id ?>" class="btn btn-light btn-icon" title="<?= e(t('Editar datos')) ?>" aria-label="<?= e(t('Editar datos')) ?>"><i class="bi bi-pencil"></i></a>
    </div>
</div>

<?php /* Resumen rápido de la ficha: lo que se pregunta al abrir un expediente. */
$__t = (int) tenant_id();
$__ult = null; $__prox = null; $__saldo = 0.0;
try {
    $q = db()->prepare("SELECT MAX(DATE(fecha)) FROM consultas WHERE consultorio_id = ? AND paciente_id = ?"); $q->execute([$__t, $id]); $__ult = $q->fetchColumn() ?: null;
    $q = db()->prepare("SELECT fecha, hora FROM citas WHERE consultorio_id = ? AND paciente_id = ? AND estado IN ('programada','confirmada') AND fecha >= CURDATE() ORDER BY fecha, hora LIMIT 1");
    $q->execute([$__t, $id]); $__prox = $q->fetch() ?: null;
    if (modulo_activo('facturacion')) { $q = db()->prepare("SELECT COALESCE(SUM(" . sql_saldo_factura() . "),0) FROM facturas f WHERE consultorio_id = ? AND paciente_id = ? AND estado = 'pendiente'"); $q->execute([$__t, $id]); $__saldo = (float) $q->fetchColumn(); }
} catch (Throwable $e) {}
$__est = [
    [t('Consultas'), number_format(ui_cuenta("SELECT COUNT(*) FROM consultas WHERE consultorio_id = ? AND paciente_id = ?", [$__t, $id])), 'bi-clipboard2-pulse', 'var(--brand)'],
    [t('Última visita'), $__ult ? fmt_fecha($__ult) : '—', 'bi-clock-history', '#6366f1'],
    [t('Próxima cita'), $__prox ? fmt_fecha($__prox['fecha']) . ' · ' . fmt_hora($__prox['hora']) : t('Sin agendar'), 'bi-calendar-check', '#0d9488',
        $__prox ? null : BASE_URL . '/citas/create?paciente_id=' . $id],
];
if (modulo_activo('facturacion')) $__est[] = [t('Por cobrar'), fmt_money($__saldo), 'bi-wallet2', $__saldo > 0 ? '#f59e0b' : '#16a34a', null, $__saldo > 0];
echo ui_stats($__est); ?>

<?php /* Cuestionarios previos que respondió el paciente (los sin revisar, destacados). */
require_once __DIR__ . '/../includes/cuestionarios.php';
foreach (cuest_pendientes_paciente($id) as $__cr): ?>
<div class="alert <?= $__cr['revisado_en'] ? 'alert-light border' : 'alert-info' ?> small py-2 d-flex flex-wrap gap-2 align-items-center">
    <i class="bi bi-clipboard2-pulse"></i>
    <span><b><?= e($__cr['nombre']) ?></b> · <?= et('respondido antes de su cita del') ?> <?= e(fmt_fecha($__cr['fecha'])) ?> <?= fmt_hora($__cr['hora']) ?><?= $__cr['revisado_en'] ? '' : ' · <b>' . et('por revisar') . '</b>' ?></span>
    <a href="<?= BASE_URL ?>/cuestionarios/ver?id=<?= (int) $__cr['id'] ?>" class="ms-auto"><?= $__cr['revisado_en'] ? et('Ver respuestas') : et('Revisar') ?></a>
</div>
<?php if ($__cr['revisado_en']) break; endforeach; ?>

<?php /* Resumen clínico: lo primero son las ALERGIAS, a propósito. Es el dato
         que, si se pasa por alto, hace daño de verdad. */ ?>
<?php asegurar_identificacion(); if (!es_veterinaria() && array_key_exists('consent_datos_en', $p) && empty($p['consent_datos_en'])): ?>
<div class="alert alert-light border small py-2 d-flex flex-wrap gap-2 align-items-center">
    <i class="bi bi-file-earmark-x text-danger"></i> <?= et('Falta registrar el consentimiento del paciente para el tratamiento de sus datos.') ?>
    <a href="<?= BASE_URL ?>/pacientes/edit?id=<?= $id ?>" class="ms-auto"><?= et('Registrar') ?></a>
</div>
<?php endif; ?>
<?php if (!es_veterinaria() && ($faltaId = paciente_faltantes_nom024($p))): ?>
<div class="alert alert-light border small py-2 d-flex flex-wrap gap-2 align-items-center">
    <i class="bi bi-person-vcard text-warning"></i> <?= et('Datos de identificación incompletos') ?>: <?= e(implode(', ', array_map('t', $faltaId))) ?>.
    <a href="<?= BASE_URL ?>/pacientes/edit?id=<?= $id ?>" class="ms-auto"><?= et('Completar') ?></a>
</div>
<?php endif; ?>
<div class="card mb-3 border-<?= $resumen['alergias'] ? 'danger' : '' ?>">
    <div class="card-body py-2">
        <?php if ($resumen['alergias']): ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 py-2 mb-2">
            <i class="bi bi-exclamation-triangle-fill fs-5"></i>
            <div><strong><?= et('ALERGIAS') ?>:</strong> <?= e($resumen['alergias']) ?></div>
        </div>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-3 align-items-center small">
            <?php if ($resumen['antecedentes']): ?>
                <span><i class="bi bi-clipboard-pulse text-brand"></i>
                    <span class="text-muted"><?= et('Antecedentes') ?>:</span> <?= e($resumen['antecedentes']) ?></span>
            <?php endif; ?>

            <?php foreach ($resumen['diagnosticos'] as $dx): ?>
                <span class="badge bg-secondary bg-opacity-25 text-body border">
                    <?= e($dx['diagnostico']) ?><?= (int) $dx['n'] > 1 ? ' ×' . (int) $dx['n'] : '' ?>
                </span>
            <?php endforeach; ?>

            <?php if ($resumen['vitales']): $v = $resumen['vitales']; ?>
                <span class="text-muted">
                    <i class="bi bi-heart-pulse"></i>
                    <?php if ($v['presion']): ?><?= e($v['presion']) ?> · <?php endif; ?>
                    <?php if ($v['peso']): ?><?= e($v['peso']) ?> kg<?php endif; ?>
                    <?php if ($resumen['imc']): ?> · IMC <?= e((string) ($resumen['imc']['valor'] ?? '')) ?><?php endif; ?>
                    <span class="opacity-75">(<?= fmt_fecha($v['fecha']) ?>)</span>
                </span>
            <?php endif; ?>

            <span class="ms-auto text-muted">
                <i class="bi bi-file-medical"></i> <?= (int) $resumen['consultas'] ?> <?= et('consultas') ?>
                <?php if ($resumen['ultima']): ?>
                    · <?= et('última') ?> <?= fmt_fecha($resumen['ultima']) ?>
                <?php endif; ?>
                <?php if ($resumen['proxima']): ?>
                    · <span class="text-success fw-semibold">
                        <i class="bi bi-calendar-check"></i> <?= et('próxima cita') ?>
                        <?= fmt_fecha($resumen['proxima']['fecha']) ?> <?= fmt_hora($resumen['proxima']['hora']) ?>
                      </span>
                <?php endif; ?>
            </span>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Ficha del paciente -->
    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-person-vcard text-brand"></i> <?= es_veterinaria() ? et('Datos del tutor') : et('Datos de contacto') ?></div>
            <ul class="list-group list-group-flush">
                <li class="list-group-item"><i class="bi bi-telephone me-2 text-muted"></i><?= e($p['telefono'] ?: '—') ?></li>
                <li class="list-group-item"><i class="bi bi-envelope me-2 text-muted"></i><?= e($p['email'] ?: '—') ?></li>
                <li class="list-group-item"><i class="bi bi-geo-alt me-2 text-muted"></i><?= e($p['direccion'] ?: '—') ?></li>
                <li class="list-group-item"><i class="bi bi-calendar me-2 text-muted"></i><?= fmt_fecha($p['fecha_nacimiento']) ?></li>
                <?php if (!empty($p['curp'])): ?><li class="list-group-item small"><span class="text-muted">CURP:</span> <?= e($p['curp']) ?></li><?php endif; ?>
                <?php if (!empty($p['rfc'])): ?><li class="list-group-item small"><span class="text-muted">RFC:</span> <?= e($p['rfc']) ?></li><?php endif; ?>
                <?php if (!empty($p['ine'])): ?><li class="list-group-item small"><span class="text-muted">INE:</span> <?= e($p['ine']) ?></li><?php endif; ?>
            </ul>
        </div>

        <?php if (!empty($p['contacto_nombre']) || !empty($p['contacto_telefono'])): ?>
        <div class="card mb-4">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-telephone-plus text-brand"></i> <?= et('Contacto de emergencia') ?></div>
            <div class="card-body">
                <div class="fw-semibold"><?= e($p['contacto_nombre'] ?: '—') ?>
                    <?php if (!empty($p['contacto_parentesco'])): ?><span class="text-muted fw-normal">· <?= e($p['contacto_parentesco']) ?></span><?php endif; ?>
                </div>
                <?php if (!empty($p['contacto_telefono'])): ?>
                <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $p['contacto_telefono'])) ?>"><i class="bi bi-telephone"></i> <?= e($p['contacto_telefono']) ?></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-clipboard2-pulse text-brand"></i> <?= et('Información clínica') ?></div>
            <div class="card-body">
                <?php
                $clin = [
                    'Alergias' => $p['alergias'], 'Enfermedades crónicas' => $p['enf_cronicas'] ?? '',
                    'Antecedentes personales' => $p['antecedentes'], 'Antecedentes familiares' => $p['antecedentes_familiares'] ?? '',
                    'Cirugías' => $p['cirugias'] ?? '', 'Vacunas' => $p['vacunas'] ?? '',
                    (es_veterinaria() ? 'Alimentación y desparasitación' : 'Hábitos') => $p['habitos'] ?? '', 'Notas' => $p['notas'],
                ];
                if (es_veterinaria()) unset($clin['Antecedentes familiares']);   // no aplica a una mascota
                foreach ($clin as $lbl => $val): ?>
                    <p class="mb-2"><strong><?= et($lbl) ?>:</strong><br><?= nl2br(e($val ?: '—')) ?></p>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if (modulo_activo('portal') && has_role('admin', 'medico', 'recepcion')): ?>
        <div class="card mt-4">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-person-lock text-brand"></i> <?= et('Portal del paciente') ?> <?= ayuda_btn('paciente.portal') ?></div>
            <div class="card-body">
                <?php if ($p['portal_activo']): ?>
                    <p class="mb-2"><span class="badge bg-success"><?= et('Activo') ?></span> <?= et('El paciente entra con su correo.') ?></p>
                <?php else: ?>
                    <p class="text-muted small mb-2"><?= et('Da acceso para que vea sus citas, recetas y estudios.') ?></p>
                <?php endif; ?>
                <?php if (!$p['email']): ?>
                    <div class="alert alert-warning py-2 small mb-2"><?= et('Agrega un correo al paciente para habilitar el portal.') ?></div>
                <?php endif; ?>
                <form method="post" class="row g-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="portal">
                    <input type="hidden" name="paciente_id" value="<?= $id ?>">
                    <div class="col-12">
                        <input type="text" name="portal_password" class="form-control form-control-sm" autocomplete="new-password"
                               placeholder="<?= $p['portal_activo'] ? et('Nueva contraseña') : et('Contraseña (mín. 6)') ?>" <?= !$p['email'] ? 'disabled' : '' ?>>
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button class="btn btn-sm btn-primary" <?= !$p['email'] ? 'disabled' : '' ?>>
                            <i class="bi bi-key"></i> <?= $p['portal_activo'] ? et('Cambiar contraseña') : et('Activar acceso') ?>
                        </button>
                        <?php if ($p['portal_activo']): ?>
                        <button name="sub" value="desactivar" class="btn btn-sm btn-outline-danger"><?= et('Desactivar') ?></button>
                        <?php endif; ?>
                    </div>
                    <div class="col-12"><small class="text-muted"><?= et('Correo:') ?> <?= e($p['email'] ?: '—') ?> · <a href="<?= BASE_URL ?>/portal/login" target="_blank"><?= et('Abrir portal') ?></a></small></div>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Expediente / citas -->
    <div class="col-lg-8">
        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-exp"><i class="bi bi-file-medical"></i> <?= et('Expediente') ?> (<?= $totCons ?>)</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-meds"><i class="bi bi-capsule"></i> <?= et('Medicamentos') ?> (<?= count($medsActivos) ?>)</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-archivos"><i class="bi bi-paperclip"></i> <?= et('Archivos') ?> (<?= count($archivos) ?>)</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-citas"><i class="bi bi-calendar-check"></i> <?= et('Citas') ?> (<?= count($citas) ?>)</button></li>
            <?php if (modulo_activo('documentos')): ?>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-docs"><i class="bi bi-file-earmark-medical"></i> <?= et('Documentos') ?> (<?= count($documentos) ?>)</button></li>
            <?php endif; ?>
            <?php if (modulo_activo('optica') && giro_aplica('optica')): ?>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-grad"><i class="bi bi-eyeglasses"></i> <?= et('Graduaciones') ?> (<?= count($graduaciones) ?>)</button></li>
            <?php endif; ?>
        </ul>

        <div class="tab-content">
            <!-- Expediente -->
            <div class="tab-pane fade show active" id="tab-exp">

                <?php if ($resVert): ?>
                <div class="row g-2 mb-3">
                    <?php foreach ($resVert as $rv): ?>
                    <div class="col-sm-6 col-xl-4">
                        <a href="<?= BASE_URL . e($rv['url']) ?>" class="text-decoration-none">
                            <div class="card h-100 border-0" style="background:color-mix(in srgb, <?= $rv['color'] ?> 8%, transparent)">
                                <div class="card-body d-flex align-items-center gap-2 py-2">
                                    <i class="bi <?= e($rv['icon']) ?>" style="color:<?= $rv['color'] ?>;font-size:1.3rem"></i>
                                    <div class="min-w-0">
                                        <div class="small fw-semibold text-body" style="line-height:1.1"><?= e($rv['label']) ?></div>
                                        <div class="small text-muted text-truncate"><?= e($rv['value']) ?></div>
                                    </div>
                                </div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php
                /* Signos vitales: gráficas de evolución. Solo si hay datos. */
                $vsColores = [
                    'peso'=>['Peso','kg','#2563eb'], 'imc'=>['IMC','','#7c3aed'],
                    'ta'=>['Presión arterial','mmHg','#ef4444'], 'glucosa'=>['Glucosa','mg/dL','#f59e0b'],
                    'fc'=>['Frecuencia cardiaca','lpm','#ec4899'], 'spo2'=>['Saturación','%','#0ea5e9'],
                    'temp'=>['Temperatura','°C','#10b981'],
                ];
                $vsPayload = [];
                if ($vsHas('peso')) $vsPayload['peso'] = ['ds'=>[['label'=>t('Peso'),'data'=>$vsSeries['peso'],'color'=>'#2563eb']]];
                if ($vsHas('imc'))  $vsPayload['imc']  = ['ds'=>[['label'=>'IMC','data'=>$vsSeries['imc'],'color'=>'#7c3aed']]];
                if ($vsHas('sistolica')) $vsPayload['ta'] = ['ds'=>[
                        ['label'=>t('Sistólica'),'data'=>$vsSeries['sistolica'],'color'=>'#ef4444'],
                        ['label'=>t('Diastólica'),'data'=>$vsSeries['diastolica'],'color'=>'#f59e0b']]];
                if ($vsHas('glucosa')) $vsPayload['glucosa'] = ['ds'=>[['label'=>t('Glucosa'),'data'=>$vsSeries['glucosa'],'color'=>'#f59e0b']]];
                if ($vsHas('fc'))   $vsPayload['fc']   = ['ds'=>[['label'=>'FC','data'=>$vsSeries['fc'],'color'=>'#ec4899']]];
                if ($vsHas('spo2')) $vsPayload['spo2'] = ['ds'=>[['label'=>'SpO₂','data'=>$vsSeries['spo2'],'color'=>'#0ea5e9']]];
                if ($vsHas('temperatura')) $vsPayload['temp'] = ['ds'=>[['label'=>t('Temp'),'data'=>$vsSeries['temperatura'],'color'=>'#10b981']]];
                ?>
                <?php if ($vsAny): ?>
                <div class="card mb-4">
                    <div class="card-header bg-white d-flex justify-content-between align-items-center">
                        <span class="fw-semibold"><i class="bi bi-activity text-brand"></i> <?= et('Signos vitales · evolución') ?></span>
                        <button class="btn btn-sm btn-link text-decoration-none p-0" data-bs-toggle="collapse" data-bs-target="#vsCharts"><?= et('Mostrar/ocultar') ?></button>
                    </div>
                    <div class="collapse show" id="vsCharts">
                        <div class="card-body">
                            <?php /* Una tarjeta por signo: valor actual, variación contra la
                                     consulta anterior, estado y la curva de su evolución. */ ?>
                            <div class="vs-grid">
                                <?php foreach ($vsPayload as $key => $_): [$tit,$uni,$col] = $vsColores[$key]; ?>
                                <div class="vs-tile" style="--vc:<?= e($col) ?>">
                                    <div class="vs-head">
                                        <span class="vs-tit"><?= e($tit) ?></span>
                                        <span class="vs-est" id="vsEst_<?= e($key) ?>" hidden></span>
                                    </div>
                                    <div class="vs-val"><span id="vsVal_<?= e($key) ?>">—</span> <?php if ($uni): ?><small><?= e($uni) ?></small><?php endif; ?>
                                        <span class="vs-delta" id="vsDel_<?= e($key) ?>"></span></div>
                                    <div class="vs-chart"><canvas id="vsChart_<?= e($key) ?>"></canvas></div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php /* Buscar dentro del expediente: en uno de años, encontrar
                         "¿cuándo le receté amoxicilina?" a ojo es imposible. */ ?>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <form class="d-flex gap-2 flex-grow-1" method="get" style="max-width:420px">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <input type="search" name="q" class="form-control form-control-sm" value="<?= e($qExp) ?>"
                               placeholder="<?= e(t('Buscar en el expediente: síntoma, diagnóstico, medicamento…')) ?>">
                        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-search"></i></button>
                        <?php if ($qExp !== ''): ?>
                            <a href="<?= BASE_URL ?>/pacientes/ver?id=<?= $id ?>" class="btn btn-sm btn-link px-1"><?= et('Limpiar') ?></a>
                        <?php endif; ?>
                    </form>
                    <?php if (has_role('medico', 'admin')): ?>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php if (modulo_activo('documentos')): ?>
                        <a href="<?= BASE_URL ?>/documentos/nuevo?paciente_id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-file-earmark-medical"></i> <?= et('Documento') ?>
                        </a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>/consentimientos/nuevo?paciente_id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-vector-pen"></i> <?= et('Consentimiento') ?>
                        </a>
                        <?php /* Herramientas clínicas por especialidad, agrupadas para no saturar. */ ?>
                        <div class="dropdown">
                            <button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-clipboard2-pulse"></i> <?= et('Especialidad') ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <?php if (giro_muestra_especialidad('mapacorporal')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/mapacorporal/index?paciente_id=<?= $id ?>"><i class="bi bi-person-bounding-box me-2"></i><?= et('Mapa corporal') ?></a></li><?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <?php /* Los módulos de especialidad son del plan Profesional en adelante.
                                         Sin este gate un consultorio Básico los veía y los usaba completos. */ ?>
                                <?php if (modulo_activo('especialidades')): ?>
                                <?php if (strncasecmp((string) ($p['sexo'] ?? ''), 'F', 1) === 0): ?>
                                <?php if (giro_muestra_especialidad('prenatal')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/prenatal/index?paciente_id=<?= $id ?>"><i class="bi bi-gender-female me-2"></i><?= et('Control prenatal') ?></a></li><?php endif; ?>
                                <?php endif; ?>
                                <?php if (giro_muestra_especialidad('nutricion')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/nutricion/index?paciente_id=<?= $id ?>"><i class="bi bi-egg-fried me-2"></i><?= et('Nutrición') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('cardiologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/cardiologia/index?paciente_id=<?= $id ?>"><i class="bi bi-heart-pulse me-2"></i><?= et('Cardiología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('dermatologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/dermatologia/index?paciente_id=<?= $id ?>"><i class="bi bi-bandaid me-2"></i><?= et('Dermatología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('psicologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/psicologia/index?paciente_id=<?= $id ?>"><i class="bi bi-chat-heart me-2"></i><?= et('Psicología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('psiquiatria')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/psiquiatria/index?paciente_id=<?= $id ?>"><i class="bi bi-person-heart me-2"></i><?= et('Psiquiatría') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('oftalmologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/oftalmologia/index?paciente_id=<?= $id ?>"><i class="bi bi-eye me-2"></i><?= et('Oftalmología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('traumatologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/traumatologia/index?paciente_id=<?= $id ?>"><i class="bi bi-bandaid-fill me-2"></i><?= et('Traumatología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('fisioterapia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/fisioterapia/index?paciente_id=<?= $id ?>"><i class="bi bi-person-walking me-2"></i><?= et('Fisioterapia') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('cirugia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/cirugia/index?paciente_id=<?= $id ?>"><i class="bi bi-scissors me-2"></i><?= et('Cirugía general') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('urologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/urologia/index?paciente_id=<?= $id ?>"><i class="bi bi-droplet-half me-2"></i><?= et('Urología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('otorrino')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/otorrino/index?paciente_id=<?= $id ?>"><i class="bi bi-ear me-2"></i><?= et('Otorrinolaringología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('gastroenterologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/gastroenterologia/index?paciente_id=<?= $id ?>"><i class="bi bi-clipboard2-pulse me-2"></i><?= et('Gastroenterología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('neumologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/neumologia/index?paciente_id=<?= $id ?>"><i class="bi bi-lungs me-2"></i><?= et('Neumología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('endocrinologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/endocrinologia/index?paciente_id=<?= $id ?>"><i class="bi bi-activity me-2"></i><?= et('Endocrinología') ?></a></li><?php endif; ?>
                                <?php if (giro_muestra_especialidad('estetica')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/estetica/index?paciente_id=<?= $id ?>"><i class="bi bi-magic me-2"></i><?= et('Medicina estética') ?></a></li><?php endif; ?>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <?php if (modulo_activo('optica') && giro_aplica('optica')): ?>
                                <?php if (giro_muestra_especialidad('optica')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/optica/graduacion?paciente_id=<?= $id ?>"><i class="bi bi-eyeglasses me-2"></i><?= et('Óptica (graduación)') ?></a></li><?php endif; ?>
                                <?php endif; ?>
                                <?php if (modulo_activo('laboratorio')): ?>
                                <?php if (giro_muestra_especialidad('laboratorio')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/laboratorio/orden?paciente_id=<?= $id ?>"><i class="bi bi-eyedropper me-2"></i><?= et('Laboratorio (orden)') ?></a></li><?php endif; ?>
                                <?php endif; ?>
                                <?php if (modulo_activo('imagenologia')): ?>
                                <?php if (giro_muestra_especialidad('imagenologia')): ?><li><a class="dropdown-item" href="<?= BASE_URL ?>/imagenologia/estudio?paciente_id=<?= $id ?>"><i class="bi bi-soundwave me-2"></i><?= et('Ultrasonido (estudio)') ?></a></li><?php endif; ?>
                                <?php endif; ?>
                            </ul>
                        </div>
                        <a href="<?= BASE_URL ?>/expediente/imprimir?id=<?= $id ?>" target="_blank" class="btn btn-outline-secondary btn-sm" title="<?= e(t('Imprimir expediente o resumen clínico')) ?>"><i class="bi bi-printer"></i></a>
                        <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#formConsulta">
                            <i class="bi bi-plus-lg"></i> <?= et('Nueva consulta') ?>
                        </button>
                        <?= ayuda_btn('paciente.consulta') ?>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($qExp !== ''): ?>
                <div class="alert alert-info py-2 small">
                    <i class="bi bi-search"></i>
                    <?= count($cons) ?> <?= et('de') ?> <?= $totCons ?> <?= et('consultas coinciden con') ?>
                    <strong><?= e($qExp) ?></strong>.
                </div>
                <?php endif; ?>

                <?php if ($consents): ?>
                <div class="mb-3">
                    <div class="small text-muted mb-1"><i class="bi bi-vector-pen"></i> <?= et('Consentimientos firmados') ?></div>
                    <?php foreach ($consents as $cs): ?>
                        <a href="<?= BASE_URL ?>/consentimientos/ver?id=<?= (int) $cs['id'] ?>" target="_blank" rel="noopener"
                           class="badge text-bg-light border text-decoration-none me-1 mb-1" title="<?= e(fmt_fecha($cs['creado_en'])) ?>">
                            <i class="bi bi-file-earmark-check"></i> <?= e($cs['titulo']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if (has_role('medico', 'admin')): ?>
                <div class="collapse mb-4" id="formConsulta">
                    <div class="card card-body">
                        <form method="post" enctype="multipart/form-data">
                            <?= csrf_field() ?>
                            <input type="hidden" name="accion" value="consulta">
                            <input type="hidden" name="paciente_id" value="<?= $id ?>">
                            <?php if ($plantillas): ?>
                            <div class="d-flex align-items-center gap-2 mb-3">
                                <label class="form-label mb-0 small text-muted"><i class="bi bi-file-earmark-text"></i> <?= et('Plantilla:') ?></label>
                                <select id="selPlantilla" class="form-select form-select-sm" style="max-width:280px">
                                    <option value=""><?= et('— ninguna —') ?></option>
                                    <?php
                                    $espGrp = '__x__';
                                    foreach ($plantillas as $i => $pl):
                                        $espPl = $pl['especialidad'] ?? '';
                                        if ($espPl !== $espGrp) {
                                            if ($espGrp !== '__x__') echo '</optgroup>';
                                            echo '<optgroup label="' . e($espPl !== '' ? $espPl : t('General')) . '">';
                                            $espGrp = $espPl;
                                        }
                                    ?><option value="<?= $i ?>"><?= e($pl['nombre']) ?></option><?php
                                    endforeach;
                                    if ($espGrp !== '__x__') echo '</optgroup>';
                                    ?>
                                </select>
                                <a href="<?= BASE_URL ?>/plantillas/index" class="small text-decoration-none"><?= et('Gestionar') ?></a>
                            </div>
                            <?php else: ?>
                            <div class="mb-2 small"><a href="<?= BASE_URL ?>/plantillas/index" class="text-decoration-none"><i class="bi bi-file-earmark-text"></i> <?= et('Crear plantillas de consulta') ?></a></div>
                            <?php endif; ?>
                            <?php if (ia_disponible() && has_role('medico', 'admin')): ?>
                            <?php /* Atajo, no sustituto: la IA rellena los campos y el médico
                                     los revisa y firma. Se puede capturar todo a mano igual. */ ?>
                            <div class="border rounded p-3 mb-3" style="background:rgba(127,127,127,.06)">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                    <span class="fw-semibold small">
                                        <i class="bi bi-stars text-brand"></i> <?= et('Dicta o pega tus notas y la IA las acomoda') ?> <?= ayuda_btn('paciente.ia') ?>
                                    </span>
                                    <span class="small text-muted" id="iaRestantes">
                                        <?= (int) ia_restantes() ?> <?= et('de este mes') ?>
                                    </span>
                                </div>
                                <textarea id="iaTexto" class="form-control mb-2" rows="3" maxlength="20000"
                                          placeholder="<?= e(t('Ej. Paciente refiere dolor abdominal de tres días, TA 120/80, abdomen blando, sin datos de irritación peritoneal. Probable gastritis. Omeprazol 20 mg cada 24 horas por 14 días.')) ?>"></textarea>
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="iaDictar">
                                        <i class="bi bi-mic"></i> <?= et('Dictar') ?>
                                    </button>
                                    <button type="button" class="btn btn-sm btn-primary" id="iaAcomodar">
                                        <i class="bi bi-magic"></i> <?= et('Acomodar en los campos') ?>
                                    </button>
                                    <span class="small text-muted" id="iaAviso"></span>
                                </div>
                                <div class="form-text mt-2">
                                    <i class="bi bi-shield-exclamation"></i>
                                    <?= et('Revisa siempre lo que rellene: la consulta la firmas tú.') ?>
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label"><?= et('Motivo de consulta') ?></label>
                                    <input type="text" name="motivo" class="form-control">
                                </div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Peso (kg)') ?></label><input type="number" step="0.01" min="0" name="peso" class="form-control"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Estatura (cm)') ?></label><input type="number" step="0.01" min="0" name="estatura" class="form-control" placeholder="<?= e(t('Ej. 172')) ?>"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Presión') ?></label><input type="text" name="presion" class="form-control" placeholder="120/80"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Temp. (°C)') ?></label><input type="number" step="0.1" min="0" name="temperatura" class="form-control"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Glucosa (mg/dL)') ?></label><input type="number" step="0.1" min="0" name="glucosa" class="form-control"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Frec. cardiaca (lpm)') ?></label><input type="number" min="0" name="frecuencia_cardiaca" class="form-control"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Saturación (%)') ?></label><input type="number" min="0" max="100" name="saturacion" class="form-control"></div>
                                <div class="col-6 col-md-3"><label class="form-label"><?= et('Frec. respiratoria (rpm)') ?></label><input type="number" min="0" name="frecuencia_respiratoria" class="form-control"></div>
                                <div class="col-md-6"><label class="form-label"><?= et('Exploración') ?></label><textarea name="exploracion" class="form-control" rows="2"></textarea></div>
                                <div class="col-md-6"><label class="form-label"><?= et('Diagnóstico') ?></label><textarea name="diagnostico" class="form-control" rows="2"></textarea></div>
                                <div class="col-md-6"><label class="form-label"><?= et('Tratamiento') ?></label><textarea name="tratamiento" class="form-control" rows="2"></textarea></div>
                                <div class="col-md-6"><label class="form-label"><?= et('Receta') ?></label><textarea name="receta" class="form-control" rows="2"></textarea></div>
                                <div class="col-md-6"><label class="form-label"><?= et('Pronóstico') ?></label>
                                    <input type="text" name="pronostico" class="form-control" list="dlPronostico" placeholder="<?= e(t('Bueno, reservado, malo para la función…')) ?>">
                                    <datalist id="dlPronostico"><?php foreach (['Bueno para la vida y la función', 'Bueno', 'Favorable', 'Reservado a evolución', 'Malo'] as $op): ?><option value="<?= e(t($op)) ?>"><?php endforeach; ?></datalist></div>
                                <div class="col-12"><label class="form-label"><?= et('Notas') ?></label><textarea name="notas" class="form-control" rows="2"></textarea></div>
                                <div class="col-md-7">
                                    <label class="form-label"><?= et('Adjuntar archivo') ?> <span class="text-muted fw-normal"><?= et('(opcional)') ?></span></label>
                                    <input type="file" name="archivo" class="form-control">
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label"><?= et('Descripción del archivo') ?></label>
                                    <input type="text" name="descripcion" class="form-control" maxlength="255" placeholder="<?= et('Ej. Estudio de laboratorio') ?>">
                                </div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-3">
                                <small class="text-muted"><?= et('Adjunto: PDF, imagen, Word, Excel o texto. Máx.') ?> <?= fmt_bytes(archivo_max_bytes()) ?>.</small>
                                <button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= et('Guardar consulta') ?></button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php if ($plantillas): ?>
                <script>
                (function () {
                    var P = <?= json_encode(array_map(fn($pl) => [
                        'motivo'=>$pl['motivo'],'exploracion'=>$pl['exploracion'],'diagnostico'=>$pl['diagnostico'],
                        'tratamiento'=>$pl['tratamiento'],'receta'=>$pl['receta'],'notas'=>$pl['notas'],
                    ], $plantillas), JSON_UNESCAPED_UNICODE) ?>;
                    var sel = document.getElementById('selPlantilla');
                    var box = document.getElementById('formConsulta');
                    if (!sel || !box) return;
                    sel.addEventListener('change', function () {
                        var p = P[this.value]; if (!p) return;
                        Object.keys(p).forEach(function (k) {
                            var el = box.querySelector('[name="' + k + '"]');
                            if (el && p[k] != null && p[k] !== '') el.value = p[k];
                        });
                    });
                })();
                </script>
                <?php endif; ?>
                <?php endif; ?>

                <?php if (ia_disponible() && has_role('medico', 'admin')): ?>
                <script>
                (function () {
                    var caja      = document.getElementById('formConsulta');
                    var texto     = document.getElementById('iaTexto');
                    var btn       = document.getElementById('iaAcomodar');
                    var btnDictar = document.getElementById('iaDictar');
                    var aviso     = document.getElementById('iaAviso');
                    var restantes = document.getElementById('iaRestantes');
                    if (!caja || !texto || !btn) return;

                    function decir(msg, clase) {
                        aviso.textContent = msg || '';
                        aviso.className = 'small ' + (clase || 'text-muted');
                    }

                    /* Dictado: lo transcribe el NAVEGADOR, no el servidor. Es gratis y
                       el audio nunca sale de la máquina del médico; a la API solo viaja
                       el texto. Chrome y Edge lo traen; en el resto el botón no aparece. */
                    var Reco = window.SpeechRecognition || window.webkitSpeechRecognition;
                    if (Reco && btnDictar) {
                        var reco = new Reco();
                        reco.lang = 'es-MX';
                        reco.continuous = true;
                        reco.interimResults = false;
                        var grabando = false;

                        btnDictar.classList.remove('d-none');
                        btnDictar.addEventListener('click', function () {
                            if (grabando) { reco.stop(); return; }
                            try { reco.start(); } catch (e) { return; }
                        });
                        reco.addEventListener('start', function () {
                            grabando = true;
                            btnDictar.className = 'btn btn-sm btn-danger';
                            btnDictar.innerHTML = '<i class="bi bi-stop-fill"></i> <?= e(t('Detener')) ?>';
                            decir('<?= e(t('Escuchando…')) ?>');
                        });
                        reco.addEventListener('end', function () {
                            grabando = false;
                            btnDictar.className = 'btn btn-sm btn-outline-secondary';
                            btnDictar.innerHTML = '<i class="bi bi-mic"></i> <?= e(t('Dictar')) ?>';
                            decir('');
                        });
                        reco.addEventListener('result', function (ev) {
                            for (var i = ev.resultIndex; i < ev.results.length; i++) {
                                if (ev.results[i].isFinal) {
                                    texto.value += (texto.value ? ' ' : '') + ev.results[i][0].transcript.trim();
                                }
                            }
                        });
                        reco.addEventListener('error', function (ev) {
                            decir(ev.error === 'not-allowed'
                                ? '<?= e(t('Permite el micrófono para dictar.')) ?>'
                                : '<?= e(t('No se pudo usar el micrófono.')) ?>', 'text-danger');
                        });
                    }

                    btn.addEventListener('click', function () {
                        if (texto.value.trim().length < 20) {
                            decir('<?= e(t('Escribe o dicta un poco más.')) ?>', 'text-warning-emphasis');
                            return;
                        }
                        btn.disabled = true;
                        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> <?= e(t('Acomodando…')) ?>';
                        decir('');

                        var datos = new FormData();
                        datos.append('csrf', <?= json_encode($_SESSION['csrf'] ?? '') ?>);
                        datos.append('texto', texto.value);
                        datos.append('paciente_id', '<?= (int) $id ?>');

                        fetch('<?= BASE_URL ?>/ia/estructurar', { method: 'POST', body: datos })
                            .then(function (r) { return r.json(); })
                            .then(function (r) {
                                if (!r.ok) { decir(r.error || '<?= e(t('No se pudo procesar.')) ?>', 'text-danger'); return; }
                                /* Se rellena por .value, nunca interpolando en HTML: el texto
                                   viene de un modelo y no debe poder inyectar marcado. */
                                var puestos = 0;
                                Object.keys(r.campos || {}).forEach(function (k) {
                                    var el = caja.querySelector('[name="' + k + '"]');
                                    if (el && r.campos[k]) { el.value = r.campos[k]; puestos++; }
                                });
                                decir(puestos
                                    ? '<?= e(t('Listo. Revísalo antes de guardar.')) ?>'
                                    : '<?= e(t('No se encontró información para los campos.')) ?>',
                                    puestos ? 'text-success' : 'text-warning-emphasis');
                                if (restantes && typeof r.restantes === 'number') {
                                    restantes.textContent = r.restantes + ' <?= e(t('de este mes')) ?>';
                                }
                            })
                            .catch(function () { decir('<?= e(t('Falló la conexión.')) ?>', 'text-danger'); })
                            .finally(function () {
                                btn.disabled = false;
                                btn.innerHTML = '<i class="bi bi-magic"></i> <?= e(t('Acomodar en los campos')) ?>';
                            });
                    });
                })();
                </script>
                <?php endif; ?>

                <?php if (!$cons): ?>
                    <p class="text-muted text-center py-4"><?= et('Sin consultas registradas.') ?></p>
                <?php else: foreach ($cons as $c): ?>
                    <div class="card mb-3">
                        <div class="card-header bg-white d-flex justify-content-between">
                            <span class="fw-semibold"><i class="bi bi-file-medical text-brand"></i> <?= fmt_fecha($c['fecha']) ?> · <?= date('H:i', strtotime($c['fecha'])) ?></span>
                            <span class="text-muted small d-flex align-items-center gap-2 flex-wrap justify-content-end"><?= ece_insignias($c) ?> <?= e($c['med_nombre']) ?></span>
                        </div>
                        <div class="card-body">
                            <?php if ($c['motivo']): ?><p class="mb-2"><strong><?= et('Motivo:') ?></strong> <?= e($c['motivo']) ?></p><?php endif; ?>
                            <?php
                            $vitales = array_filter([
                                $c['peso'] ? t('Peso') . ": {$c['peso']} kg" : null,
                                $c['estatura'] ? t('Estatura') . ': ' . fmt_estatura($c['estatura']) : null,
                                $c['presion'] ? t('PA') . ": {$c['presion']}" : null,
                                $c['temperatura'] ? t('Temp') . ": {$c['temperatura']} °C" : null,
                                !empty($c['glucosa']) ? t('Glucosa') . ": {$c['glucosa']} mg/dL" : null,
                                !empty($c['frecuencia_cardiaca']) ? 'FC: ' . $c['frecuencia_cardiaca'] . ' lpm' : null,
                                !empty($c['saturacion']) ? 'SpO₂: ' . $c['saturacion'] . '%' : null,
                                !empty($c['frecuencia_respiratoria']) ? 'FR: ' . $c['frecuencia_respiratoria'] . ' rpm' : null,
                            ]);
                            if ($vitales): ?>
                                <p class="mb-2"><span class="badge bg-light text-dark border me-1"><?= implode('</span> <span class="badge bg-light text-dark border me-1">', array_map('e', $vitales)) ?></span></p>
                            <?php endif; ?>
                            <div class="row">
                                <?php foreach (['exploracion'=>'Exploración','diagnostico'=>'Diagnóstico','tratamiento'=>'Tratamiento','receta'=>'Receta','pronostico'=>'Pronóstico'] as $k=>$lbl):
                                    if (!empty($c[$k])): ?>
                                    <div class="col-md-6 mb-2"><strong><?= et($lbl) ?>:</strong><br><?= nl2br(e($c[$k])) ?></div>
                                <?php endif; endforeach; ?>
                            </div>
                            <?php if ($c['notas']): ?><p class="mb-2 text-muted"><small><?= nl2br(e($c['notas'])) ?></small></p><?php endif; ?>
                            <?php if (!empty($archivos_por_consulta[$c['id']])): ?>
                            <div class="mt-2 pt-2 border-top">
                                <?php foreach ($archivos_por_consulta[$c['id']] as $a): ?>
                                <a href="<?= BASE_URL ?>/pacientes/archivo?id=<?= $a['id'] ?>" class="badge text-bg-light border text-decoration-none me-1" title="<?= e($a['descripcion'] ?: $a['nombre_original']) ?>">
                                    <i class="bi <?= archivo_icono($a['nombre_original']) ?>"></i> <?= e($a['nombre_original']) ?>
                                </a>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                            <?php foreach ($aclaraciones[(int) $c['id']] ?? [] as $ac): ?>
                            <div class="mt-2 p-2 rounded small" style="background:rgba(217,119,6,.08);border-left:3px solid #d97706">
                                <div class="fw-semibold"><i class="bi bi-chat-square-text"></i> <?= et('Nota aclaratoria') ?> · <?= e(fmt_fecha($ac['creado_en'])) ?> <?= e(date('H:i', strtotime($ac['creado_en']))) ?> · <?= e($ac['med_nombre'] ?? '') ?></div>
                                <?= nl2br(e($ac['texto'])) ?>
                            </div>
                            <?php endforeach; ?>
                            <?php if (has_role('medico', 'admin')): ?>
                            <div class="mt-2 pt-2 border-top d-flex flex-wrap gap-2 align-items-center small">
                                <?php if (empty($c['firma']) && (int) $c['medico_id'] === (int) $u['id']): ?>
                                    <?php if ($miEfirma): ?>
                                    <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#mFirmar" data-cid="<?= (int) $c['id'] ?>"><i class="bi bi-pen"></i> <?= et('Firmar con e.firma') ?></button>
                                    <?php else: ?>
                                    <a href="<?= BASE_URL ?>/usuarios/efirma" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pen"></i> <?= et('Configura tu e.firma para firmar') ?></a>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#acl<?= (int) $c['id'] ?>"><i class="bi bi-chat-square-text"></i> <?= et('Nota aclaratoria') ?></button>
                                <a href="<?= BASE_URL ?>/expediente/imprimir?id=<?= $id ?>&consulta=<?= (int) $c['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="bi bi-printer"></i> <?= et('Imprimir nota') ?></a>
                            </div>
                            <form method="post" class="collapse mt-2" id="acl<?= (int) $c['id'] ?>">
                                <?= csrf_field() ?><input type="hidden" name="accion" value="aclarar_consulta"><input type="hidden" name="consulta_id" value="<?= (int) $c['id'] ?>">
                                <textarea name="texto" class="form-control form-control-sm mb-1" rows="2" required placeholder="<?= e(t('Corrección o dato adicional. La nota original no se modifica.')) ?>"></textarea>
                                <button class="btn btn-sm btn-primary"><?= et('Agregar aclaración') ?></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
                <?php if ($miEfirma): ?>
                <div class="modal fade" id="mFirmar" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-sm"><form method="post" class="modal-content" autocomplete="off">
                    <?= csrf_field() ?><input type="hidden" name="accion" value="firmar_consulta"><input type="hidden" name="consulta_id" id="mFirmarId">
                    <div class="modal-header"><h5 class="modal-title"><i class="bi bi-pen"></i> <?= et('Firmar nota') ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <p class="small text-muted"><?= et('Se firmará con tu e.firma, certificado') ?> <code><?= e($miEfirma['no_cert']) ?></code>. <?= et('Después de firmar, la nota ya no puede cambiar.') ?></p>
                        <label class="form-label"><?= et('Contraseña de tu e.firma') ?></label>
                        <input type="password" name="efirma_pass" class="form-control" required autocomplete="new-password">
                    </div>
                    <div class="modal-footer"><button class="btn btn-success w-100"><i class="bi bi-pen"></i> <?= et('Firmar') ?></button></div>
                </form></div></div>
                <script>document.getElementById('mFirmar').addEventListener('show.bs.modal', function (e) { if (e.relatedTarget) document.getElementById('mFirmarId').value = e.relatedTarget.dataset.cid; });</script>
                <?php endif; ?>
            </div>

            <!-- Medicamentos actuales -->
            <div class="tab-pane fade" id="tab-meds">
                <?php if (has_role('medico', 'admin')): ?>
                <div class="card mb-3">
                    <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-circle text-brand"></i> <?= et('Agregar medicamento') ?></div>
                    <div class="card-body">
                        <form method="post" class="row g-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="accion" value="med_add">
                            <div class="col-md-4"><label class="form-label small"><?= et('Medicamento') ?> *</label><input type="text" name="med_nombre" class="form-control" required maxlength="160" placeholder="<?= e(t('Ej. Metformina 850 mg')) ?>"></div>
                            <div class="col-6 col-md-2"><label class="form-label small"><?= et('Dosis') ?></label><input type="text" name="med_dosis" class="form-control" maxlength="80" placeholder="1 tab"></div>
                            <div class="col-6 col-md-3"><label class="form-label small"><?= et('Frecuencia') ?></label><input type="text" name="med_frecuencia" class="form-control" maxlength="80" placeholder="<?= e(t('cada 12 h')) ?>"></div>
                            <div class="col-6 col-md-2"><label class="form-label small"><?= et('Vía') ?></label><input type="text" name="med_via" class="form-control" maxlength="40" placeholder="Oral"></div>
                            <div class="col-6 col-md-1"><label class="form-label small"><?= et('Inicio') ?></label><input type="date" name="med_inicio" class="form-control"></div>
                            <div class="col-md-10"><label class="form-label small"><?= et('Notas') ?></label><input type="text" name="med_notas" class="form-control" maxlength="255"></div>
                            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100"><i class="bi bi-check-lg"></i> <?= et('Agregar') ?></button></div>
                        </form>
                    </div>
                </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-header bg-white fw-semibold"><i class="bi bi-capsule text-brand"></i> <?= et('Medicamentos actuales') ?> <?= ayuda_btn('paciente.medicamentos') ?></div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead class="table-light"><tr><th><?= et('Medicamento') ?></th><th><?= et('Dosis') ?></th><th><?= et('Frecuencia') ?></th><th><?= et('Vía') ?></th><th><?= et('Desde') ?></th><th><?= et('Estado') ?></th><?php if (has_role('medico','admin')): ?><th></th><?php endif; ?></tr></thead>
                            <tbody>
                            <?php if (!$meds): ?>
                                <tr><td colspan="7" class="text-center text-muted py-4"><?= et('Sin medicamentos registrados.') ?></td></tr>
                            <?php else: foreach ($meds as $m): $act = (int) $m['activo'] === 1; ?>
                                <tr class="<?= $act ? '' : 'text-muted' ?>">
                                    <td class="fw-semibold"><?= e($m['nombre']) ?><?php if ($m['notas']): ?><div class="small text-muted fw-normal"><?= e($m['notas']) ?></div><?php endif; ?></td>
                                    <td><?= e($m['dosis'] ?: '—') ?></td>
                                    <td><?= e($m['frecuencia'] ?: '—') ?></td>
                                    <td><?= e($m['via'] ?: '—') ?></td>
                                    <td class="small"><?= $m['inicio'] ? e(fmt_fecha($m['inicio'])) : '—' ?></td>
                                    <td><?php if ($act): ?><span class="badge bg-success"><?= et('Activo') ?></span><?php else: ?><span class="badge bg-secondary"><?= et('Suspendido') ?><?= $m['suspendido_en'] ? ' ' . e(fmt_fecha($m['suspendido_en'])) : '' ?></span><?php endif; ?></td>
                                    <?php if (has_role('medico','admin')): ?>
                                    <td class="text-end">
                                        <?php if ($act): ?>
                                        <form method="post" class="m-0" onsubmit="return confirm('<?= e(t('¿Suspender este medicamento?')) ?>');">
                                            <?= csrf_field() ?><input type="hidden" name="accion" value="med_baja"><input type="hidden" name="med_id" value="<?= (int) $m['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" title="<?= e(t('Suspender')) ?>"><i class="bi bi-x-lg"></i></button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Archivos -->
            <div class="tab-pane fade" id="tab-archivos">
                <?php if (has_role('medico', 'admin')): ?>
                <div class="text-end mb-3">
                    <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#formArchivo">
                        <i class="bi bi-cloud-upload"></i> <?= et('Subir archivo') ?>
                    </button>
                    <?= ayuda_btn('paciente.archivos') ?>
                </div>
                <div class="collapse mb-4" id="formArchivo">
                    <div class="card card-body">
                        <form method="post" enctype="multipart/form-data">
                            <?= csrf_field() ?>
                            <input type="hidden" name="accion" value="subir_archivo">
                            <input type="hidden" name="paciente_id" value="<?= $id ?>">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label"><?= et('Archivo') ?></label>
                                    <input type="file" name="archivo" class="form-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label"><?= et('Descripción (opcional)') ?></label>
                                    <input type="text" name="descripcion" class="form-control" maxlength="255" placeholder="<?= et('Ej. Radiografía de tórax') ?>">
                                </div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-3">
                                <small class="text-muted"><?= et('PDF, imágenes, Word, Excel o texto. Máx.') ?> <?= fmt_bytes(archivo_max_bytes()) ?>.</small>
                                <button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= et('Subir') ?></button>
                            </div>
                        </form>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!$archivos): ?>
                    <p class="text-muted text-center py-4"><?= et('Sin archivos en el expediente.') ?></p>
                <?php else: ?>
                <div class="card">
                    <ul class="list-group list-group-flush">
                        <?php foreach ($archivos as $a):
                            $mime = $a['mime'] ?? '';
                            $previa = strpos($mime, 'image/') === 0 || $mime === 'application/pdf';
                        ?>
                        <li class="list-group-item d-flex align-items-center gap-3">
                            <i class="bi <?= archivo_icono($a['nombre_original']) ?> fs-3 text-brand"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="fw-semibold text-truncate"><?= e($a['nombre_original']) ?></div>
                                <small class="text-muted">
                                    <?php if ($a['descripcion']): ?><?= e($a['descripcion']) ?> · <?php endif; ?>
                                    <?= fmt_bytes($a['tamano']) ?> · <?= fmt_fecha($a['creado_en']) ?>
                                    <?php if ($a['sub_nombre']): ?> · <?= e($a['sub_nombre']) ?><?php endif; ?>
                                </small>
                            </div>
                            <div class="text-nowrap">
                                <?php if ($previa): ?>
                                <a href="<?= BASE_URL ?>/pacientes/archivo?id=<?= $a['id'] ?>&ver=1" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="<?= et('Ver') ?>"><i class="bi bi-eye"></i></a>
                                <?php endif; ?>
                                <a href="<?= BASE_URL ?>/pacientes/archivo?id=<?= $a['id'] ?>" class="btn btn-sm btn-outline-secondary" title="<?= et('Descargar') ?>"><i class="bi bi-download"></i></a>
                                <?php if (has_role('medico', 'admin')): ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('¿Eliminar este archivo? No se puede deshacer.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="accion" value="borrar_archivo">
                                    <input type="hidden" name="paciente_id" value="<?= $id ?>">
                                    <input type="hidden" name="archivo_id" value="<?= $a['id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger" title="<?= et('Eliminar') ?>"><i class="bi bi-trash"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
            </div>

            <!-- Citas -->
            <div class="tab-pane fade" id="tab-citas">
                <div class="card">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th><?= et('Fecha') ?></th><th><?= et('Hora') ?></th><th><?= et('Médico') ?></th><th><?= et('Motivo') ?></th><th><?= et('Estado') ?></th></tr></thead>
                            <tbody>
                            <?php if (!$citas): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4"><?= et('Sin citas.') ?></td></tr>
                            <?php else: foreach ($citas as $c): ?>
                                <tr>
                                    <td><?= fmt_fecha($c['fecha']) ?></td>
                                    <td><?= fmt_hora($c['hora']) ?></td>
                                    <td class="small"><?= e($c['med_nombre']) ?></td>
                                    <td><?= e($c['motivo'] ?: '—') ?></td>
                                    <td><span class="badge bg-<?= estado_badge($c['estado']) ?>"><?= estado_label($c['estado']) ?></span></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php if (modulo_activo('documentos')): ?>
            <!-- Documentos clínicos -->
            <div class="tab-pane fade" id="tab-docs">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-muted small"><?= et('Constancias, justificantes, referencias y resúmenes emitidos.') ?></span>
                    <?php if (has_role('medico', 'admin')): ?>
                    <a href="<?= BASE_URL ?>/documentos/nuevo?paciente_id=<?= $id ?>" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-lg"></i> <?= et('Nuevo documento') ?>
                    </a>
                    <?php endif; ?>
                </div>
                <div class="card">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead><tr>
                                <th><?= et('Folio') ?></th>
                                <th><?= et('Fecha') ?></th>
                                <th><?= et('Documento') ?></th>
                                <th><?= et('Firma') ?></th>
                                <th class="text-end"><?= et('Acciones') ?></th>
                            </tr></thead>
                            <tbody>
                            <?php if (!$documentos): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4"><?= et('Sin documentos emitidos.') ?></td></tr>
                            <?php else: foreach ($documentos as $d): ?>
                                <tr>
                                    <td class="small fw-semibold"><?= e($d['folio']) ?></td>
                                    <td class="small text-muted"><?= fmt_fecha($d['fecha']) ?></td>
                                    <td><?= e($d['titulo']) ?></td>
                                    <td class="small text-muted"><?= e($d['medico_nombre'] ?: '—') ?></td>
                                    <td class="text-end">
                                        <a href="<?= BASE_URL ?>/documentos/imprimir?id=<?= (int) $d['id'] ?>" target="_blank"
                                           class="btn btn-sm btn-outline-secondary py-0" title="<?= e(t('Imprimir')) ?>">
                                            <i class="bi bi-printer"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (modulo_activo('optica') && giro_aplica('optica')): ?>
            <!-- Graduaciones (óptica) -->
            <div class="tab-pane fade" id="tab-grad">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-muted small">
                        <?= et('Cada revisión es una graduación nueva: el historial muestra cómo cambia la vista.') ?>
                    </span>
                    <a href="<?= BASE_URL ?>/optica/graduacion?paciente_id=<?= $id ?>" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-lg"></i> <?= et('Nueva graduación') ?>
                    </a>
                </div>
                <div class="card">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead><tr>
                                <th><?= et('Fecha') ?></th>
                                <th><?= et('Graduación') ?></th>
                                <th><?= et('Tipo') ?></th>
                                <th><?= et('Diagnóstico') ?></th>
                                <th class="text-end"></th>
                            </tr></thead>
                            <tbody>
                            <?php if (!$graduaciones): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">
                                    <?= et('Sin graduaciones registradas.') ?>
                                </td></tr>
                            <?php else: foreach ($graduaciones as $g): ?>
                                <tr>
                                    <td class="small"><?= fmt_fecha($g['fecha']) ?></td>
                                    <td class="small font-monospace"><?= e(optica_graduacion_resumen($g)) ?></td>
                                    <td class="small text-muted">
                                        <?= $g['tipo_lente'] ? et(optica_tipos_lente()[$g['tipo_lente']]) : '—' ?>
                                    </td>
                                    <td class="small text-muted"><?= e($g['diagnostico'] ?: '—') ?></td>
                                    <td class="text-end">
                                        <a href="<?= BASE_URL ?>/optica/trabajo?paciente_id=<?= $id ?>&graduacion_id=<?= (int) $g['id'] ?>"
                                           class="btn btn-sm btn-outline-primary py-0" title="<?= e(t('Armar el trabajo')) ?>">
                                            <i class="bi bi-bag-plus"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($vsAny): ?>
<style>
.vs-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 1rem; }
.vs-tile { border-radius: 16px; padding: 1rem 1rem .6rem; background: color-mix(in srgb, var(--vc) 6%, var(--bs-body-bg)); border: 1px solid color-mix(in srgb, var(--vc) 16%, transparent); }
.vs-head { display: flex; justify-content: space-between; align-items: center; gap: .5rem; }
.vs-tit { font-size: .8rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--vc); }
.vs-est { font-size: .7rem; font-weight: 700; padding: .15rem .55rem; border-radius: 999px; }
.vs-est.ok { background: rgba(34,197,94,.15); color: #15803d; } .vs-est.warn { background: rgba(245,158,11,.18); color: #b45309; } .vs-est.mal { background: rgba(239,68,68,.15); color: #b91c1c; }
.vs-val { font-size: 1.7rem; font-weight: 800; letter-spacing: -.03em; line-height: 1.15; margin-top: .2rem; font-variant-numeric: tabular-nums; }
.vs-val small { font-size: .8rem; font-weight: 600; opacity: .55; letter-spacing: 0; }
.vs-delta { font-size: .75rem; font-weight: 700; opacity: .65; margin-left: .3rem; }
.vs-chart { height: 110px; margin-top: .4rem; }
</style>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    var labels = <?= json_encode($vsLabels) ?>;
    var charts = <?= json_encode($vsPayload, JSON_UNESCAPED_UNICODE) ?>;
    var VET = <?= es_veterinaria() ? 'true' : 'false' ?>;
    var grid = 'rgba(127,127,127,.12)';
    var fmt = function (v) { return (Math.round(v * 10) / 10).toLocaleString('es-MX'); };
    var ultimos = function (arr) { var r = arr.filter(function (v) { return v !== null && v !== undefined; }); return [r[r.length - 1], r[r.length - 2]]; };

    /* Estado por signo (rangos de adulto; en veterinaria no aplican y no se muestran). */
    function estado(key, v, v2) {
        if (VET || v === undefined) return null;
        if (key === 'imc')  return v < 18.5 ? ['Bajo peso', 'warn'] : v < 25 ? ['Normal', 'ok'] : v < 30 ? ['Sobrepeso', 'warn'] : ['Obesidad', 'mal'];
        if (key === 'ta')   return (v >= 140 || v2 >= 90) ? ['Alta', 'mal'] : (v >= 130 || v2 >= 80) ? ['Elevada', 'warn'] : (v >= 120) ? ['Normal alta', 'warn'] : ['Normal', 'ok'];
        if (key === 'temp') return v >= 38 ? ['Fiebre', 'mal'] : v >= 37.5 ? ['Febrícula', 'warn'] : v < 35.5 ? ['Baja', 'warn'] : ['Normal', 'ok'];
        if (key === 'spo2') return v >= 95 ? ['Normal', 'ok'] : v >= 90 ? ['Baja', 'warn'] : ['Muy baja', 'mal'];
        if (key === 'fc')   return v > 100 ? ['Alta', 'warn'] : v < 60 ? ['Baja', 'warn'] : ['Normal', 'ok'];
        if (key === 'glucosa') return v >= 126 ? ['Alta', 'mal'] : v >= 100 ? ['Elevada', 'warn'] : v < 70 ? ['Baja', 'warn'] : ['Normal', 'ok'];
        return null;
    }

    Object.keys(charts).forEach(function (key) {
        var el = document.getElementById('vsChart_' + key);
        if (!el) return;
        var d0 = charts[key].ds[0], d1 = charts[key].ds[1];
        var u = ultimos(d0.data), u2 = d1 ? ultimos(d1.data) : [];

        // Valor actual y variación contra la consulta anterior
        document.getElementById('vsVal_' + key).textContent = u[0] === undefined ? '—' : fmt(u[0]) + (d1 && u2[0] !== undefined ? '/' + fmt(u2[0]) : '');
        if (u[0] !== undefined && u[1] !== undefined && u[0] !== u[1]) {
            var dl = u[0] - u[1];
            var del = document.getElementById('vsDel_' + key);
            del.innerHTML = '<i class="bi bi-arrow-' + (dl > 0 ? 'up' : 'down') + '-short"></i>' + fmt(Math.abs(dl));
        }
        var est = estado(key, u[0], u2[0]);
        if (est) { var eE = document.getElementById('vsEst_' + key); eE.textContent = est[0]; eE.className = 'vs-est ' + est[1]; eE.hidden = false; }

        // Eje con margen: un cambio pequeño no debe verse como un salto enorme
        var todos = [].concat(d0.data, d1 ? d1.data : []).filter(function (v) { return v !== null; });
        var mn = Math.min.apply(null, todos), mx = Math.max.apply(null, todos);
        var pad = Math.max((mx - mn) * 0.6, Math.abs(mx) * 0.03, 1);

        var ctx = el.getContext('2d');
        var ds = charts[key].ds.map(function (d, i) {
            var g = ctx.createLinearGradient(0, 0, 0, el.parentNode.clientHeight || 120);
            g.addColorStop(0, d.color + (i ? '22' : '44')); g.addColorStop(1, d.color + '00');
            return { label: d.label, data: d.data, borderColor: d.color, backgroundColor: g, fill: !i, tension: .4, spanGaps: true,
                     borderWidth: 2.5, pointRadius: function (c) { return c.dataIndex === d.data.length - 1 ? 4 : 0; },
                     pointBackgroundColor: d.color, pointBorderColor: '#fff', pointBorderWidth: 2, pointHoverRadius: 5 };
        });
        new Chart(el, { type: 'line', data: { labels: labels, datasets: ds },
            options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false },
                    tooltip: { backgroundColor: 'rgba(20,24,35,.92)', padding: 10, cornerRadius: 10, displayColors: ds.length > 1,
                               callbacks: { label: function (c) { return ' ' + c.dataset.label + ': ' + fmt(c.parsed.y); } } } },
                scales: { x: { display: labels.length > 1, grid: { display: false }, border: { display: false }, ticks: { maxTicksLimit: 4, font: { size: 10 }, color: '#94a3b8' } },
                          y: { suggestedMin: mn - pad, suggestedMax: mx + pad, grid: { color: grid }, border: { display: false },
                               ticks: { maxTicksLimit: 4, font: { size: 10 }, color: '#94a3b8', callback: function (v) { return fmt(v); } } } } } });
    });
})();
</script>
<?php endif; ?>

<!-- Vista previa del WhatsApp: el texto exacto que recibe el paciente, con
     las ligas activas para probar el portal y la confirmación de su cita. -->
<?php $waDig = preg_replace('/\D+/', '', (string) ($p['telefono'] ?? '')); ?>
<div class="modal fade" id="waPreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0" style="overflow:hidden">
            <div class="modal-header text-white" style="background:#075e54;border:0">
                <div>
                    <div class="fw-bold"><i class="bi bi-whatsapp"></i> <?= e($p['nombre'] . ' ' . $p['apellidos']) ?></div>
                    <div class="small" style="opacity:.8"><?= $waDig !== '' ? '+' . e((strlen($waDig) === 10 ? '52 ' : '') . $waDig) : e(t('Sin teléfono: no se puede enviar')) ?> · <?= et('vista previa') ?></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= e(t('Cerrar')) ?>"></button>
            </div>
            <div class="modal-body" style="background:#e5ddd5">
                <div class="ms-auto p-2 px-3 rounded-3 shadow-sm" style="background:#dcf8c6;max-width:92%;color:#111;font-size:.92rem;line-height:1.45;word-break:break-word">
                    <?= wa_vista_previa_html($waMsg) ?>
                    <div class="text-end" style="font-size:.7rem;color:#667781"><?= date('H:i') ?> ✓✓</div>
                </div>
                <div class="small mt-3" style="color:#54656f"><i class="bi bi-info-circle"></i> <?= et('Así lo recibe el paciente. Da clic en las ligas para probarlas: la de la cita abre su confirmación y la del portal, su acceso.') ?></div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="waCopyBtn"><i class="bi bi-clipboard"></i> <?= et('Copiar texto') ?></button>
                <?php if ($waUrl): ?><a class="btn btn-sm btn-success" target="_blank" rel="noopener" href="<?= e($waUrl) ?>"><i class="bi bi-whatsapp"></i> <?= et('Enviar') ?></a><?php endif; ?>
            </div>
        </div>
    </div>
</div>
<script>
document.getElementById('waCopyBtn').addEventListener('click', function () {
    var b = this, txt = <?= json_encode($waMsg, JSON_UNESCAPED_UNICODE) ?>;
    navigator.clipboard.writeText(txt).then(function () {
        b.innerHTML = '<i class="bi bi-check-lg"></i> <?= e(t('Copiado')) ?>';
        setTimeout(function () { b.innerHTML = '<i class="bi bi-clipboard"></i> <?= e(t('Copiar texto')) ?>'; }, 2000);
    });
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
