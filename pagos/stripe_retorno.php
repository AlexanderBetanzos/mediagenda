<?php
/** Regreso del cliente tras pagar en Stripe. El aviso (webhook) hace lo mismo por su lado. */
define('ALLOW_INACTIVE', true);
require_once __DIR__ . '/../includes/stripe.php';
require_login();

$s = (string) ($_GET['s'] ?? '');
$activa = false;
if (preg_match('/^cs_[A-Za-z0-9_]+$/', $s)) {
    try {
        $ses = stripe_request('GET', '/v1/checkout/sessions/' . $s);
        if ((int) ($ses['client_reference_id'] ?? 0) === tenant_id() && !empty($ses['subscription'])) {
            stripe_sincronizar(stripe_suscripcion((string) $ses['subscription']));
            tenant(true);
            $activa = (tenant()['mp_suscripcion_id'] ?? '') === $ses['subscription'];
        }
    } catch (Throwable $e) { error_log('Stripe retorno: ' . $e->getMessage()); }
}
if ($activa) {
    flash(t('¡Pago confirmado! Tu membresía está activa.'));
    redirect('/dashboard');
}
flash(t('Estamos confirmando tu pago con Stripe. Tu cuenta se activará sola en unos minutos.'), 'info');
redirect('/dashboard');
