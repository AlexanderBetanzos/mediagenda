<?php
require_once __DIR__ . '/../includes/functions.php';
require_login();
require_modulo('citas');

$u = current_user();

// Filtros
$desde  = $_GET['desde']  ?? date('Y-m-d');
$hasta  = $_GET['hasta']  ?? '';
$estado = $_GET['estado'] ?? '';
$medico = $_GET['medico'] ?? ($u['rol'] === 'medico' ? (string) $u['id'] : '');

$where  = ['c.consultorio_id = ?', 'c.fecha >= ?'];
$params = [tenant_id(), $desde];
if ($hasta !== '')  { $where[] = 'c.fecha <= ?';  $params[] = $hasta; }
if ($estado !== '' && array_key_exists($estado, ['programada'=>1,'confirmada'=>1,'atendida'=>1,'cancelada'=>1,'no_asistio'=>1])) {
    $where[] = 'c.estado = ?'; $params[] = $estado;
}
if ($medico !== '' && ctype_digit($medico)) { $where[] = 'c.medico_id = ?'; $params[] = (int) $medico; }
require_once __DIR__ . '/../includes/sucursales.php';
asegurar_sucursales();
$aSucs = sucursales();
$aSuc = $aSucs ? sucursal_actual() : 0;
if ($aSuc) { $where[] = '(c.sucursal_id = ? OR c.sucursal_id IS NULL)'; $params[] = $aSuc; }

$sql = "SELECT c.*, p.nombre AS pac_nombre, p.apellidos AS pac_ape, p.telefono AS pac_tel, COALESCE(p.foto_mime, p.foto) AS pac_foto, u.nombre AS med_nombre
        FROM citas c
        JOIN pacientes p ON p.id = c.paciente_id
        JOIN usuarios  u ON u.id = c.medico_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY c.fecha, c.hora";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$citas = $stmt->fetchAll();

// Resumen por estado de los resultados filtrados (sin consultas extra).
$resumen = ['programada'=>0,'confirmada'=>0,'atendida'=>0,'no_asistio'=>0,'cancelada'=>0];
foreach ($citas as $c) { $resumen[$c['estado']] = ($resumen[$c['estado']] ?? 0) + 1; }

// Médicos para el filtro
$medicos = db()->prepare("SELECT id, nombre FROM usuarios WHERE rol='medico' AND activo=1 AND consultorio_id = ? ORDER BY nombre");
$medicos->execute([tenant_id()]);
$medicos = $medicos->fetchAll();

$titulo = t('Citas');
$activo = 'citas';
include __DIR__ . '/../includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <div class="d-flex align-items-center gap-2 flex-wrap">
    <h1 class="h3 mb-0"><i class="bi bi-calendar-check text-brand"></i> <?= et('Agenda de citas') ?></h1>
    <?php if (count($aSucs) > 1): ?>
    <form class="d-inline"><?php foreach (['desde', 'hasta', 'estado', 'medico'] as $k) if (isset($_GET[$k])) echo '<input type="hidden" name="' . $k . '" value="' . e((string) $_GET[$k]) . '">'; ?>
        <select name="sucursal" class="form-select form-select-sm" style="width:auto;min-width:12rem" onchange="this.form.submit()"><option value="0"><?= et('Todas las sucursales') ?></option>
        <?php foreach ($aSucs as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $aSuc === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['nombre']) ?></option><?php endforeach; ?></select></form>
    <?php endif; ?>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>/citas/sala" class="btn btn-outline-secondary"><i class="bi bi-hourglass-split"></i> <?= et('Sala') ?></a>
        <a href="<?= BASE_URL ?>/citas/calendario" class="btn btn-outline-secondary"><i class="bi bi-calendar3"></i> <?= et('Calendario') ?></a>
        <?php if (modulo_activo('whatsapp')): ?><a href="<?= BASE_URL ?>/citas/recordar" class="btn btn-outline-success"><i class="bi bi-whatsapp"></i> <?= et('Recordar por WhatsApp') ?></a><?php endif; ?>
        <?php if (has_role('admin', 'medico')): ?>
        <a href="<?= BASE_URL ?>/citas/horarios" class="btn btn-outline-secondary"><i class="bi bi-clock-history"></i> <?= et('Horarios') ?></a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/citas/create" class="btn btn-primary"><i class="bi bi-plus-lg"></i> <?= et('Nueva cita') ?></a>
    </div>
</div>

<?php $__u = current_user(); $__med = ($__u['rol'] ?? '') === 'medico' ? ' AND medico_id = ' . (int) $__u['id'] : ''; $__t = (int) tenant_id();
$__ns = ui_cuenta("SELECT ROUND(100 * SUM(estado='no_asistio') / NULLIF(COUNT(*),0)) FROM citas WHERE consultorio_id = ? AND fecha BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND DATE_SUB(CURDATE(), INTERVAL 1 DAY)$__med", [$__t]);
echo ui_stats([
    [t('Citas hoy'), ui_cuenta("SELECT COUNT(*) FROM citas WHERE consultorio_id = ? AND fecha = CURDATE() AND estado <> 'cancelada'$__med", [$__t]), 'bi-calendar-day', 'var(--brand)'],
    [t('Confirmadas hoy'), ui_cuenta("SELECT COUNT(*) FROM citas WHERE consultorio_id = ? AND fecha = CURDATE() AND estado IN ('confirmada','atendida')$__med", [$__t]), 'bi-check2-circle', '#16a34a'],
    [t('Por confirmar'), ui_cuenta("SELECT COUNT(*) FROM citas WHERE consultorio_id = ? AND fecha >= CURDATE() AND estado = 'programada'$__med", [$__t]), 'bi-hourglass-split', '#3b82f6'],
    [t('Inasistencia (30 días)'), $__ns . '%', 'bi-person-x', '#ef4444', null, $__ns > 15],
]); ?>
<form class="row g-2 mb-3 align-items-end" method="get">
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1"><?= et('Desde') ?></label>
        <input type="date" name="desde" class="form-control" value="<?= e($desde) ?>">
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1"><?= et('Hasta') ?></label>
        <input type="date" name="hasta" class="form-control" value="<?= e($hasta) ?>">
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label small mb-1"><?= et('Médico') ?></label>
        <select name="medico" class="form-select" <?= $u['rol']==='medico' ? 'disabled' : '' ?>>
            <option value=""><?= et('Todos') ?></option>
            <?php foreach ($medicos as $m): ?>
                <option value="<?= $m['id'] ?>" <?= (string)$m['id']===$medico ? 'selected':'' ?>><?= e($m['nombre']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <label class="form-label small mb-1"><?= et('Estado') ?></label>
        <select name="estado" class="form-select">
            <option value=""><?= et('Todos') ?></option>
            <?php foreach (['programada','confirmada','atendida','cancelada','no_asistio'] as $es): ?>
                <option value="<?= $es ?>" <?= $estado===$es?'selected':'' ?>><?= estado_label($es) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <button class="btn btn-outline-secondary"><i class="bi bi-funnel"></i> <?= et('Filtrar') ?></button>
        <a href="<?= BASE_URL ?>/citas/index" class="btn btn-link"><?= et('Limpiar') ?></a>
    </div>
</form>

<?php if ($citas): ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <span class="text-muted small me-1"><?= count($citas) ?> <?= et('cita') ?><?= count($citas) === 1 ? '' : 's' ?>:</span>
    <?php foreach ($resumen as $es => $n): if ($n): ?>
        <span class="badge rounded-pill bg-<?= estado_badge($es) ?>"><?= estado_label($es) ?> · <?= $n ?></span>
    <?php endif; endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr><th><?= et('Folio') ?></th><th><?= et('Fecha') ?></th><th><?= et('Hora') ?></th><th><?= et('Paciente') ?></th><th><?= et('Médico') ?></th><?php if ($usaTipo = giro_usa_tipo_dental()): ?><th><?= et('Tipo') ?></th><?php endif; ?><th><?= et('Motivo') ?></th><th><?= et('Estado') ?></th><th class="text-end"><?= et('Acciones') ?></th></tr>
            </thead>
            <tbody>
            <?php if (!$citas): ?>
                <tr><td colspan="<?= $usaTipo ? 9 : 8 ?>" class="text-center text-muted py-4"><?= et('No hay citas con esos filtros.') ?></td></tr>
            <?php else: foreach ($citas as $c): ?>
                <tr>
                    <td class="small font-monospace text-muted"><?= e(cita_folio((int) $c['id'])) ?></td>
                    <td><?= fmt_fecha($c['fecha']) ?><?= $c['fecha']===date('Y-m-d') ? ' <span class="badge bg-success">'.et('Hoy').'</span>' : '' ?></td>
                    <td><?= fmt_hora($c['hora']) ?></td>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <?= avatar_paciente((int) $c['paciente_id'], $c['pac_nombre'], $c['pac_ape'], $c['pac_foto'] ?? null, 32) ?>
                            <div>
                                <a href="<?= BASE_URL ?>/pacientes/ver?id=<?= $c['paciente_id'] ?>"><?= e($c['pac_nombre'].' '.$c['pac_ape']) ?></a>
                                <?php /* Que el paciente confirmara ÉL MISMO no es lo mismo que
                                         confirmarlo en el mostrador: es la señal de que sí va a venir. */ ?>
                                <?php if (!empty($c['confirmada_en'])): ?>
                                    <br><span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-25">
                                        <i class="bi bi-check2-circle"></i> <?= et('Confirmó el paciente') ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (cita_es_en_linea($c)): ?>
                                    <span class="badge bg-primary bg-opacity-25 text-primary border border-primary border-opacity-25">
                                        <i class="bi bi-camera-video"></i> <?= et('Videoconsulta') ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (($c['origen'] ?? '') === 'online'): ?>
                                    <span class="badge bg-info bg-opacity-25 text-info border border-info border-opacity-25">
                                        <i class="bi bi-globe"></i> <?= et('En línea') ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td class="small"><?= e($c['med_nombre']) ?><?php if (!empty($c['recurso_id'])): ?><br><span class="badge text-bg-light border"><i class="bi bi-door-open"></i> <?= e(recurso_nombre((int) $c['recurso_id'])) ?></span><?php endif; ?></td>
                    <?php if ($usaTipo): ?><td><span class="badge bg-<?= $c['tipo']==='dental'?'info':'primary' ?>"><?= $c['tipo']==='dental'?et('Dental'):et('Médica') ?></span></td><?php endif; ?>
                    <td><?= e($c['motivo'] ?: '—') ?></td>
                    <td><span class="badge bg-<?= estado_badge($c['estado']) ?>"><?= estado_label($c['estado']) ?></span>
                        <?php $pe = $c['pago_estado'] ?? null; if ($pe === 'pagado'): ?><span class="badge text-bg-success-subtle text-success border" title="<?= e(t('Pagado en línea')) ?>"><i class="bi bi-credit-card"></i> <?= fmt_money((float) ($c['pago_monto'] ?? 0)) ?></span>
                        <?php elseif ($pe === 'pendiente'): ?><span class="badge text-bg-warning" title="<?= e(t('Apartada, esperando pago')) ?>"><i class="bi bi-hourglass-split"></i> <?= et('Pago hasta') ?> <?= e(date('H:i', strtotime((string) $c['pago_vence']))) ?></span>
                        <?php elseif ($pe === 'reembolsado'): ?><span class="badge text-bg-secondary"><?= et('Reembolsada') ?></span><?php endif; ?></td>
                    <td class="text-end text-nowrap">
                        <!-- Cambio rápido de estado -->
                        <div class="btn-group">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown"><?= et('Estado') ?></button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <?php foreach (['confirmada','atendida','cancelada','no_asistio','programada'] as $es): ?>
                                <li>
                                    <form action="<?= BASE_URL ?>/citas/estado" method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                        <input type="hidden" name="estado" value="<?= $es ?>">
                                        <button class="dropdown-item"><?= estado_label($es) ?></button>
                                    </form>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php if (modulo_activo('whatsapp')):
                            $wa = wa_link($c['pac_tel'], mensaje_recordatorio(
                                $c['pac_nombre'].' '.$c['pac_ape'], fmt_fecha($c['fecha']), fmt_hora($c['hora']),
                                cita_enlace((int) $c['id'])));
                            if ($wa): ?>
                        <a href="<?= e($wa) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-success" title="<?= et('Recordatorio por WhatsApp') ?>"><i class="bi bi-whatsapp"></i></a>
                        <?php endif; endif; ?>
                        <?php if (cita_es_en_linea($c)): ?>
                        <a href="<?= BASE_URL ?>/telemedicina/sala?id=<?= $c['id'] ?>" target="_blank"
                           class="btn btn-sm btn-<?= cita_ventana_sala($c['fecha'], $c['hora'], (int) ($c['duracion'] ?: 30)) === 'abierta' ? 'success' : 'outline-secondary' ?>"
                           title="<?= e(t('Entrar a la videoconsulta')) ?>"><i class="bi bi-camera-video"></i></a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>/citas/edit?id=<?= $c['id'] ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil"></i></a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
