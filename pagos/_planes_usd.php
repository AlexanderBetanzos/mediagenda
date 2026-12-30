<?php
/** Planes en dólares dentro de pagos/index.php (consultorios que pagan con Stripe). */
if (!function_exists('pasarela_tenant')) exit; ?>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header fw-semibold"><?= et('Planes') ?></div>
            <div class="card-body d-grid gap-3">
                <?php foreach ($planes as $key => $p): ?>
                <div class="d-flex align-items-center justify-content-between border rounded p-3">
                    <div>
                        <div class="fw-semibold"><?= e($p['nombre']) ?> <span class="text-brand"><?= e(fmt_usd(stripe_precio($key))) ?></span><span class="text-muted small">/<?= et('mes') ?></span></div>
                        <div class="small text-muted"><?= et((string) $p['descripcion']) ?></div>
                    </div>
                    <a href="<?= BASE_URL ?>/pagos/checkout?plan=<?= e($key) ?>" class="btn btn-sm btn-primary"><?= et('Suscribirme') ?></a>
                </div>
                <?php endforeach; ?>
                <div class="small text-muted"><i class="bi bi-shield-lock"></i> <?= et('Precios en dólares (USD). El pago se hace en la página segura de Stripe y se renueva cada mes; cancelas cuando quieras.') ?></div>
            </div>
        </div>
    </div>
