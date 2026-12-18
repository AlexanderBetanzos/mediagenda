<?php
/**
 * Notificaciones: todo lo que pasó en el consultorio en los últimos 60 días
 * (citas en línea, confirmaciones, cancelaciones, pacientes nuevos, reseñas,
 * cuestionarios, presupuestos, pagos y admisiones), con filtro por tipo.
 * Abrir esta página marca todo como visto.
 */
require_once __DIR__ . '/../includes/notificaciones.php';
require_login();

$tipos = notif_tipos();
$tipo = (string) ($_GET['tipo'] ?? '');
if (!isset($tipos[$tipo])) $tipo = '';

$visto = notif_visto_en();
$eventos = notif_eventos(200, $tipo ?: null);
notif_marcar_vistas();

// Agrupar por día
$grupos = [];
foreach ($eventos as $ev) {
    $d = substr($ev['fecha'], 0, 10);
    $et = $d === date('Y-m-d') ? t('Hoy') : ($d === date('Y-m-d', strtotime('-1 day')) ? t('Ayer') : fmt_fecha($d));
    $grupos[$et][] = $ev;
}

$titulo = t('Notificaciones');
$activo = 'notificaciones';
include __DIR__ . '/../includes/header.php';
?>
<style>
.nt-filtros{display:flex;flex-wrap:wrap;gap:.4rem;margin-bottom:1.2rem}
.nt-filtros a{border:1px solid var(--bs-border-color);border-radius:999px;padding:.3rem .8rem;font-size:.85rem;text-decoration:none;color:inherit;display:inline-flex;gap:.35rem;align-items:center}
.nt-filtros a.on{background:var(--brand);border-color:var(--brand);color:#fff}
.nt-dia{font-size:.75rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--bs-secondary-color);margin:1.2rem 0 .5rem}
.nt-item{display:flex;gap:.8rem;align-items:flex-start;padding:.8rem 1rem;border:1px solid var(--bs-border-color);border-radius:14px;margin-bottom:.5rem;text-decoration:none;color:inherit;background:var(--bs-body-bg);position:relative}
.nt-item:hover{border-color:var(--brand)}
.nt-item.nueva{background:color-mix(in srgb,var(--brand) 6%,var(--bs-body-bg))}
.nt-item.nueva:after{content:"";position:absolute;right:14px;top:16px;width:8px;height:8px;border-radius:50%;background:var(--brand)}
.nt-ic{flex:none;width:38px;height:38px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:1.05rem}
.nt-t{font-weight:600}
.nt-d{font-size:.86rem;color:var(--bs-secondary-color)}
.nt-h{font-size:.78rem;color:var(--bs-secondary-color);white-space:nowrap;margin-left:auto;padding-right:16px}
</style>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h1 class="h3 mb-0"><i class="bi bi-bell"></i> <?= et('Notificaciones') ?></h1>
        <p class="text-muted mb-0 small"><?= et('Lo que pasó en tu consultorio en los últimos 60 días.') ?></p>
    </div>
</div>
<div class="nt-filtros">
    <a href="<?= BASE_URL ?>/notificaciones/index" class="<?= $tipo === '' ? 'on' : '' ?>"><?= et('Todas') ?></a>
    <?php foreach ($tipos as $k => [$lab, $ic]): ?>
    <a href="<?= BASE_URL ?>/notificaciones/index?tipo=<?= $k ?>" class="<?= $tipo === $k ? 'on' : '' ?>"><i class="bi <?= $ic ?>"></i> <?= e($lab) ?></a>
    <?php endforeach; ?>
</div>
<?php if (!$eventos): ?>
    <div class="text-center text-muted py-5"><i class="bi bi-bell-slash" style="font-size:2.4rem"></i><p class="mt-2 mb-0"><?= et('Aún no hay notificaciones aquí.') ?></p>
    <p class="small"><?= et('Aparecerán cuando un paciente reserve en línea, confirme o cancele su cita, deje una reseña, responda un cuestionario o pague.') ?></p></div>
<?php endif; ?>
<?php foreach ($grupos as $dia => $evs): ?>
    <div class="nt-dia"><?= e($dia) ?></div>
    <?php foreach ($evs as $ev): [, $ic, $col] = $tipos[$ev['tipo']]; ?>
    <a href="<?= e($ev['url']) ?>" class="nt-item<?= $ev['fecha'] > $visto ? ' nueva' : '' ?>">
        <span class="nt-ic" style="background:color-mix(in srgb,<?= $col ?> 14%,transparent);color:<?= $col ?>"><i class="bi <?= $ic ?>"></i></span>
        <span class="flex-grow-1 min-w-0"><span class="nt-t d-block"><?= e($ev['titulo']) ?></span><?php if ($ev['detalle'] !== ''): ?><span class="nt-d d-block"><?= e($ev['detalle']) ?></span><?php endif; ?></span>
        <span class="nt-h"><?= e(notif_hace($ev['fecha'])) ?></span>
    </a>
    <?php endforeach; ?>
<?php endforeach; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
