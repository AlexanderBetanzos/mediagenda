<?php
/** Apartado Stripe de /platform/ajustes. */
if (!function_exists('stripe_conectar')) exit;
$stClave = stripe_clave(); ?>
<!-- Stripe: suscripciones en dólares de clientes de fuera de México -->
        <div class="card mb-4" id="stripe">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-globe-americas"></i> Stripe (clientes de fuera de México)</span>
                <?php if (stripe_encendido()): ?><span class="badge bg-success">Cobrando</span>
                <?php elseif (stripe_configurado() && stripe_es_prueba()): ?><span class="badge bg-warning text-dark">Modo pruebas</span>
                <?php elseif ($stClave === ''): ?><span class="badge bg-secondary">Sin configurar</span>
                <?php else: ?><span class="badge bg-secondary">Apagado</span><?php endif; ?>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    Cobra la suscripción en <strong>dólares</strong> a los consultorios de otros países. Los de México siguen
                    con Mercado Pago, y quien ya paga no cambia. Al guardar la clave, los avisos de pago se conectan solos.
                </p>
                <form method="post" class="row g-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="stripe">
                    <div class="col-12">
                        <label class="form-label">Clave secreta</label>
                        <input type="password" name="stripe_secret_key" class="form-control" autocomplete="off"
                               placeholder="<?= $stClave !== '' ? e(substr($stClave, 0, 8) . str_repeat('•', 10) . substr($stClave, -4)) : 'sk_live_… o sk_test_…' ?>">
                        <div class="form-text">Panel de Stripe → Desarrolladores → Claves de API. Vacío = conservar la guardada.</div>
                    </div>
                    <?php foreach (planes_mp() as $k => $pl): ?>
                    <div class="col-md-4">
                        <label class="form-label"><?= e($pl['nombre']) ?> al mes</label>
                        <div class="input-group"><span class="input-group-text">US$</span>
                            <input name="usd[<?= e($k) ?>]" class="form-control" inputmode="decimal" value="<?= stripe_precio($k) > 0 ? e((string) stripe_precio($k)) : '' ?>"></div>
                    </div>
                    <?php endforeach; ?>
                    <div class="col-12 form-text mt-1">Un precio nuevo solo aplica a suscripciones nuevas.</div>
                    <div class="col-md-6">
                        <label class="form-label">Consultorio de prueba (número)</label>
                        <input name="stripe_prueba_cid" class="form-control" inputmode="numeric" value="<?= stripe_consultorio_prueba() ?: '' ?>" placeholder="Ej. 12">
                        <div class="form-text">Con una clave <code>sk_test_</code>, solo este consultorio usa Stripe, sin dinero real. Es el número que sale en la dirección al abrirlo en Consultorios.</div>
                    </div>
                    <div class="col-md-6 d-flex align-items-center">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="stActivo" name="stripe_activo" value="1" <?= plataforma_cfg('stripe_activo') === '1' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="stActivo">Cobrar con Stripe fuera de México</label>
                        </div>
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Guardar</button>
                        <?php if ($stClave !== ''): ?>
                        <button name="accion" value="stripe_limpiar" class="btn btn-outline-danger ms-auto"
                                onclick="return confirm('¿Desconectar Stripe? Las suscripciones que ya existen se siguen cobrando en Stripe, pero aquí dejarán de actualizarse.')">Desconectar</button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

