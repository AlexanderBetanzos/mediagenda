<?php
/**
 * Ajustes de la plataforma (consola del dueño). Aquí viven las credenciales de
 * Mercado Pago con las que MediOS cobra las suscripciones a los
 * consultorios. NO son del consultorio: por eso no están en /configuracion.
 *
 * Precedencia: lo guardado aquí manda sobre el archivo de secretos.
 */
require_once __DIR__ . '/../includes/functions.php';
require_platform_super();
require_once __DIR__ . '/../includes/stripe.php';
require_once __DIR__ . '/../includes/correo.php';
require_once __DIR__ . '/../includes/ia.php';
require_once __DIR__ . '/../includes/recordatorios.php';

$prueba  = null;   // resultado de "Probar conexión"
$correoPrueba = null;   // resultado de "Probar envío de correo"
$recResultado = null;   // resultado de "Enviar recordatorios ahora"
$errores = [];

/* El id de un admin de plataforma vive en `plataforma_admins`, no en `usuarios`:
   registrarlo como usuario_id en la bitácora apuntaría a otra persona. */
$actor = ['nombre' => (platform_admin()['nombre'] ?? 'Plataforma') . ' (plataforma)'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $accion = (string) ($_POST['accion'] ?? 'guardar');
    require __DIR__ . '/_stripe_acciones.php';

    if ($accion === 'limpiar') {
        guardar_plataforma_cfg(['mp_access_token' => '', 'mp_public_key' => '']);
        auditar('plataforma_mp_limpiar', 'plataforma', null, null, null, $actor);
        flash('Credenciales de Mercado Pago borradas. Vuelve a mandar el archivo de secretos.', 'warning');
        redirect('/platform/ajustes');
    }

    if ($accion === 'ia') {
        $pares = ['ia_limite_mes' => (string) max(0, (int) ($_POST['ia_limite_mes'] ?? 200))];
        // La llave es larga y se pega una vez: vacío significa "déjala", no "bórrala".
        $key = trim((string) ($_POST['anthropic_api_key'] ?? ''));
        if ($key !== '') {
            if (!preg_match('/^sk-ant-[A-Za-z0-9._-]{20,}$/', $key)) {
                flash('Esa no parece una API key de Anthropic (empieza con sk-ant-).', 'danger');
                redirect('/platform/ajustes');
            }
            $pares['anthropic_api_key'] = $key;
        }
        guardar_plataforma_cfg($pares);
        auditar('plataforma_ia_guardar', 'plataforma', null, implode(', ', array_keys($pares)), null, $actor);
        flash('Ajustes de IA clínica guardados.');
        redirect('/platform/ajustes');
    }

    if ($accion === 'avisos') {
        $lista = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) ($_POST['avisos_email'] ?? ''))))));
        $malos = array_filter($lista, fn ($x) => !filter_var($x, FILTER_VALIDATE_EMAIL));
        if ($malos) {
            flash('Este correo no es válido: ' . implode(', ', $malos), 'danger');
            redirect('/platform/ajustes');
        }
        guardar_plataforma_cfg(['avisos_email' => implode(', ', $lista)]);
        auditar('plataforma_avisos_guardar', 'plataforma', null, implode(', ', $lista), null, $actor);
        flash($lista ? 'Los avisos de registros y pagos llegarán a: ' . implode(', ', $lista) . '.'
                     : 'Sin correo de avisos: llegarán al correo con el que entras a la consola.');
        redirect('/platform/ajustes');
    }

    if ($accion === 'ia_limpiar') {
        guardar_plataforma_cfg(['anthropic_api_key' => '']);
        auditar('plataforma_ia_limpiar', 'plataforma', null, null, null, $actor);
        flash('Llave de IA borrada. La IA clínica queda apagada para todos.', 'warning');
        redirect('/platform/ajustes');
    }

    if ($accion === 'pixel') {
        // Vacío = apagar el Pixel. Solo dígitos: es lo que da Meta en el Administrador de eventos.
        $pixel = preg_replace('/\s+/', '', (string) ($_POST['meta_pixel_id'] ?? ''));
        if ($pixel !== '' && !preg_match('/^\d{10,20}$/', $pixel)) {
            flash('El ID del Pixel son solo números (15 o 16 dígitos normalmente).', 'danger');
            redirect('/platform/ajustes');
        }
        guardar_plataforma_cfg(['meta_pixel_id' => $pixel]);
        auditar('plataforma_pixel_guardar', 'plataforma', null, $pixel === '' ? 'apagado' : $pixel, null, $actor);
        flash($pixel === '' ? 'Meta Pixel apagado.' : 'Meta Pixel guardado. Ya mide la landing y los registros.');
        redirect('/platform/ajustes');
    }

    if ($accion === 'precios') {
        // Solo cambia lo que cobran las suscripciones NUEVAS: las que ya están
        // en Mercado Pago conservan el monto con el que se crearon.
        $cambios = [];
        $up = db()->prepare('UPDATE planes SET precio = ? WHERE clave = ?');
        foreach (planes_mp() as $k => $pl) {
            $nuevo = round((float) str_replace([',', '$', ' '], '', (string) ($_POST['precio'][$k] ?? '')), 2);
            if ($nuevo < 10 || $nuevo > 100000) {
                flash('Revisa el precio de ' . $pl['nombre'] . ': debe ser un monto entre $10 y $100,000.', 'danger');
                redirect('/platform/ajustes#precios');
            }
            if ($nuevo !== round($pl['precio'], 2)) {
                $up->execute([$nuevo, $k]);
                $cambios[] = $pl['nombre'] . ' $' . number_format($pl['precio']) . ' → $' . number_format($nuevo);
            }
        }
        guardar_plataforma_cfg(['precios_version' => date('Y-m-d')]);
        if ($cambios) auditar('plataforma_precios', 'plataforma', null, implode(' · ', $cambios), null, $actor);
        flash($cambios ? 'Precios actualizados: ' . implode(' · ', $cambios) : 'Sin cambios en los precios.');
        redirect('/platform/ajustes#precios');
    }

    if ($accion === 'guardar') {
        ['nuevos' => $nuevos, 'errores' => $errores] =
            mp_credenciales_desde_post($_POST, mp_access_token(), mp_public_key());

        if (!$errores && $nuevos) {
            guardar_plataforma_cfg($nuevos);
            auditar('plataforma_mp_guardar', 'plataforma', null, implode(', ', array_keys($nuevos)), null, $actor);
            flash('Credenciales guardadas.');
            redirect('/platform/ajustes');
        }
        if (!$errores && !$nuevos) {
            flash('No escribiste ninguna credencial nueva; no se cambió nada.', 'info');
            redirect('/platform/ajustes');
        }
    }

    if ($accion === 'probar') {
        try {
            $me = mp_request('GET', '/users/me');
            $prueba = ['ok' => true, 'datos' => $me];
        } catch (Throwable $e) {
            $prueba = ['ok' => false, 'mensaje' => $e->getMessage()];
        }
    }

    if ($accion === 'probar_correo') {
        $dest = trim((string) ($_POST['correo_dest'] ?? ''));
        if (!filter_var($dest, FILTER_VALIDATE_EMAIL)) {
            $correoPrueba = ['ok' => false, 'mensaje' => 'Escribe un correo válido para la prueba.'];
        } else {
            $cuerpo = 'Este es un <strong>correo de prueba</strong> de ' . e(APP_NAME) . '.<br><br>'
                . 'Si lo recibes, el envío de correos funciona. Si llegó a <strong>spam</strong>, '
                . 'revisa los registros SPF/DKIM del dominio del remitente.';
            $html      = correo_layout('Prueba de envío', $cuerpo);
            $asuntoEnc = '=?UTF-8?B?' . base64_encode('Prueba de envío · ' . APP_NAME) . '?=';
            $transcripcion = '';

            if (smtp_configurado()) {
                // Enviamos por SMTP directo para poder mostrar la conversación y
                // diagnosticar (conexión, TLS, autenticación, destinatario).
                $dom = substr(strrchr(CORREO_FROM, '@'), 1) ?: 'localhost';
                $cab = [
                    'MIME-Version' => '1.0', 'Content-Type' => 'text/html; charset=UTF-8',
                    'Content-Transfer-Encoding' => '8bit',
                    'From' => CORREO_FROM_NAME . ' <' . CORREO_FROM . '>', 'Reply-To' => CORREO_FROM,
                    'Date' => date('r'), 'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@' . $dom . '>',
                    'X-Mailer' => APP_NAME,
                ];
                try {
                    $r = smtp_enviar($dest, $asuntoEnc, $html, $cab);
                    $ok = $r['ok']; $transcripcion = $r['log'];
                    correo_log($dest, 'Prueba de envío', $ok, $ok ? 'SMTP (prueba)' : 'SMTP prueba falló');
                } catch (Throwable $e) {
                    $ok = false; $transcripcion = '! Excepción: ' . $e->getMessage();
                }
                $via = 'SMTP (' . SMTP_HOST . ')';
            } else {
                $ok  = enviar_correo($dest, 'Prueba de envío · ' . APP_NAME, $html);
                $via = 'mail() de PHP';
            }

            auditar('plataforma_correo_prueba', 'plataforma', null,
                    $dest . ' vía ' . strip_tags($via) . ' → ' . ($ok ? 'ok' : 'fallo'), null, $actor);
            $correoPrueba = [
                'ok'      => $ok,
                'dest'    => $dest,
                'via'     => $via,
                'log'     => $transcripcion,
                'mensaje' => $ok
                    ? 'Enviado por ' . $via . '. Revisa la bandeja (y spam) de ' . $dest . '.'
                    : 'Falló el envío por ' . $via . '. Revisa el detalle abajo.',
            ];
        }
    }

    if ($accion === 'recordatorios_ahora') {
        // Dispara los recordatorios manualmente (mismo motor que el cron). Sirve
        // para verificar sin depender de que el cron/token estén configurados.
        $fecha = trim((string) ($_POST['rec_fecha'] ?? '')) ?: null;
        try {
            $r = recordatorios_enviar($fecha);
            auditar('plataforma_recordatorios_manual', 'plataforma', null,
                    "{$r['fecha']}: {$r['procesadas']} citas, {$r['correos']} correos, {$r['whatsapp']} WhatsApp", null, $actor);
            $recResultado = ['ok' => true] + $r;
        } catch (Throwable $e) {
            $recResultado = ['ok' => false, 'mensaje' => $e->getMessage()];
        }
    }
}

/* Consumo de IA del mes en curso: la plataforma paga esto, así que se ve. */
$iaMes = ['usos' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'consultorios' => 0];
$iaTop = [];
try {
    $q = db()->prepare(
        'SELECT COUNT(*) AS consultorios, COALESCE(SUM(usos),0) AS usos,
                COALESCE(SUM(tokens_in),0) AS tokens_in, COALESCE(SUM(tokens_out),0) AS tokens_out
         FROM ia_uso WHERE periodo = ?'
    );
    $q->execute([date('Y-m')]);
    $iaMes = $q->fetch() ?: $iaMes;

    $q = db()->prepare(
        'SELECT u.consultorio_id, u.usos, u.tokens_in, u.tokens_out, c.nombre
         FROM ia_uso u LEFT JOIN consultorios c ON c.id = u.consultorio_id
         WHERE u.periodo = ? ORDER BY u.usos DESC LIMIT 8'
    );
    $q->execute([date('Y-m')]);
    $iaTop = $q->fetchAll();
} catch (Throwable $e) { /* la tabla ia_uso aún no existe */ }

/* Últimas líneas de la bitácora de correos, para diagnosticar entregas. */
$correoLog = '';
if (is_file(correo_log_path())) {
    $lineas = @file(correo_log_path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $correoLog = implode("\n", array_slice($lineas, -15));
}

$token   = mp_access_token();
$public  = mp_public_key();
$enDB    = plataforma_cfg('mp_access_token') !== '' || plataforma_cfg('mp_public_key') !== '';
$sandbox = mp_es_sandbox();

$titulo  = 'Ajustes';
$platNav = 'ajustes';
include __DIR__ . '/_head.php';
?>
<h1 class="h3 mb-1"><i class="bi bi-gear"></i> Ajustes de la plataforma</h1>
<p class="text-muted">Credenciales con las que <strong><?= e(APP_NAME) ?></strong> cobra las suscripciones a los consultorios.</p>

<?php foreach (get_flash() as $f): ?>
<div class="alert alert-<?= e($f['tipo']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>

<?php if ($errores): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errores as $err) echo '<li>' . e($err) . '</li>'; ?></ul></div>
<?php endif; ?>

<?php if ($prueba !== null): ?>
    <?php if ($prueba['ok']): ?>
    <div class="alert alert-success">
        <i class="bi bi-check-circle"></i> <strong>Conexión correcta.</strong>
        Cuenta <code><?= e($prueba['datos']['nickname'] ?? '—') ?></code>
        · <?= e($prueba['datos']['email'] ?? '') ?>
        · país <?= e($prueba['datos']['site_id'] ?? '—') ?>
    </div>
    <?php else: ?>
    <div class="alert alert-danger">
        <i class="bi bi-x-circle"></i> <strong>No se pudo conectar.</strong> <?= e($prueba['mensaje']) ?>
    </div>
    <?php endif; ?>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-credit-card"></i> Mercado Pago</span>
                <?php if (!mp_configurado()): ?>
                    <span class="badge bg-secondary">Sin configurar</span>
                <?php elseif ($sandbox): ?>
                    <span class="badge bg-warning text-dark">Modo pruebas</span>
                <?php else: ?>
                    <span class="badge bg-success">Producción</span>
                <?php endif; ?>
            </div>
            <form method="post" class="card-body">
                <?= csrf_field() ?>
                <input type="hidden" name="accion" value="guardar">

                <div class="mb-3">
                    <label class="form-label">Access Token</label>
                    <input type="password" name="mp_access_token" class="form-control" autocomplete="off"
                           placeholder="<?= $token !== '' ? e(secreto_enmascarado($token)) : 'APP_USR-… o TEST-…' ?>">
                    <div class="form-text">
                        <?php if ($token !== ''): ?>
                            Hay uno guardado. Déjalo vacío para conservarlo; escribe uno nuevo para reemplazarlo.
                        <?php else: ?>
                            Panel de Mercado Pago → Tus integraciones → Credenciales.
                        <?php endif; ?>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Public Key</label>
                    <input type="text" name="mp_public_key" class="form-control" autocomplete="off"
                           placeholder="<?= $public !== '' ? e(secreto_enmascarado($public)) : 'APP_USR-… o TEST-…' ?>">
                    <div class="form-text">Se usa en el navegador para pintar el formulario de tarjeta. No es secreta.</div>
                </div>

                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Guardar</button>
                    <button class="btn btn-outline-secondary" name="accion" value="probar" <?= mp_configurado() ? '' : 'disabled' ?>>
                        <i class="bi bi-plug"></i> Probar conexión
                    </button>
                    <?php if ($enDB): ?>
                    <button class="btn btn-outline-danger ms-auto" name="accion" value="limpiar"
                            onclick="return confirm('¿Borrar las credenciales guardadas? Los cobros dejarán de funcionar hasta que pongas otras (o las del archivo de secretos).')">
                        <i class="bi bi-trash"></i> Borrar
                    </button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><i class="bi bi-info-circle"></i> De dónde salen hoy</div>
            <div class="card-body small">
                <p>
                    <?php if ($enDB): ?>
                        De <strong>esta pantalla</strong> (guardadas en la base de datos).
                    <?php elseif (mp_configurado()): ?>
                        Del <strong>archivo de secretos</strong> (<code>mediagenda_secrets.php</code>),
                        fuera de <code>public_html</code>. Lo que guardes aquí tendrá prioridad sobre él.
                    <?php else: ?>
                        No hay credenciales en ningún lado: <strong>los pagos están deshabilitados</strong>.
                        El resto del sistema funciona igual.
                    <?php endif; ?>
                </p>
                <hr>
                <p class="text-muted mb-2">
                    <i class="bi bi-shield-lock"></i>
                    Estas credenciales son <strong>tuyas</strong>, no del consultorio. Por eso no aparecen
                    en <code>/configuracion</code>: esa pantalla la ve el administrador de cada consultorio,
                    y con tu Access Token podría cobrar a tu nombre.
                </p>
                <p class="text-muted mb-0">
                    Guardadas aquí quedan en texto plano en la base. Si te preocupa un volcado de la base,
                    déjalas en el archivo de secretos y usa esta pantalla solo para consultarlas.
                </p>
            </div>
        </div>
    </div>
</div>

<!-- Meta Pixel: mide los anuncios de Facebook/Instagram -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-meta"></i> Meta Pixel (anuncios)</span>
                <?php if (meta_pixel_id() !== ''): ?>
                    <span class="badge bg-success">Activo</span>
                <?php else: ?>
                    <span class="badge bg-secondary">Apagado</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    Mide qué anuncios traen registros. Solo se carga en la landing y en el registro, y
                    avisa a Meta cuando alguien crea su cuenta (<code>CompleteRegistration</code>,
                    <code>StartTrial</code> o <code>InitiateCheckout</code>). <strong>Nunca</strong> se carga en
                    micrositios, portal del paciente ni pantallas clínicas.
                </p>
                <form method="post" class="row g-3 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="pixel">
                    <div class="col-md-8">
                        <label class="form-label">ID del Pixel / conjunto de datos</label>
                        <input name="meta_pixel_id" class="form-control" inputmode="numeric" autocomplete="off"
                               value="<?= e(plataforma_cfg('meta_pixel_id')) ?>" placeholder="Ej. 1234567890123456">
                        <div class="form-text">Déjalo vacío y guarda para apagarlo.</div>
                    </div>
                    <div class="col-md-4">
                        <button class="btn btn-primary w-100"><i class="bi bi-check-lg"></i> Guardar</button>
                    </div>
                </form>
            </div>
        </div>

<!-- Precios de los planes: los lee la landing, el registro y Mercado Pago -->
        <div class="card mb-4" id="precios">
            <div class="card-header"><i class="bi bi-tags"></i> Precios de los planes</div>
            <div class="card-body">
                <p class="text-muted small">
                    Precio mensual con IVA incluido. Se ve al instante en la landing y en el registro, y es lo que
                    Mercado Pago cobra a las suscripciones <strong>nuevas</strong>. Quien ya paga conserva su precio.
                </p>
                <form method="post" class="row g-3 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="precios">
                    <?php foreach (planes_mp() as $k => $pl): ?>
                    <div class="col-md-3">
                        <label class="form-label"><?= e($pl['nombre']) ?></label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input name="precio[<?= e($k) ?>]" class="form-control" inputmode="decimal" required
                                   value="<?= e(rtrim(rtrim(number_format($pl['precio'], 2, '.', ''), '0'), '.')) ?>">
                            <span class="input-group-text">MXN</span></div>
                    </div>
                    <?php endforeach; ?>
                    <div class="col-md-3">
                        <button class="btn btn-primary w-100"><i class="bi bi-check-lg"></i> Guardar precios</button>
                    </div>
                </form>
            </div>
        </div>

<?php require __DIR__ . '/_stripe.php'; ?>
<!-- IA clínica: la llave es NUESTRA y el consumo lo pagamos nosotros -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-stars"></i> IA clínica</span>
                <?php if (ia_configurada()): ?>
                    <span class="badge bg-success">Activa</span>
                <?php else: ?>
                    <span class="badge bg-secondary">Sin llave</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    Esta llave es de la plataforma, no de los consultorios: un médico no administra
                    una API key. La contrapartida es que <strong>el consumo lo pagas tú</strong>, así que
                    cada uso se mide por consultorio y hay tope mensual.
                </p>
                <form method="post" class="row g-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="ia">
                    <div class="col-md-8">
                        <label class="form-label">API key de Anthropic</label>
                        <input name="anthropic_api_key" class="form-control" autocomplete="off"
                               placeholder="<?= ia_configurada() ? 'Guardada. Escribe una nueva solo si quieres cambiarla.' : 'sk-ant-…' ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Tope por consultorio / mes</label>
                        <input type="number" min="0" name="ia_limite_mes" class="form-control"
                               value="<?= e(plataforma_cfg('ia_limite_mes', '200')) ?>">
                        <div class="form-text">0 = apagada para todos.</div>
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Guardar</button>
                        <?php if (ia_configurada()): ?>
                        <button name="accion" value="ia_limpiar" class="btn btn-outline-danger"
                                onclick="return confirm('¿Borrar la llave? La IA clínica se apaga para todos los consultorios.')">
                            Borrar llave
                        </button>
                        <?php endif; ?>
                    </div>
                </form>

                <?php $costo = ia_costo_usd((int) $iaMes['tokens_in'], (int) $iaMes['tokens_out']); ?>
                <hr>
                <div class="d-flex flex-wrap gap-4 mb-3">
                    <div>
                        <div class="text-muted small text-uppercase">Consultas este mes</div>
                        <div class="h4 mb-0"><?= (int) $iaMes['usos'] ?></div>
                    </div>
                    <div>
                        <div class="text-muted small text-uppercase">Consultorios usándola</div>
                        <div class="h4 mb-0"><?= (int) $iaMes['consultorios'] ?></div>
                    </div>
                    <div>
                        <div class="text-muted small text-uppercase">Costo estimado</div>
                        <div class="h4 mb-0">US$<?= number_format($costo, 2) ?></div>
                    </div>
                </div>
                <?php if ($iaTop): ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Consultorio</th><th class="text-end">Consultas</th><th class="text-end">Costo est.</th></tr></thead>
                        <tbody>
                        <?php foreach ($iaTop as $t): ?>
                            <tr>
                                <td><?= e($t['nombre'] ?: ('#' . (int) $t['consultorio_id'])) ?></td>
                                <td class="text-end"><?= (int) $t['usos'] ?></td>
                                <td class="text-end">US$<?= number_format(ia_costo_usd((int) $t['tokens_in'], (int) $t['tokens_out']), 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <p class="text-muted small mb-0">Nadie la ha usado este mes.</p>
                <?php endif; ?>
            </div>
        </div>

<!-- ── Diagnóstico de correo ──────────────────────────────────────────── -->
<div class="row g-3 mt-1">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-envelope-paper"></i> Envío de correos</div>
            <div class="card-body">
                <?php if ($correoPrueba !== null): ?>
                    <div class="alert alert-<?= $correoPrueba['ok'] ? 'success' : 'danger' ?> py-2">
                        <i class="bi bi-<?= $correoPrueba['ok'] ? 'check-circle' : 'x-circle' ?>"></i>
                        <?= e($correoPrueba['mensaje']) ?>
                    </div>
                    <?php if (!empty($correoPrueba['log'])): ?>
                        <div class="small fw-semibold mb-1">Conversación SMTP</div>
                        <pre class="small bg-body-secondary rounded p-2 mb-3" style="max-height:220px;overflow:auto"><?= e($correoPrueba['log']) ?></pre>
                    <?php endif; ?>
                <?php endif; ?>

                <p class="text-muted small mb-3">
                    Transporte activo:
                    <?php if (smtp_configurado()): ?>
                        <span class="badge bg-success">SMTP</span> <code><?= e(SMTP_HOST) ?></code>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark">mail() de PHP</span>
                        — poco fiable en hosting compartido. Configura SMTP en los secretos.
                    <?php endif; ?>
                    <br>Remitente: <strong><?= e(CORREO_FROM_NAME) ?> &lt;<?= e(CORREO_FROM) ?>&gt;</strong>.
                    Manda una prueba para confirmar que el hosting entrega.
                </p>

                <form method="post" class="row g-2 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="probar_correo">
                    <div class="col-sm-8">
                        <label class="form-label small">Enviar prueba a</label>
                        <input type="email" name="correo_dest" class="form-control" required
                               placeholder="tucorreo@ejemplo.com"
                               value="<?= e($correoPrueba['dest'] ?? platform_admin()['email'] ?? '') ?>">
                    </div>
                    <div class="col-sm-4">
                        <button class="btn btn-primary w-100"><i class="bi bi-send"></i> Enviar prueba</button>
                    </div>
                </form>

                <hr>
                <?php /* A dónde llegan los avisos de "Nuevo registro" y "Nuevo pago". */ ?>
                <form method="post" class="row g-2 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="avisos">
                    <div class="col-sm-8">
                        <label class="form-label small fw-semibold"><i class="bi bi-bell"></i> Mandar avisos de registros y pagos a</label>
                        <input type="text" name="avisos_email" class="form-control"
                               placeholder="<?= e(platform_admin()['email'] ?? 'tucorreo@gmail.com') ?>"
                               value="<?= e(plataforma_cfg('avisos_email')) ?>">
                        <div class="form-text">Puede ser tu Gmail personal; varios separados por coma. Vacío = el correo con el que entras aquí
                            (<?= e(platform_admin()['email'] ?? '') ?>).</div>
                    </div>
                    <div class="col-sm-4">
                        <button class="btn btn-outline-primary w-100"><i class="bi bi-check-lg"></i> Guardar</button>
                    </div>
                </form>

                <?php if ($correoLog !== ''): ?>
                <hr>
                <div class="small fw-semibold mb-1">Bitácora (últimos envíos)</div>
                <pre class="small bg-body-secondary rounded p-2 mb-0" style="max-height:220px;overflow:auto"><?= e($correoLog) ?></pre>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card mb-3">
            <div class="card-header"><i class="bi bi-alarm"></i> Recordatorios de cita</div>
            <div class="card-body">
                <?php if ($recResultado !== null): ?>
                    <?php if ($recResultado['ok']): ?>
                        <div class="alert alert-success py-2 small">
                            <i class="bi bi-check-circle"></i>
                            <?= (int) $recResultado['procesadas'] ?> citas procesadas ·
                            <strong><?= (int) $recResultado['correos'] ?> correos enviados</strong>
                            <?php if ((int) ($recResultado['whatsapp'] ?? 0) > 0): ?>
                                · <strong><?= (int) $recResultado['whatsapp'] ?> por WhatsApp</strong>
                            <?php endif; ?>
                            para el <?= e($recResultado['fecha']) ?>.
                            <?php if ((int) $recResultado['procesadas'] === 0): ?>
                                <br>No había citas pendientes de recordatorio ese día.
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-danger py-2 small">
                            <i class="bi bi-x-circle"></i> <?= e($recResultado['mensaje']) ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <p class="text-muted small mb-2">
                    Normalmente los envía el cron una vez al día
                    (<code>cron/recordatorios.php</code>). Aquí puedes dispararlos
                    a mano para verificar. No duplica: cada cita se marca al enviarse.
                </p>
                <form method="post" class="row g-2 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="accion" value="recordatorios_ahora">
                    <div class="col-7">
                        <label class="form-label small">Citas del día</label>
                        <input type="date" name="rec_fecha" class="form-control form-control-sm"
                               value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>">
                    </div>
                    <div class="col-5">
                        <button class="btn btn-outline-primary btn-sm w-100"><i class="bi bi-send"></i> Enviar ahora</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-shield-check"></i> Si no llegan los correos</div>
            <div class="card-body small">
                <ol class="ps-3 mb-2">
                    <?php if (!smtp_configurado()): ?>
                    <li class="mb-2"><strong>Configura SMTP</strong> (lo más importante):
                        <code>mail()</code> de PHP casi nunca entrega en hosting compartido.
                        Crea un buzón del dominio y define <code>SMTP_HOST/PORT/USER/PASS</code>
                        en <code>mediagenda_secrets.php</code> (hay ejemplo en
                        <code>secrets.sample.php</code>).</li>
                    <?php endif; ?>
                    <li class="mb-2"><strong>Manda una prueba</strong> aquí y mira la conversación
                        SMTP: dice exactamente dónde falla (conexión, TLS, usuario/contraseña).</li>
                    <li class="mb-2"><strong>Revisa spam</strong> en el correo de destino.</li>
                    <li class="mb-2"><strong>SPF/DKIM del dominio</strong>
                        <code><?= e(substr(strrchr(CORREO_FROM, '@'), 1)) ?></code>:
                        el dominio debe autorizar al servidor que envía. En el DNS agrega el
                        registro SPF de tu hosting y activa DKIM.</li>
                    <li class="mb-2"><strong>El remitente debe ser del dominio del sitio</strong>
                        (ya lo es: <code><?= e(CORREO_FROM) ?></code>) y coincidir con el buzón SMTP.</li>
                    <li><strong>Correo del paciente:</strong> en el agendado en línea el correo es
                        opcional; sin él no hay a quién enviar el comprobante.</li>
                </ol>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/_foot.php'; ?>
