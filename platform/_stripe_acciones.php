<?php
/** Acciones del apartado Stripe de /platform/ajustes (usa $accion y $actor). */
if (!function_exists('stripe_conectar')) exit;

if ($accion === 'stripe_limpiar') {
    stripe_quitar_avisos();
    guardar_plataforma_cfg(['stripe_secret_key' => '', 'stripe_webhook_secret' => '', 'stripe_webhook_id' => '', 'stripe_activo' => '0']);
    auditar('plataforma_stripe_limpiar', 'plataforma', null, null, null, $actor);
    flash('Stripe desconectado. Los clientes nuevos de fuera de México vuelven a Mercado Pago.', 'warning');
    redirect('/platform/ajustes#stripe');
}

if ($accion === 'stripe') {
    $pares = ['stripe_prueba_cid' => (string) max(0, (int) ($_POST['stripe_prueba_cid'] ?? 0)),
              'stripe_activo'     => !empty($_POST['stripe_activo']) ? '1' : '0'];
    foreach (planes_mp() as $k => $pl) {
        $txt = str_replace([',', '$', ' '], '', (string) ($_POST['usd'][$k] ?? ''));
        if ($txt === '') { $pares['stripe_usd_' . $k] = ''; continue; }
        $v = is_numeric($txt) ? round((float) $txt, 2) : 0;
        if ($v < 1 || $v > 10000) {
            flash('Revisa el precio en dólares de ' . $pl['nombre'] . ': debe ser un monto entre 1 y 10,000.', 'danger');
            redirect('/platform/ajustes#stripe');
        }
        $pares['stripe_usd_' . $k] = (string) $v;
    }
    $clave = trim((string) ($_POST['stripe_secret_key'] ?? ''));
    try {
        if ($clave !== '') stripe_conectar($clave);
    } catch (Throwable $e) {
        flash('No se conectó Stripe: ' . $e->getMessage(), 'danger');
        redirect('/platform/ajustes#stripe');
    }
    guardar_plataforma_cfg($pares);
    auditar('plataforma_stripe_guardar', 'plataforma', null, ($clave !== '' ? 'clave nueva · ' : '') . ($pares['stripe_activo'] === '1' ? 'encendido' : 'apagado'), null, $actor);
    if (stripe_encendido())                                  flash('Listo: los clientes de fuera de México ya pagan en dólares con Stripe.');
    elseif (stripe_configurado() && stripe_es_prueba())      flash('Guardado en modo de prueba: solo lo usa el consultorio de prueba.', 'info');
    elseif ($pares['stripe_activo'] === '1')                 flash('Guardado, pero todavía no cobra: faltan la clave o algún precio en dólares.', 'warning');
    else                                                     flash('Guardado. Stripe sigue apagado.', 'info');
    redirect('/platform/ajustes#stripe');
}
