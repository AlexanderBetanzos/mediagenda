<?php
/**
 * Avisos de Stripe por cobros a pacientes (cuenta del consultorio, ?c=ID).
 * Se valida la firma con el secreto de ese consultorio y el pago se consulta a
 * la API. Con error se responde 500 para que Stripe reintente.
 */
require_once __DIR__ . '/../includes/cobros.php';

$cid = (int) ($_GET['c'] ?? 0);
if ($cid <= 0) { http_response_code(400); exit('consultorio'); }
tenant_forzar($cid);

$cuerpo = (string) file_get_contents('php://input');
if (!stripe_firma_valida($cuerpo, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), (string) cfg('stripe_webhook_secret', ''))) {
    http_response_code(400);
    exit('firma');
}
$ev = json_decode($cuerpo, true) ?: [];
$id = (string) ($ev['data']['object']['id'] ?? '');
if (!in_array($ev['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) || strncmp($id, 'cs_', 3) !== 0) {
    exit('ok');
}
try {
    if (stripe_t_confirmar($id) === 'pagado') {
        auditar('cobro_pagado', 'cobro', null, 'sesión ' . $id, $cid, ['nombre' => 'Stripe']);
    }
    echo 'ok';
} catch (Throwable $e) {
    auditar('cobro_error', 'cobro', null, mb_substr($e->getMessage(), 0, 200), $cid, ['nombre' => 'Stripe']);
    http_response_code(500);
    echo 'error';
}
