<?php
/**
 * Sincronización diaria de suscripciones con Mercado Pago (red de seguridad).
 * El webhook mantiene todo al día, pero si un aviso se pierde (servidor caído,
 * timeout) el consultorio se quedaría con un estado o una fecha de próximo
 * cobro viejos. Una vez al día se consulta cada suscripción a la API, que es
 * la fuente de verdad, y se aplica con mp_sincronizar().
 *
 * También sincroniza las suscripciones de Stripe (ids sub_…).
 *
 * Cómo programarlo (una vez al día):
 *   - Por CLI (recomendado):   php /ruta/cron/suscripciones.php
 *   - Por URL (cron de hosting): https://tu-sitio/cron/suscripciones.php?key=TOKEN
 *     (el mismo CRON_TOKEN que usan los recordatorios).
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mercadopago.php';
require_once __DIR__ . '/../includes/stripe.php';

// --- Seguridad: solo CLI, o web con el token correcto ---
$cli = PHP_SAPI === 'cli';
if (!$cli) {
    $esperado = getenv('CRON_TOKEN') ?: (defined('CRON_TOKEN') ? CRON_TOKEN : '');
    if ($esperado === '' || !hash_equals($esperado, $_GET['key'] ?? '')) {
        http_response_code(403);
        exit('403');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

if (!mp_configurado() && stripe_clave() === '') { exit("No hay pasarela configurada.\n"); }

// Las canceladas cuyo periodo pagado ya terminó no van a cambiar: no se consultan.
$subs = db()->query(
    "SELECT id, nombre, mp_suscripcion_id FROM consultorios
     WHERE mp_suscripcion_id IS NOT NULL AND mp_suscripcion_id <> ''
       AND NOT (mp_estado = 'cancelled' AND mp_suscripcion_id NOT LIKE 'sub\\_%' AND (proximo_cobro IS NULL OR proximo_cobro < CURDATE()))
       AND COALESCE(mp_estado, '') <> 'terminada'"
)->fetchAll();

$ok = $err = 0;
foreach ($subs as $s) {
    try {
        if (es_sub_stripe($s['mp_suscripcion_id'])) {
            if (stripe_clave() === '') continue;
            $pre = stripe_suscripcion($s['mp_suscripcion_id']);
            stripe_sincronizar($pre);
        } elseif (!mp_configurado()) {
            continue;
        } else {
            $pre = mp_obtener_suscripcion($s['mp_suscripcion_id']);
            mp_sincronizar($pre);
        }
        echo "#{$s['id']} {$s['nombre']}: " . ($pre['status'] ?? '?') . "\n";
        $ok++;
    } catch (Throwable $e) {
        echo "#{$s['id']} {$s['nombre']}: ERROR " . $e->getMessage() . "\n";
        $err++;
    }
    usleep(200000);   // sin ráfagas contra la API
}
echo "Total: $ok sincronizadas, $err con error.\n";

// Canceladas cuyo periodo pagado ya terminó: se cierran (previa consulta a Mercado Pago).
if (mp_configurado()) {
    foreach (db()->query("SELECT * FROM consultorios WHERE estado = 'activa' AND mp_estado IN ('cancelled','paused','pending')")->fetchAll() as $c) {
        if (!mp_por_cerrar($c)) continue;
        echo "#{$c['id']} {$c['nombre']}: periodo terminado, " . mp_cerrar_vencida((int) $c['id']) . "\n";
        usleep(200000);
    }
}
