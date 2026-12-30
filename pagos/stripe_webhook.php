<?php
/**
 * Avisos de Stripe (los da de alta stripe_conectar()). Sin sesión ni CSRF: se
 * valida la firma. Si algo falla se responde 500 para que Stripe reintente.
 */
require_once __DIR__ . '/../includes/stripe.php';

$cuerpo = (string) file_get_contents('php://input');
if (!stripe_firma_valida($cuerpo, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), plataforma_cfg('stripe_webhook_secret'))) {
    http_response_code(400);
    exit('firma');
}
try {
    stripe_procesar_evento(json_decode($cuerpo, true) ?: []);
    echo 'ok';
} catch (Throwable $e) {
    error_log('Stripe webhook: ' . $e->getMessage());
    http_response_code(500);
    echo 'error';
}
