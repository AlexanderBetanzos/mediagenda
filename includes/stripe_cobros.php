<?php
/**
 * Stripe DEL CONSULTORIO: cobra en línea a sus pacientes con su propia cuenta,
 * igual que sus credenciales de Mercado Pago. No tiene que ver con el Stripe de
 * la plataforma (includes/stripe.php), con el que se cobran las suscripciones.
 *
 * La clave se guarda cifrada en `configuracion`. Al guardarla se prueba y se dan
 * de alta los avisos en la cuenta del consultorio. El paciente paga en la página
 * de Stripe; el pago siempre se confirma consultando la API.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/stripe.php';

/** Clave secreta del consultorio activo ('' si no hay). */
function stripe_t_clave(): string
{
    static $cache = [];
    $c = (string) cfg('stripe_clave_cifrada', '');
    if ($c === '') return '';
    if (!isset($cache[$c])) {
        require_once __DIR__ . '/cfdi.php';   // cfdi_descifrar(): AES-256-GCM
        try { $cache[$c] = (string) cfdi_descifrar($c); } catch (Throwable $e) { $cache[$c] = ''; }
    }
    return $cache[$c];
}

/** ¿El consultorio puede cobrar con Stripe a sus pacientes? */
function stripe_t_habilitado(): bool
{
    return cfg('stripe_pago_habilitado', '0') === '1' && cfg('stripe_webhook_secret', '') !== '' && stripe_t_clave() !== '';
}

function stripe_t_es_prueba(): bool { return stripe_es_prueba(stripe_t_clave()); }

/** ¿Tiene alguna forma de cobrar en línea (Mercado Pago o Stripe)? */
function pago_linea_habilitado(): bool
{
    return mp_tenant_habilitado() || stripe_t_habilitado();
}

/** ¿Alguna de las formas activas es de prueba? */
function pago_linea_es_prueba(): bool
{
    return (mp_tenant_habilitado() && mp_tenant_es_sandbox()) || (stripe_t_habilitado() && stripe_t_es_prueba());
}

function es_pago_stripe(?string $id): bool { return strncmp((string) $id, 'pi_', 3) === 0; }

/** Importe en la unidad mínima que pide Stripe para cada moneda. */
function stripe_unidades(float $monto, string $moneda): int
{
    $moneda = strtoupper($moneda);
    if (in_array($moneda, ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','VND','VUV','XAF','XOF','XPF'], true)) return (int) round($monto);
    if (in_array($moneda, ['ISK','UGX'], true))                               return (int) round($monto) * 100;    // sin fracciones, pero en centésimos
    if (in_array($moneda, ['BHD','JOD','KWD','OMR','TND'], true))             return (int) round($monto * 100) * 10;
    return (int) round($monto * 100);
}

/* ------------------------------------------------------------------ *
 *  Conexión (Configuración)
 * ------------------------------------------------------------------ */

/** Prueba la clave, da de alta los avisos y la guarda cifrada. Si falla, no cambia nada. */
function stripe_t_conectar(string $clave): void
{
    if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{10,}$/', $clave)) {
        throw new StripeException(t('Esa no parece una clave secreta de Stripe (empieza con sk_live_ o sk_test_).'));
    }
    require_once __DIR__ . '/cfdi.php';
    $cifrada = cfdi_cifrar($clave);   // si no se puede cifrar, no se toca Stripe
    stripe_request('GET', '/v1/checkout/sessions', ['limit' => 1], $clave);
    $wh = stripe_request('POST', '/v1/webhook_endpoints', [
        'url'            => url_absoluta('/pago/stripe_webhook?c=' . tenant_id()),
        'enabled_events' => ['checkout.session.completed', 'checkout.session.async_payment_succeeded'],
        'api_version'    => STRIPE_VERSION,
        'description'    => APP_NAME . ' · cobros a pacientes',
    ], $clave);
    if (empty($wh['secret'])) throw new StripeException(t('Stripe no devolvió el secreto de los avisos.'));
    stripe_t_quitar_avisos();
    guardar_cfg(['stripe_clave_cifrada' => $cifrada, 'stripe_webhook_secret' => $wh['secret'], 'stripe_webhook_id' => $wh['id']]);
}

function stripe_t_quitar_avisos(): void
{
    $id = (string) cfg('stripe_webhook_id', '');
    if ($id === '' || stripe_t_clave() === '') return;
    try { stripe_request('DELETE', '/v1/webhook_endpoints/' . rawurlencode($id), [], stripe_t_clave()); } catch (Throwable $e) { /* ya no estaba */ }
}

function stripe_t_desconectar(): void
{
    stripe_t_quitar_avisos();
    guardar_cfg(['stripe_clave_cifrada' => '', 'stripe_webhook_secret' => '', 'stripe_webhook_id' => '', 'stripe_pago_habilitado' => '0']);
}

/* ------------------------------------------------------------------ *
 *  Cobro
 * ------------------------------------------------------------------ */

function asegurar_cobros_stripe(): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        if (!db()->query("SHOW COLUMNS FROM cobros LIKE 'stripe_sesion'")->fetch()) {
            db()->exec('ALTER TABLE cobros ADD COLUMN stripe_sesion VARCHAR(120) NULL');
        }
    } catch (Throwable $e) {}
}

function stripe_t_sesion(string $id): array
{
    return stripe_request('GET', '/v1/checkout/sessions/' . rawurlencode($id), [], stripe_t_clave());
}

/**
 * URL a la que mandar al paciente. Solo hay una página de pago abierta por
 * cobro: si ya existe se reutiliza, para que no pague dos veces en dos pestañas.
 */
function stripe_t_url_pago(array $cobro, array $paciente): string
{
    asegurar_cobros_stripe();
    $vuelta = url_absoluta('/pago/stripe_retorno?t=' . $cobro['token']);
    if (!empty($cobro['stripe_sesion'])) {
        try {
            $s = stripe_t_sesion($cobro['stripe_sesion']);
            if (($s['status'] ?? '') === 'open' && !empty($s['url'])) return $s['url'];
            if (($s['status'] ?? '') === 'complete') return $vuelta;   // ya pagó: solo falta confirmarlo
        } catch (StripeException $e) {
            if ($e->getCode() !== 404) throw $e;   // 404: era de otra cuenta; se crea una nueva
        }
    }
    $meta  = ['consultorio' => tenant_id(), 'cobro' => (int) $cobro['id']];
    $datos = [
        'mode'       => 'payment',
        'locale'     => idioma_actual() === 'en' ? 'en' : 'es-419',
        'line_items' => [[
            'quantity'   => 1,
            'price_data' => [
                'currency'     => strtolower(moneda()),
                'unit_amount'  => stripe_unidades((float) $cobro['monto'], moneda()),
                'product_data' => ['name' => mb_substr((string) $cobro['concepto'], 0, 250) ?: marca_nombre()],
            ],
        ]],
        'metadata'            => $meta,
        'payment_intent_data' => ['metadata' => $meta],
        'success_url'         => $vuelta,
        'cancel_url'          => cobro_url($cobro),
    ];
    if (filter_var($paciente['email'] ?? '', FILTER_VALIDATE_EMAIL)) $datos['customer_email'] = $paciente['email'];
    if (!empty($cobro['cita_id'])) {
        // Para asegurar un horario el pago debe ser al instante, no en efectivo días después.
        $datos['allowed_payment_method_types'] = ['card'];
        $datos['expires_at'] = time() + 1860;   // el mínimo de Stripe son 30 minutos
    }
    $s = stripe_request('POST', '/v1/checkout/sessions', $datos, stripe_t_clave());
    if (empty($s['url']) || empty($s['id'])) throw new StripeException(t('Stripe no devolvió la página de pago.'));
    db()->prepare('UPDATE cobros SET stripe_sesion = ? WHERE id = ?')->execute([$s['id'], (int) $cobro['id']]);
    return $s['url'];
}

/** Cierra la página de pago abierta de un cobro que se canceló o se pagó por otro medio. */
function stripe_t_expirar(array $cobro): void
{
    if (empty($cobro['stripe_sesion']) || stripe_t_clave() === '') return;
    try { stripe_request('POST', '/v1/checkout/sessions/' . rawurlencode($cobro['stripe_sesion']) . '/expire', [], stripe_t_clave()); }
    catch (Throwable $e) { /* ya estaba cerrada o pagada */ }
}

/**
 * Consulta una sesión de pago y, si está pagada, marca su cobro.
 * @return string 'pagado' | 'ya_estaba' | 'no_aprobado' | 'ignorado' | 'devuelto'
 */
function stripe_t_confirmar(string $sesionId): string
{
    $s = stripe_t_sesion($sesionId);
    if ((int) ($s['metadata']['consultorio'] ?? 0) !== tenant_id()) return 'ignorado';   // de otro sistema o sede
    $cobro = cobro_por_id((int) ($s['metadata']['cobro'] ?? 0));
    if (!$cobro) return 'ignorado';
    if (($s['payment_status'] ?? '') !== 'paid') return 'no_aprobado';
    $pago = $s['payment_intent'] ?? '';
    if (is_array($pago)) $pago = $pago['id'] ?? '';
    if (!es_pago_stripe($pago)) return 'ignorado';
    if ((int) ($s['amount_total'] ?? 0) !== stripe_unidades((float) $cobro['monto'], (string) ($s['currency'] ?? ''))) return 'ignorado';

    if (cobro_marcar_pagado($cobro, $pago)) return 'pagado';
    $cobro = cobro_por_id((int) $cobro['id']) ?: $cobro;
    if ($cobro['mp_payment_id'] === $pago) return 'ya_estaba';

    // Pagó algo que ya estaba pagado o cancelado: se le devuelve.
    try {
        stripe_request('POST', '/v1/refunds', ['payment_intent' => $pago], stripe_t_clave());
        auditar('cobro_reembolsado', 'cobro', (int) $cobro['id'], 'Pago de más con Stripe: ' . $pago, tenant_id(), ['nombre' => 'Stripe']);
    } catch (StripeException $e) {
        if ($e->getCode() !== 400) throw $e;   // sin conexión: se reintenta con el siguiente aviso
        // 400: ya se había devuelto (el aviso y el regreso del paciente llegan a la vez) o no se puede.
        auditar('cobro_reembolso_error', 'cobro', (int) $cobro['id'], mb_substr($pago . ': ' . $e->getMessage(), 0, 200), tenant_id(), ['nombre' => 'Stripe']);
    }
    return 'devuelto';
}
