<?php
/** Tarjeta "Pago en línea — Stripe" de Configuración. */
if (!function_exists('stripe_t_habilitado')) exit;
$stClave = stripe_t_clave(); ?>
    <div class="card mb-4" id="stripe">
        <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
            <span><i class="bi bi-credit-card-2-front text-brand"></i> <?= et('Pago en línea — Stripe') ?></span>
            <?php if (stripe_t_habilitado()): ?>
                <span class="badge <?= stripe_t_es_prueba() ? 'bg-warning text-dark' : 'bg-success' ?>"><?= stripe_t_es_prueba() ? et('Modo pruebas') : et('Producción') ?></span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <p class="text-muted">
                <?= et('Conecta tu cuenta de Stripe para cobrar en línea a tus pacientes en tu moneda. El dinero cae en TU cuenta.') ?>
                <?= et('Stripe funciona en decenas de países; revisa si está en el tuyo en') ?>
                <a href="https://stripe.com/global" target="_blank" rel="noopener">stripe.com/global</a>.
                <?= et('Puedes tener Stripe y Mercado Pago a la vez: el paciente elige.') ?>
            </p>
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="stHabilitado"
                       name="stripe_pago_habilitado" value="1" <?= cfg('stripe_pago_habilitado', '0') === '1' ? 'checked' : '' ?>>
                <label class="form-check-label" for="stHabilitado"><?= et('Cobrar con Stripe a mis pacientes') ?></label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="stClave"><?= et('Clave secreta') ?> <span class="text-muted small">(<?= et('privado') ?>)</span></label>
                <input type="password" name="stripe_clave" id="stClave" class="form-control font-monospace" autocomplete="new-password"
                       placeholder="<?= $stClave !== '' ? e(substr($stClave, 0, 8) . str_repeat('•', 10) . substr($stClave, -4)) : 'sk_live_… / sk_test_…' ?>">
                <div class="form-text">
                    <?= et('La encuentras en') ?> <a href="https://dashboard.stripe.com/apikeys" target="_blank" rel="noopener"><?= et('tu panel de Stripe, en Claves de API') ?></a>.
                    <?= et('Se guarda cifrada y los avisos de pago se conectan solos.') ?>
                    <?php if ($stClave !== ''): ?><?= et('Déjala vacía para conservar la que ya tienes.') ?><?php endif; ?>
                </div>
            </div>
            <?php if (stripe_t_habilitado()): ?>
            <div class="alert alert-success py-2"><i class="bi bi-check-circle"></i> <?= et('Stripe está listo: tus pacientes ya pueden pagar en línea.') ?></div>
            <?php elseif (cfg('stripe_pago_habilitado', '0') === '1'): ?>
            <div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle"></i> <?= et('Activaste Stripe pero falta la clave secreta.') ?></div>
            <?php endif; ?>
            <?php if ($stClave !== ''): ?>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="stQuitar" name="stripe_quitar" value="1">
                <label class="form-check-label small text-danger" for="stQuitar"><?= et('Desconectar mi cuenta de Stripe al guardar') ?></label>
            </div>
            <?php endif; ?>
        </div>
    </div>

