<?php
/**
 * Stripe: cobra en dólares la suscripción de los consultorios de fuera de México.
 * Los de México siguen con Mercado Pago (includes/mercadopago.php).
 *
 * - El pago se hace en la página de Stripe: aquí nunca pasa una tarjeta.
 * - La verdad está en la API: ante cualquier aviso se vuelve a consultar la
 *   suscripción y se aplica con stripe_sincronizar().
 * - Comparte las columnas de consultorios con Mercado Pago (mp_suscripcion_id,
 *   mp_estado, proximo_cobro). Los ids de Stripe empiezan con "sub_".
 *   mp_estado: authorized · past_due (falló el cobro, Stripe reintenta) ·
 *   cancelled (termina al acabar el periodo) · terminada.
 * - Claves y precios: /platform/ajustes. Sin eso, todo sigue con Mercado Pago.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mercadopago.php';

// Versión fija: Stripe cambia campos entre versiones.
const STRIPE_VERSION = '2026-12-16.endive';
const STRIPE_EVENTOS = ['checkout.session.completed', 'customer.subscription.created', 'customer.subscription.updated',
                        'customer.subscription.deleted', 'invoice.paid', 'invoice.payment_failed'];

class StripeException extends RuntimeException {}

/* ------------------------------------------------------------------ *
 *  Configuración
 * ------------------------------------------------------------------ */

function stripe_clave(): string { return plataforma_cfg('stripe_secret_key'); }

function stripe_es_prueba(?string $clave = null): bool
{
    return (bool) preg_match('/^(sk|rk)_test_/', $clave ?? stripe_clave());
}

/** Precio mensual en USD de un plan (0 = sin definir). */
function stripe_precio(string $plan): float
{
    return round((float) plataforma_cfg('stripe_usd_' . $plan, '0'), 2);
}

/** ¿Hay clave, avisos conectados y precio en todos los planes? */
function stripe_configurado(): bool
{
    if (stripe_clave() === '' || plataforma_cfg('stripe_webhook_secret') === '') return false;
    foreach (planes_mp() as $k => $_) if (stripe_precio($k) <= 0) return false;
    return true;
}

/** ¿Está cobrando de verdad a los clientes de fuera de México? */
function stripe_encendido(): bool
{
    return stripe_configurado() && !stripe_es_prueba() && plataforma_cfg('stripe_activo') === '1';
}

/** Consultorio que puede usar la clave de prueba (con ella se "paga" con tarjetas falsas). */
function stripe_consultorio_prueba(): int { return (int) plataforma_cfg('stripe_prueba_cid', '0'); }

/** Con qué se cobra al consultorio activo: 'stripe' o 'mp'. */
function pasarela_tenant(): string
{
    if (stripe_configurado() && stripe_es_prueba()) {
        return stripe_consultorio_prueba() === tenant_id() ? 'stripe' : 'mp';
    }
    return stripe_encendido() && pais_actual() !== 'MX' ? 'stripe' : 'mp';
}

function es_sub_stripe(?string $id): bool { return strncmp((string) $id, 'sub_', 4) === 0; }

/** US$29 o US$29.50. */
function fmt_usd(float $n): string
{
    return 'US$' . number_format($n, abs($n - round($n)) < 0.005 ? 0 : 2);
}

/** Precio de un plan como lo paga el consultorio activo: "$599" o "US$39". */
function plan_precio_tenant(string $plan, float $mxn): string
{
    return pasarela_tenant() === 'stripe' ? fmt_usd(stripe_precio($plan)) : '$' . number_format($mxn, 0);
}

/* ------------------------------------------------------------------ *
 *  API
 * ------------------------------------------------------------------ */

function stripe_request(string $metodo, string $path, array $datos = [], ?string $clave = null): array
{
    $clave = $clave ?? stripe_clave();
    if ($clave === '') throw new StripeException('Stripe no está configurado.');
    $url = (defined('STRIPE_API') ? STRIPE_API : 'https://api.stripe.com') . $path;
    $cuerpo = http_build_query($datos, '', '&');
    if ($metodo === 'GET' && $cuerpo !== '') $url .= '?' . $cuerpo;
    $ch = curl_init($url);
    $op = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $clave, 'Stripe-Version: ' . STRIPE_VERSION],
        CURLOPT_TIMEOUT        => 30,
    ];
    if ($metodo === 'POST') $op[CURLOPT_POSTFIELDS] = $cuerpo;
    curl_setopt_array($ch, $op);
    $r = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($r === false) throw new StripeException('No hubo conexión con Stripe: ' . $err);
    $d = json_decode((string) $r, true);
    if ($http >= 300 || !is_array($d)) {
        throw new StripeException('Stripe respondió: ' . ($d['error']['message'] ?? 'HTTP ' . $http), $http);
    }
    return $d;
}

function stripe_suscripcion(string $id): array
{
    return stripe_request('GET', '/v1/subscriptions/' . rawurlencode($id));
}

/** Abre una página de pago de Stripe para el consultorio activo y devuelve su URL. */
function stripe_crear_checkout(string $plan, string $correo): string
{
    $pl    = planes_mp()[$plan] ?? null;
    $monto = (int) round(stripe_precio($plan) * 100);
    if (!$pl || $monto <= 0) throw new StripeException('Plan no válido.');
    $meta = ['consultorio' => tenant_id(), 'plan' => $plan];
    $s = stripe_request('POST', '/v1/checkout/sessions', [
        'mode'                => 'subscription',
        'client_reference_id' => tenant_id(),
        'customer_email'      => $correo,
        'locale'              => idioma_actual() === 'en' ? 'en' : 'es-419',
        'line_items'          => [[
            'quantity'   => 1,
            'price_data' => [
                'currency'     => 'usd',
                'unit_amount'  => $monto,
                'recurring'    => ['interval' => 'month'],
                'product_data' => ['name' => APP_NAME . ' — ' . t('Plan') . ' ' . $pl['nombre']],
            ],
        ]],
        'metadata'          => $meta,
        'subscription_data' => ['metadata' => $meta],
        'success_url'       => url_absoluta('/pagos/stripe_retorno') . '?s={CHECKOUT_SESSION_ID}',
        'cancel_url'        => url_absoluta('/pagos/index'),
    ]);
    if (empty($s['url'])) throw new StripeException('Stripe no devolvió la página de pago.');
    return $s['url'];
}

/** Programa (o quita) la cancelación al final del periodo pagado y aplica el resultado. */
function stripe_cancelar_al_final(string $id, bool $cancelar): void
{
    stripe_sincronizar(stripe_request('POST', '/v1/subscriptions/' . rawurlencode($id),
        ['cancel_at_period_end' => $cancelar ? 'true' : 'false']));
}

/** Página de Stripe donde el cliente cambia su tarjeta y baja sus recibos. */
function stripe_portal_url(string $subId): string
{
    $sub = stripe_suscripcion($subId);
    $p = stripe_request('POST', '/v1/billing_portal/sessions',
        ['customer' => (string) ($sub['customer'] ?? ''), 'return_url' => url_absoluta('/pagos/index')]);
    if (empty($p['url'])) throw new StripeException('Stripe no devolvió la página.');
    return $p['url'];
}

/* ------------------------------------------------------------------ *
 *  Estado del consultorio
 * ------------------------------------------------------------------ */

/**
 * Aplica una suscripción de Stripe a su consultorio. Devuelve el id del
 * consultorio, o null si la suscripción no es de aquí. Se puede repetir sin daño.
 */
function stripe_sincronizar(array $sub): ?int
{
    $id   = (string) ($sub['id'] ?? '');
    $cid  = (int) ($sub['metadata']['consultorio'] ?? 0);
    $plan = (string) ($sub['metadata']['plan'] ?? '');
    if (!es_sub_stripe($id) || $cid <= 0 || !isset(planes_mp()[$plan])) return null;
    // Un pago de prueba nunca activa a un cliente real.
    if (empty($sub['livemode']) && $cid !== stripe_consultorio_prueba()) return null;

    $pdo  = db();
    $lock = $pdo->quote('stripe_' . $cid);   // el aviso y el regreso del cliente llegan a la vez
    $pdo->query("SELECT GET_LOCK($lock, 10)")->fetchAll();
    $avisar = null;
    try {
        $st = $pdo->prepare('SELECT * FROM consultorios WHERE id = ?');
        $st->execute([$cid]);
        $con = $st->fetch();
        if (!$con) return null;

        $estado  = (string) ($sub['status'] ?? '');
        $vigente = in_array($estado, ['active', 'trialing'], true);
        $termina = !empty($sub['cancel_at_period_end']) || !empty($sub['cancel_at']);
        $item    = $sub['items']['data'][0] ?? [];
        $dia     = fn ($ts) => $ts ? date('Y-m-d', (int) $ts) : null;

        if ((string) $con['mp_suscripcion_id'] !== $id) {
            // Avisos de una suscripción anterior no deben tocar la actual.
            if (!$vigente || $termina) return $cid;
            if ($con['mp_suscripcion_id'] && in_array($con['mp_estado'], ['authorized', 'past_due'], true)) {
                $avisar = 'doble';
                return $cid;
            }
        }

        if ($vigente) {
            $pdo->prepare("UPDATE consultorios SET estado='activa', plan=?, mp_suscripcion_id=?, mp_estado=?, proximo_cobro=? WHERE id=?")
                ->execute([$plan, $id, $termina ? 'cancelled' : 'authorized',
                           $dia($termina && !empty($sub['cancel_at']) ? $sub['cancel_at'] : ($item['current_period_end'] ?? null)), $cid]);
            if ($con['estado'] !== 'activa') $avisar = 'activada';
        } elseif ($estado === 'past_due') {
            // Conserva el acceso mientras Stripe reintenta el cobro.
            $pdo->prepare("UPDATE consultorios SET mp_estado='past_due', proximo_cobro=? WHERE id=?")
                ->execute([$dia($item['current_period_start'] ?? null), $cid]);
        } elseif (in_array($estado, ['canceled', 'unpaid', 'paused'], true) && $con['mp_estado'] !== 'terminada') {
            // Solo al terminar, una vez: si después se reactiva a mano desde la
            // plataforma, ningún aviso repetido la vuelve a cerrar.
            $pdo->prepare("UPDATE consultorios SET estado=?, mp_estado='terminada', proximo_cobro=? WHERE id=?")
                ->execute([es_programa_social($con) ? $con['estado'] : 'expirada', $dia($sub['ended_at'] ?? time()), $cid]);
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK($lock)")->fetchAll();
        if ($avisar === 'activada') {
            try { mp_notificar_activacion($cid, $plan, $dia($item['current_period_end'] ?? null), fmt_usd(($item['price']['unit_amount'] ?? 0) / 100) . '/mes · Stripe'); }
            catch (Throwable $e) {}
        } elseif ($avisar === 'doble' && stripe_log($cid, 'stripe_doble', $id, $estado, null)) {
            try {
                require_once __DIR__ . '/correo.php';
                correo_aviso_plataforma('Suscripción doble: ' . $con['nombre'], 'Un consultorio tiene dos suscripciones',
                    ['Consultorio' => $con['nombre'], 'La que se usa' => $con['mp_suscripcion_id'], 'La que sobra' => $id,
                     'Qué hacer' => 'Cancela la que sobra en Stripe y reembolsa el cobro.'], 'Revisar');
            } catch (Throwable $e) {}
        }
    }
    return $cid;
}

/** Anota en pagos_log una sola vez por tipo y referencia. true si es nueva. */
function stripe_log(int $cid, string $tipo, string $ref, string $estado, ?float $monto, array $extra = []): bool
{
    try {
        $st = db()->prepare('SELECT 1 FROM pagos_log WHERE tipo = ? AND referencia = ? LIMIT 1');
        $st->execute([$tipo, $ref]);
        if ($st->fetchColumn()) return false;
        db()->prepare('INSERT INTO pagos_log (consultorio_id, tipo, referencia, estado, monto, payload) VALUES (?,?,?,?,?,?)')
            ->execute([$cid, $tipo, $ref, $estado, $monto, json_encode($extra)]);
        return true;
    } catch (Throwable $e) { return false; }
}

/* ------------------------------------------------------------------ *
 *  Avisos (webhook)
 * ------------------------------------------------------------------ */

/** Comprueba la cabecera Stripe-Signature (HMAC-SHA256 y 5 minutos de tolerancia). */
function stripe_firma_valida(string $cuerpo, string $cabecera, string $secreto, ?int $ahora = null): bool
{
    if ($secreto === '') return false;
    $t = ''; $firmas = [];
    foreach (explode(',', $cabecera) as $par) {
        [$k, $v] = array_pad(explode('=', trim($par), 2), 2, '');
        if ($k === 't')  $t = $v;
        if ($k === 'v1') $firmas[] = $v;
    }
    if (!ctype_digit($t) || abs(($ahora ?? time()) - (int) $t) > 300) return false;
    $buena = hash_hmac('sha256', $t . '.' . $cuerpo, $secreto);
    foreach ($firmas as $f) if (hash_equals($buena, $f)) return true;
    return false;
}

/** Procesa un evento ya verificado. */
function stripe_procesar_evento(array $ev): void
{
    $tipo = (string) ($ev['type'] ?? '');
    $o    = $ev['data']['object'] ?? [];
    if (!in_array($tipo, STRIPE_EVENTOS, true) || !is_array($o)) return;
    $sub = strncmp($tipo, 'customer.subscription.', 22) === 0 ? ($o['id'] ?? '')
         : ($o['parent']['subscription_details']['subscription'] ?? $o['subscription'] ?? '');
    if (is_array($sub)) $sub = $sub['id'] ?? '';
    if (!es_sub_stripe((string) $sub)) return;
    try {
        $cid = stripe_sincronizar(stripe_suscripcion((string) $sub));
    } catch (StripeException $e) {
        if ($e->getCode() === 404) return;   // ya no existe: reintentar no sirve
        throw $e;
    }
    if ($cid && $tipo === 'invoice.paid') {
        stripe_log($cid, 'stripe_cobro', (string) ($o['id'] ?? ''), 'paid', ($o['amount_paid'] ?? 0) / 100,
            ['moneda' => $o['currency'] ?? '', 'suscripcion' => $sub]);
    }
}

/* ------------------------------------------------------------------ *
 *  Conexión desde /platform/ajustes
 * ------------------------------------------------------------------ */

/**
 * Prueba la clave, da de alta los avisos en Stripe y guarda todo. Si algo falla
 * no se guarda nada y sigue funcionando la clave anterior.
 */
function stripe_conectar(string $clave): void
{
    if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{10,}$/', $clave)) {
        throw new StripeException('Esa no parece una clave secreta de Stripe (empieza con sk_live_ o sk_test_).');
    }
    $antes = stripe_clave();
    if ($antes !== '' && !stripe_es_prueba($antes) && stripe_es_prueba($clave)) {
        $n = (int) db()->query("SELECT COUNT(*) FROM consultorios WHERE mp_suscripcion_id LIKE 'sub\\_%' AND mp_estado IN ('authorized','past_due','cancelled')")->fetchColumn();
        if ($n) throw new StripeException("Hay $n suscripción(es) reales en Stripe: con una clave de prueba dejarían de actualizarse.");
    }
    stripe_request('GET', '/v1/subscriptions', ['limit' => 1], $clave);
    $wh = stripe_request('POST', '/v1/webhook_endpoints', [
        'url'            => url_absoluta('/pagos/stripe_webhook'),
        'enabled_events' => STRIPE_EVENTOS,
        'api_version'    => STRIPE_VERSION,
        'description'    => APP_NAME . ' · suscripciones',
    ], $clave);
    if (empty($wh['secret'])) throw new StripeException('Stripe no devolvió el secreto de los avisos.');
    stripe_quitar_avisos();
    if ($antes !== '' && stripe_es_prueba($antes) && !stripe_es_prueba($clave)) {
        // La suscripción de prueba no existe en la cuenta real.
        db()->prepare("UPDATE consultorios SET mp_suscripcion_id=NULL, mp_estado=NULL, proximo_cobro=NULL WHERE id=? AND mp_suscripcion_id LIKE 'sub\\_%'")
            ->execute([stripe_consultorio_prueba()]);
    }
    guardar_plataforma_cfg(['stripe_secret_key' => $clave, 'stripe_webhook_secret' => $wh['secret'], 'stripe_webhook_id' => $wh['id']]);
}

/** Da de baja los avisos creados con la clave guardada. */
function stripe_quitar_avisos(): void
{
    $id = plataforma_cfg('stripe_webhook_id');
    if ($id === '' || stripe_clave() === '') return;
    try { stripe_request('DELETE', '/v1/webhook_endpoints/' . rawurlencode($id)); } catch (Throwable $e) { /* ya no estaba */ }
}
