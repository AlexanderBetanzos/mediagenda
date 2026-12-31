<?php
/** Vuelta del paciente desde Stripe: confirma en el momento y muestra el resultado. */
require_once __DIR__ . '/../includes/cobros.php';

$cobro = cobro_por_token((string) ($_GET['t'] ?? ''));
if (!$cobro) { http_response_code(404); exit('Enlace no válido.'); }
tenant_forzar((int) $cobro['consultorio_id']);
if (!empty($cobro['stripe_sesion']) && $cobro['estado'] !== 'pagado') {
    try { stripe_t_confirmar($cobro['stripe_sesion']); } catch (Throwable $e) { /* lo resolverá el aviso */ }
}
redirect('/pago/retorno?t=' . $cobro['token'] . '&via=stripe');
