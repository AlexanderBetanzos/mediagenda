<?php
/**
 * Consola de PLATAFORMA — dueño del sistema. Gestiona todos los consultorios
 * suscritos: métricas de negocio, altas, planes, y acciones (extender prueba,
 * activar, suspender, eliminar, impersonar).
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/stripe.php';
require_platform();

$pdo = db();
asegurar_programa_social();

/* ── Acciones sobre un consultorio ──────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $cid    = (int) ($_POST['id'] ?? 0);
    $accion = $_POST['accion'] ?? '';

    // Un socio solo actúa sobre los consultorios que le asignaste (mismas
    // acciones que el dueño, pero limitadas a sus clientes).
    if (!platform_puede_ver($cid)) {
        flash('No tienes acceso a ese consultorio.', 'warning');
        redirect('/platform/index');
    }

    if ($cid === 1 && in_array($accion, ['suspender', 'eliminar'], true)) {
        flash('No puedes suspender ni eliminar el consultorio principal.', 'warning');
        redirect('/platform/index');
    }
    switch ($accion) {
        case 'extender':
            $pdo->prepare("UPDATE consultorios SET estado='trial',
                           trial_fin = DATE_ADD(GREATEST(trial_fin, CURDATE()), INTERVAL 15 DAY) WHERE id=?")->execute([$cid]);
            auditar('trial_extender', 'consultorio', $cid, null, $cid);
            flash('Prueba extendida 15 días.');
            break;
        case 'activar':
            $pdo->prepare("UPDATE consultorios SET estado='activa' WHERE id=?")->execute([$cid]);
            auditar('activar', 'consultorio', $cid, null, $cid);
            flash('Consultorio activado. Asigna su plan en «Plan y módulos».');
            break;
        case 'suspender':
            $pdo->prepare("UPDATE consultorios SET estado='suspendida' WHERE id=?")->execute([$cid]);
            auditar('suspender', 'consultorio', $cid, null, $cid);
            flash('Consultorio suspendido.');
            break;
        case 'eliminar':
            $nom = $pdo->prepare("SELECT nombre FROM consultorios WHERE id=?");
            $nom->execute([$cid]);
            $nombreCons = $nom->fetchColumn();
            if ($nombreCons === false) { flash('Consultorio no encontrado.', 'warning'); break; }
            try {
                $pdo->beginTransaction();
                $tablas = $pdo->query(
                    "SELECT TABLE_NAME FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'consultorio_id'"
                )->fetchAll(PDO::FETCH_COLUMN);
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                foreach ($tablas as $tabla) {
                    $pdo->prepare("DELETE FROM `$tabla` WHERE consultorio_id = ?")->execute([$cid]);
                }
                $pdo->prepare("DELETE FROM consultorios WHERE id = ?")->execute([$cid]);
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                $pdo->commit();
                auditar('eliminar', 'consultorio', $cid, $nombreCons);
                flash('Consultorio «' . $nombreCons . '» eliminado permanentemente.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                flash('No se pudo eliminar el consultorio.', 'danger');
            }
            break;
    }
    redirect('/platform/index');
}

/* ── Catálogo de planes (nombre + precio) ───────────────────────────── */
$planes = planes_mp();
$planNombre = [];
$planPrecio = [];
foreach ($planes as $clave => $p) { $planNombre[$clave] = $p['nombre']; $planPrecio[$clave] = (float) $p['precio']; }

/* ── Listado con métricas (los socios solo ven sus consultorios) ─────── */
$vis = platform_consultorios_visibles();   // null = todos (dueño)
$whereVis = '';
if ($vis !== null) {
    $whereVis = $vis
        ? 'WHERE c.id IN (' . implode(',', array_map('intval', $vis)) . ')'
        : 'WHERE 1 = 0';   // socio sin clientes asignados: no ve nada
}
$consultorios = $pdo->query(
    "SELECT c.*,
            (SELECT COUNT(*) FROM pacientes p WHERE p.consultorio_id = c.id) n_pacientes,
            (SELECT COUNT(*) FROM usuarios  u WHERE u.consultorio_id = c.id AND u.rol='admin') n_admins,
            (SELECT u.nombre FROM usuarios u WHERE u.consultorio_id = c.id AND u.rol='admin' ORDER BY u.es_superadmin DESC, u.id LIMIT 1) admin_nombre,
            (SELECT u.email  FROM usuarios u WHERE u.consultorio_id = c.id AND u.rol='admin' ORDER BY u.es_superadmin DESC, u.id LIMIT 1) admin_email,
            (SELECT MAX(u.es_superadmin) FROM usuarios u WHERE u.consultorio_id = c.id AND u.rol='admin') admin_super
     FROM consultorios c
     $whereVis
     ORDER BY (c.estado='suspendida') DESC, c.creado_en DESC"
)->fetchAll();

/* ── Resumen + MRR estimado ─────────────────────────────────────────── */
$tot = ['total' => 0, 'trial' => 0, 'activa' => 0, 'suspendida' => 0, 'expirada' => 0, 'social' => 0];
$mrr = 0.0; $mrrUsd = 0.0;   // lo de Stripe va en dólares: no se suma a los pesos
$porPlan = [];
foreach ($consultorios as $c) {
    $tot['total']++;
    $tot[$c['estado']] = ($tot[$c['estado']] ?? 0) + 1;
    if ($c['estado'] === 'activa') {
        // Las fundaciones del programa social no pagan: no suman al MRR.
        if (es_programa_social($c)) {
            $tot['social']++;
            $porPlan['Programa social'] = ($porPlan['Programa social'] ?? 0) + 1;
            continue;
        }
        if (es_sub_stripe($c['mp_suscripcion_id'] ?? '')) $mrrUsd += stripe_precio((string) $c['plan']);
        else $mrr += $planPrecio[$c['plan']] ?? 0;
        $nom = $planNombre[$c['plan']] ?? ucfirst($c['plan']);
        $porPlan[$nom] = ($porPlan[$nom] ?? 0) + 1;
    }
}

/* ── Altas por mes (últimos 12 meses) ───────────────────────────────── */
$MESES = ['', 'Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
$altasFiltro = '';
if ($vis !== null) {
    $altasFiltro = $vis ? ' AND id IN (' . implode(',', array_map('intval', $vis)) . ')' : ' AND 1 = 0';
}
$altasByMonth = $pdo->query(
    "SELECT DATE_FORMAT(creado_en,'%Y-%m') ym, COUNT(*) n FROM consultorios
     WHERE creado_en >= DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL 11 MONTH)$altasFiltro GROUP BY ym"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$altasLabels = $altasData = [];
$fom = date('Y-m-01');
for ($i = 11; $i >= 0; $i--) {
    $ym = date('Y-m', strtotime("$fom -$i month"));
    $altasLabels[] = $MESES[(int) substr($ym, 5, 2)] . ' ' . substr($ym, 0, 4);
    $altasData[]   = (int) ($altasByMonth[$ym] ?? 0);
}

$badge = ['trial' => 'info', 'activa' => 'success', 'suspendida' => 'danger', 'expirada' => 'secondary'];

$titulo  = 'Plataforma';
$platNav = 'consultorios';
include __DIR__ . '/_head.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h1 class="h3 mb-1"><i class="bi bi-diagram-3 text-brand"></i> <?= et('Consola de plataforma') ?></h1>
        <p class="text-muted mb-0"><?= et('Gestión de todos los consultorios suscritos a') ?> <?= e(APP_NAME) ?>.</p>
    </div>
</div>

<?php foreach (get_flash() as $f): ?>
    <div class="alert alert-<?= e($f['tipo']) ?> alert-dismissible fade show"><?= e($f['msg']) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endforeach; ?>

<!-- KPIs de negocio -->
<div class="row g-3 mb-4">
    <?php
    // El socio ve las mismas KPIs, calculadas solo sobre sus consultorios.
    $kpis = [
        [et('Consultorios'), (string) $tot['total'],       'bi-buildings',      'var(--brand)'],
        [et('MRR estimado'), fmt_money($mrr, 'MXN') . ($mrrUsd > 0 ? ' + ' . fmt_usd($mrrUsd) : ''),              'bi-graph-up-arrow', '#22c55e'],
        [et('Activos'),      $tot['social'] ? $tot['activa'] . ' (' . $tot['social'] . ' ' . t('sin costo') . ')' : (string) $tot['activa'], 'bi-check-circle', '#22c55e'],
        [et('En prueba'),    (string) $tot['trial'],        'bi-stopwatch',      '#6366f1'],
        [et('Suspendidos'),  (string) $tot['suspendida'],   'bi-pause-circle',   '#ef4444'],
    ];
    foreach ($kpis as [$lbl, $val, $ic, $col]): ?>
    <div class="col-6 col-xl">
        <div class="card stat-card h-100"><div class="card-body d-flex align-items-center gap-3">
            <div class="stat-icon" style="background:color-mix(in srgb,<?= $col ?> 16%,transparent);color:<?= $col ?>"><i class="bi <?= $ic ?>"></i></div>
            <div><div class="stat-num" style="font-size:1.5rem"><?= e($val) ?></div><div class="stat-label"><?= e($lbl) ?></div></div>
        </div></div>
    </div>
    <?php endforeach; ?>
</div>

<!-- Gráficas (acotadas a los consultorios visibles del admin actual) -->
<div class="row g-3 mb-4">
    <div class="col-lg-8"><div class="card h-100">
        <div class="card-header fw-semibold"><i class="bi bi-bar-chart-fill text-brand"></i> <?= et('Altas de consultorios · 12 meses') ?></div>
        <div class="card-body"><div style="height:280px"><canvas id="chartAltas"></canvas></div></div>
    </div></div>
    <div class="col-lg-4"><div class="card h-100">
        <div class="card-header fw-semibold"><i class="bi bi-pie-chart-fill text-brand"></i> <?= et('Activos por plan') ?></div>
        <div class="card-body d-flex align-items-center justify-content-center">
            <?php if ($porPlan): ?><div style="height:280px;width:100%"><canvas id="chartPlanes"></canvas></div>
            <?php else: ?><p class="text-muted small mb-0"><?= et('Sin consultorios activos aún.') ?></p><?php endif; ?>
        </div>
    </div></div>
</div>

<style>
.plat-table th { font-size:.68rem; text-transform:uppercase; letter-spacing:.05em; white-space:nowrap; }
.plat-table td { vertical-align:middle; }
.slug-link { color:#93c5fd; text-decoration:none; font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:.84rem; }
.slug-link:hover { color:#ffc38a; text-decoration:underline; }
.slug-btn { border:0; background:none; padding:0; cursor:pointer; display:inline-flex; align-items:center; gap:.3rem; }
.slug-btn i { font-size:.78rem; opacity:.6; }
.slug-btn:hover i { opacity:1; }
.plat-pill { display:inline-flex; align-items:center; gap:.3rem; font-size:.64rem; font-weight:700; padding:.12rem .45rem; border-radius:999px; background:rgba(37,99,235,.18); color:#93c5fd; }
.act-btns { display:inline-flex; gap:.35rem; justify-content:flex-end; }
.act-btn { width:34px; height:30px; display:inline-flex; align-items:center; justify-content:center; border-radius:8px; border:1px solid transparent; background:transparent; font-size:.9rem; line-height:1; padding:0; text-decoration:none; transition:filter .15s ease, background-color .15s ease; }
.act-btn:hover { filter:brightness(1.25); }
.act-btn.g { color:#22c55e; border-color:rgba(34,197,94,.45);  background:rgba(34,197,94,.12); }
.act-btn.o { color:#2563eb; border-color:rgba(37,99,235,.45); background:rgba(37,99,235,.12); }
.act-btn.b { color:#38bdf8; border-color:rgba(56,189,248,.45); background:rgba(56,189,248,.12); }
.act-btn.y { color:#3b82f6; border-color:rgba(63,154,163,.45); background:rgba(63,154,163,.12); }
.act-btn.r { color:#ef4444; border-color:rgba(239,68,68,.45);  background:rgba(239,68,68,.12); }
</style>

<!-- Listado de consultorios -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-buildings text-brand"></i> <?= et('Consultorios') ?></span>
        <input type="search" id="buscar" class="form-control form-control-sm" style="max-width:240px" placeholder="<?= e(t('Buscar consultorio…')) ?>">
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 plat-table" id="tabla">
            <thead>
                <tr>
                    <th><?= et('Consultorio') ?></th><th><?= et('Slug') ?></th><th><?= et('Plan') ?></th>
                    <th><?= et('Estado') ?></th><th><?= et('Vence') ?></th><th><?= et('Último pago') ?></th>
                    <th class="text-center"><?= et('Pacientes') ?></th><th><?= et('Admins') ?></th>
                    <th><?= et('Alta') ?></th><th class="text-end"><?= et('Acciones') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$consultorios): ?>
                <tr><td colspan="10" class="text-center text-muted py-4"><?= et('Aún no hay consultorios registrados.') ?></td></tr>
            <?php else: foreach ($consultorios as $c):
                $dias = (int) floor((strtotime($c['trial_fin']) - strtotime('today')) / 86400); ?>
                <tr data-buscar="<?= e(mb_strtolower($c['nombre'] . ' ' . $c['email'] . ' ' . $c['slug'])) ?>">
                    <td>
                        <div class="fw-semibold"><?= e($c['nombre']) ?><?php if ($c['id'] == 1): ?> <span class="badge bg-secondary bg-opacity-50"><?= et('principal') ?></span><?php endif; ?><?php if (es_programa_social($c)): ?> <span class="badge bg-danger bg-opacity-75" title="<?= e($c['programa_social_nota'] ?? '') ?>"><i class="bi bi-heart-fill"></i> <?= et('programa social') ?></span><?php endif; ?></div>
                        <div class="small text-muted"><i class="bi bi-envelope"></i> <?= e($c['email']) ?></div>
                    </td>
                    <td>
                        <?php /* Clic en el slug = entrar al panel de ese consultorio (impersonar),
                                 como en GymOS. Dispara el formulario de impersonación de abajo. */ ?>
                        <button type="submit" form="imp<?= $c['id'] ?>" class="slug-link slug-btn"
                                title="<?= e(t('Entrar al panel de este consultorio')) ?>">/<?= e($c['slug']) ?> <i class="bi bi-box-arrow-in-right"></i></button>
                    </td>
                    <td class="fw-semibold text-uppercase small"><?= e($planNombre[$c['plan']] ?? $c['plan']) ?></td>
                    <td><span class="badge rounded-pill text-bg-<?= $badge[$c['estado']] ?? 'secondary' ?>"><?= et(ucfirst($c['estado'])) ?></span></td>
                    <td class="small">
                        <?php if ($c['estado'] === 'trial' && !empty($c['trial_inicio']) && $c['trial_fin'] < $c['trial_inicio']): ?>
                            <?php /* Básico/Clínica no traen prueba: el registro deja trial_fin un día
                                     antes del alta y manda a pagar. No es una prueba vencida, es un
                                     pago que nunca se completó. */ ?>
                            <span class="badge bg-warning text-dark" title="<?= e(t('Eligió un plan sin prueba gratis y no completó el pago en Mercado Pago.')) ?>"><?= et('Pago pendiente') ?></span>
                        <?php elseif ($c['estado'] === 'trial'): ?>
                            <?= fmt_fecha($c['trial_fin']) ?>
                            <span class="badge bg-<?= $dias < 0 ? 'danger' : ($dias <= 3 ? 'warning' : 'secondary') ?>"><?= $dias < 0 ? et('vencida') : $dias . ' ' . et('días') ?></span>
                        <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                    </td>
                    <td class="small text-muted">—</td>
                    <td class="text-center"><?= (int) $c['n_pacientes'] ?></td>
                    <td>
                        <span class="plat-pill"><i class="bi bi-person-fill"></i> <?= (int) $c['n_admins'] ?> admin</span>
                        <?php if ($c['admin_nombre']): ?>
                            <div class="small fw-semibold mt-1"><?= e($c['admin_nombre']) ?><?php if (!empty($c['admin_super'])): ?> <span class="badge bg-secondary bg-opacity-50" style="font-size:.6rem">superadmin</span><?php endif; ?></div>
                            <div class="small"><a class="slug-link" href="mailto:<?= e($c['admin_email']) ?>"><i class="bi bi-envelope"></i> <?= e($c['admin_email']) ?></a></div>
                        <?php endif; ?>
                    </td>
                    <td class="small text-muted"><?= fmt_fecha($c['creado_en']) ?></td>
                    <td class="text-end">
                        <div class="act-btns">
                            <form id="imp<?= $c['id'] ?>" method="post" action="<?= BASE_URL ?>/platform/impersonar" class="d-inline m-0">
                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>">
                                <button class="act-btn g" title="<?= e(t('Entrar como este consultorio')) ?>"><i class="bi bi-box-arrow-in-right"></i></button>
                            </form>
                            <a class="act-btn o" href="<?= BASE_URL ?>/platform/consultorio?id=<?= $c['id'] ?>" title="<?= e(t('Editar (datos, plan y módulos)')) ?>"><i class="bi bi-pencil-square"></i></a>
                            <a class="act-btn b" href="<?= BASE_URL ?>/platform/exportar?id=<?= $c['id'] ?>" title="<?= e(t('Descargar respaldo SQL de sus datos')) ?>"><i class="bi bi-database-down"></i></a>
                            <button form="f<?= $c['id'] ?>" name="accion" value="extender" class="act-btn b" title="<?= e(t('Extender prueba 15 días')) ?>"><i class="bi bi-stopwatch"></i></button>
                            <?php if ($c['estado'] !== 'activa'): ?>
                                <button form="f<?= $c['id'] ?>" name="accion" value="activar" class="act-btn g" title="<?= e(t('Activar membresía')) ?>"><i class="bi bi-play-fill"></i></button>
                            <?php endif; ?>
                            <?php if ($c['estado'] !== 'suspendida' && $c['id'] != 1): ?>
                                <button form="f<?= $c['id'] ?>" name="accion" value="suspender" class="act-btn y" onclick="return confirm('¿Suspender este consultorio? Perderá el acceso.');" title="<?= e(t('Suspender')) ?>"><i class="bi bi-pause-fill"></i></button>
                            <?php endif; ?>
                            <?php if ($c['id'] != 1): ?>
                                <button form="f<?= $c['id'] ?>" name="accion" value="eliminar" class="act-btn r" onclick="return confirm('¿ELIMINAR «<?= e(addslashes($c['nombre'])) ?>» y TODOS sus datos?\n\nEsta acción NO se puede deshacer.');" title="<?= e(t('Eliminar definitivamente')) ?>"><i class="bi bi-trash"></i></button>
                            <?php endif; ?>
                        </div>
                        <form id="f<?= $c['id'] ?>" method="post" class="d-none"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"></form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
document.getElementById('buscar').oninput = function () {
    var q = this.value.toLowerCase();
    document.querySelectorAll('#tabla tbody tr[data-buscar]').forEach(function (tr) {
        tr.style.display = tr.dataset.buscar.indexOf(q) !== -1 ? '' : 'none';
    });
};
(function () {
    if (typeof Chart === 'undefined') return;
    var isLight = document.documentElement.classList.contains('app-light');
    var tick = isLight ? '#6b7c93' : '#9aa0aa', grid = isLight ? 'rgba(15,39,71,.07)' : 'rgba(255,255,255,.07)';
    Chart.defaults.color = tick; Chart.defaults.font.family = getComputedStyle(document.documentElement).getPropertyValue('--font-ui').trim();
    var PAL = ['#2563eb', '#60a5fa', '#ffd60a', '#38bdf8', '#22c55e', '#a78bfa'];
    var a = document.getElementById('chartAltas');
    if (a) new Chart(a, { type: 'bar',
        data: { labels: <?= json_encode($altasLabels) ?>, datasets: [{ label: 'Altas', data: <?= json_encode($altasData) ?>, backgroundColor: '#2563eb', borderRadius: 6 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
            scales: { x: { grid: { color: grid }, border: { display: false } }, y: { grid: { color: grid }, border: { display: false }, beginAtZero: true, ticks: { precision: 0 } } } } });
    var pl = document.getElementById('chartPlanes');
    if (pl) new Chart(pl, { type: 'doughnut',
        data: { labels: <?= json_encode(array_keys($porPlan)) ?>, datasets: [{ data: <?= json_encode(array_values($porPlan)) ?>, backgroundColor: PAL, borderWidth: 0 }] },
        options: { responsive: true, maintainAspectRatio: false, cutout: '62%', plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, padding: 12 } } } } });
})();
</script>

<?php include __DIR__ . '/_foot.php'; ?>
