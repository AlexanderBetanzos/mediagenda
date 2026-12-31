<?php
require_once __DIR__ . '/../includes/functions.php';
require_role('admin');
require_once __DIR__ . '/../includes/stripe.php';

$planes = planes_mp();

// Suscripción de Stripe: cancelar, o abrir su página para cambiar tarjeta y ver recibos
if ($_SERVER['REQUEST_METHOD'] === 'POST' && es_sub_stripe(tenant()['mp_suscripcion_id'] ?? '')) {
    verify_csrf();
    $sub = (string) tenant()['mp_suscripcion_id'];
    try {
        if (($_POST['accion'] ?? '') === 'portal') {
            header('Location: ' . stripe_portal_url($sub));
            exit;
        }
        if (($_POST['accion'] ?? '') === 'cancelar') {
            if ((tenant()['mp_estado'] ?? '') === 'past_due') {
                // Con un cobro fallido no hay periodo pagado: se termina ya, para que Stripe no reintente la tarjeta.
                stripe_sincronizar(stripe_request('DELETE', '/v1/subscriptions/' . rawurlencode($sub)));
                flash(t('Suscripción cancelada.'));
            } else {
                stripe_cancelar_al_final($sub, true);
                flash(t('Suscripción cancelada. Conservas el acceso hasta el final del periodo ya pagado.'));
            }
        }
    } catch (StripeException $e) {
        error_log('Stripe suscripción: ' . $e->getMessage());
        flash(t('No se pudo completar. Inténtalo de nuevo o escríbenos.'), 'danger');
    }
    redirect('/pagos/index');
}

// Cancelar suscripción
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'cancelar') {
    verify_csrf();
    $t = tenant();
    if (mp_configurado() && !empty($t['mp_suscripcion_id'])) {
        try {
            mp_cancelar_suscripcion($t['mp_suscripcion_id']);
            db()->prepare("UPDATE consultorios SET mp_estado='cancelled' WHERE id=?")->execute([tenant_id()]);
            flash('Suscripción cancelada. Conservas el acceso hasta el final del periodo ya pagado.');
        } catch (MpException $e) {
            flash('No se pudo cancelar: ' . $e->getMessage(), 'danger');
        }
    }
    redirect('/pagos/index');
}

$t          = tenant();
$estado     = $t['estado'] ?? 'trial';
$planNombre = $planes[$t['plan'] ?? '']['nombre'] ?? null;
$mpEstado   = $t['mp_estado'] ?? '';
$proximo    = $t['proximo_cobro'] ?? null;
$cancelada  = ($mpEstado === 'cancelled');
$conStripe  = es_sub_stripe($t['mp_suscripcion_id'] ?? '');
$puedeCancelar = $conStripe ? in_array($mpEstado, ['authorized', 'past_due'], true)
    : mp_configurado() && !empty($t['mp_suscripcion_id']) && $mpEstado === 'authorized';
$dias       = trial_dias_restantes();

$titulo = 'Mi suscripción';
$activo = 'suscripcion';
include __DIR__ . '/../includes/header.php';
?>
<h1 class="h3 mb-4"><i class="bi bi-stars text-brand"></i> <?= et('Mi suscripción') ?></h1>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-body">
                <?php if ($estado === 'activa'): ?>
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <span class="badge bg-success fs-6"><i class="bi bi-check-circle"></i> <?= et('Activa') ?></span>
                        <h2 class="h5 mb-0"><?= et('Plan') ?> <?= e($planNombre ?: '—') ?></h2>
                    </div>
                    <?php if (es_programa_social($t)): ?>
                        <div class="alert alert-success mb-0">
                            <i class="bi bi-heart-fill"></i> <?= et('Tu organización forma parte del programa social de BETASYD: usas el sistema sin costo. Si tienes dudas, escríbenos a') ?> <?= e(SOPORTE_EMAIL) ?>.
                        </div>
                    <?php elseif ($cancelada): ?>
                        <div class="alert alert-warning mb-3">
                            <i class="bi bi-info-circle"></i> <?= et('Tu suscripción está cancelada. Conservas el acceso hasta') ?> <strong><?= $proximo ? fmt_fecha($proximo) : et('el fin del periodo') ?></strong>.
                        </div>
                    <?php elseif ($proximo): ?>
                        <p class="text-muted mb-3"><i class="bi bi-calendar-event"></i> <?= et('Próximo cobro:') ?> <strong><?= fmt_fecha($proximo) ?></strong></p>
                    <?php endif; ?>
                    <?php if ($conStripe && $mpEstado !== 'terminada' && !es_programa_social($t)): ?>
                        <?php if ($mpEstado === 'past_due'): ?>
                            <div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <?= et('No pudimos cobrar tu mensualidad. Actualiza tu tarjeta para no perder el acceso. Si cancelas ahora, el acceso termina de inmediato.') ?></div>
                        <?php endif; ?>
                        <form method="post" class="mb-3">
                            <?= csrf_field() ?>
                            <input type="hidden" name="accion" value="portal">
                            <button class="btn btn-outline-primary"><i class="bi bi-credit-card"></i> <?= et('Cambiar tarjeta y ver recibos') ?></button>
                        </form>
                    <?php endif; ?>

                    <?php if (es_programa_social($t)): ?>
                    <?php elseif ($puedeCancelar): ?>
                        <form method="post" onsubmit="return confirm('<?= et('¿Cancelar tu suscripción? Seguirás con acceso hasta el final del periodo pagado.') ?>');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="accion" value="cancelar">
                            <button class="btn btn-outline-danger"><i class="bi bi-x-circle"></i> <?= et('Cancelar suscripción') ?></button>
                        </form>
                    <?php elseif (!$cancelada): ?>
                        <p class="text-muted small mb-0"><?= et('Cuenta activada manualmente. Si necesitas cambios, contáctanos.') ?></p>
                    <?php endif; ?>

                <?php elseif ($estado === 'trial'): ?>
                    <div class="d-flex align-items-center gap-3 mb-2">
                        <span class="badge bg-info fs-6"><i class="bi bi-stopwatch"></i> <?= et('Prueba gratis') ?></span>
                        <h2 class="h5 mb-0"><?= $dias !== null && $dias >= 0 ? e($dias === 1 ? t('Te queda 1 día') : sprintf(t('Te quedan %d días'), $dias)) : et('Prueba terminada') ?></h2>
                    </div>
                    <p class="text-muted"><?= et('Tienes acceso completo a todas las funciones. Elige un plan para continuar sin interrupciones.') ?></p>

                <?php else: ?>
                    <div class="d-flex align-items-center gap-3 mb-2">
                        <span class="badge bg-danger fs-6"><i class="bi bi-lock"></i> <?= et('Inactiva') ?></span>
                        <h2 class="h5 mb-0"><?= et('Reactiva tu cuenta') ?></h2>
                    </div>
                    <p class="text-muted"><?= et('Elige un plan para recuperar el acceso. Tus datos están guardados.') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (($estado !== 'activa' || $cancelada) && pasarela_tenant() === 'stripe'): include __DIR__ . '/_planes_usd.php';
    elseif ($estado !== 'activa' || $cancelada): ?>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header fw-semibold"><?= et('Planes') ?></div>
            <div class="card-body d-grid gap-3">
                <?php foreach ($planes as $key => $p): ?>
                <div class="d-flex align-items-center justify-content-between border rounded p-3">
                    <div>
                        <div class="fw-semibold"><?= e($p['nombre']) ?> <span class="text-brand">$<?= number_format($p['precio'], 0) ?></span><span class="text-muted small">/<?= et('mes') ?> · <?= et('IVA incluido') ?></span></div>
                        <div class="small text-muted"><?= et((string) $p['descripcion']) ?></div>
                    </div>
                    <?php if (mp_configurado()): ?>
                        <a href="<?= BASE_URL ?>/pagos/checkout?plan=<?= $key ?>" class="btn btn-sm btn-primary"><?= et('Suscribirme') ?></a>
                    <?php else: ?>
                        <a href="mailto:<?= e(cfg('email') ?: 'ventas@mediagenda.com.mx') ?>" class="btn btn-sm btn-outline-primary"><?= et('Contactar') ?></a>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
