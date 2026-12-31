<?php
/**
 * Funciones de ayuda: sesión, autenticación, seguridad y utilidades.
 */
require_once __DIR__ . '/../config/config.php';

if (session_status() === PHP_SESSION_NONE) {
    // Cookie de sesión fuera del alcance de JavaScript, sin viajar en peticiones
    // de otros sitios y, en HTTPS, solo por canal cifrado.
    $__https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // PHP borra por defecto las sesiones a los 24 min sin uso, antes que el cierre por
    // inactividad del consultorio (hasta 240 min, ver sesion_inactividad()).
    ini_set('session.gc_maxlifetime', '28800');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $__https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

/*
 * En producción display_errors está apagado y un error fatal deja la página en
 * blanco (500). Al dueño de la plataforma (sesión de /platform, también cuando
 * entra a un consultorio) se le muestra el mensaje para poder diagnosticarlo;
 * los consultorios y pacientes nunca lo ven.
 */
register_shutdown_function(function () {
    $err = error_get_last();
    if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
    if (empty($_SESSION['plataforma_admin']) || ini_get('display_errors') === '1') return;
    echo '<pre style="white-space:pre-wrap;background:#fff3cd;color:#000;padding:12px;margin:12px;border:1px solid #e0b000;font:13px monospace">'
        . htmlspecialchars('Error (visible solo para la plataforma): ' . $err['message'] . "\n" . $err['file'] . ':' . $err['line'], ENT_QUOTES, 'UTF-8')
        . '</pre>';
});

/* --------------------------------------------------------------------
 *  Multi-tenant: contexto del consultorio (tenant) activo
 * ------------------------------------------------------------------ */

/**
 * Fija el consultorio activo sin sesión. Lo usan las páginas públicas que sí
 * pertenecen a un tenant (el link de pago, el webhook de cobros), donde el
 * consultorio se deduce del token o de la URL, no de quién esté conectado.
 * Invalida las cachés que dependen del tenant.
 */
function tenant_forzar(int $id): void
{
    tenant_override($id);
    tenant(true);
    cfg_all(true);
    modulos_activos(true);
    aplicar_zona_horaria();
}

/** Getter/setter del override de tenant. Sin argumento, solo consulta. */
function tenant_override(?int $id = null, bool $limpiar = false): ?int
{
    static $override = null;
    if ($limpiar)         $override = null;
    elseif ($id !== null) $override = $id;
    return $override;
}

/** ID del consultorio activo: el forzado, el del usuario o paciente en sesión, o 1 (público). */
function tenant_id(): int
{
    if (($forzado = tenant_override()) !== null)         return $forzado;
    if (isset($_SESSION['usuario']['consultorio_id']))  return (int) $_SESSION['usuario']['consultorio_id'];
    if (isset($_SESSION['paciente']['consultorio_id'])) return (int) $_SESSION['paciente']['consultorio_id'];
    return 1;
}

/* --------------------------------------------------------------------
 *  Portal del paciente (sesión separada de la del personal)
 * ------------------------------------------------------------------ */

/** Paciente en sesión (portal), o null. */
function current_paciente(): ?array
{
    return $_SESSION['paciente'] ?? null;
}

/** Exige sesión de paciente; si no, manda al login del portal. */
function require_paciente(): void
{
    if (!isset($_SESSION['paciente'])) {
        redirect('/portal/login');
    }
    // El portal es un módulo de plan: si el consultorio deja de incluirlo (p. ej.
    // al terminar la prueba y quedarse en Básico), la sesión del paciente muere.
    if (!modulo_activo('portal')) {
        unset($_SESSION['paciente']);
        redirect('/portal/login?inactivo=1');
    }
}

/** ¿El usuario en sesión es súper-administrador (dueño del producto)? */
function es_superadmin(): bool
{
    return !empty($_SESSION['usuario']['es_superadmin']);
}

/** Fila del consultorio activo (cacheada). null si la tabla aún no existe. */
function tenant(bool $reset = false): ?array
{
    static $cache = [];
    $tid = tenant_id();
    if ($reset) { $cache = []; return null; }
    if (array_key_exists($tid, $cache)) return $cache[$tid] ?: null;
    $cache[$tid] = false;
    try {
        $st = db()->prepare('SELECT * FROM consultorios WHERE id = ?');
        $st->execute([$tid]);
        $cache[$tid] = $st->fetch() ?: false;
    } catch (Throwable $e) { /* tabla consultorios aún no creada */ }
    return $cache[$tid] ?: null;
}

/** Días restantes de prueba (negativo si ya venció). null si no aplica. */
function trial_dias_restantes(): ?int
{
    $t = tenant();
    if (!$t || empty($t['trial_fin'])) return null;
    return (int) floor((strtotime($t['trial_fin']) - strtotime('today')) / 86400);
}

/** ¿La fila $id de $tabla pertenece al consultorio activo? (anti cross-tenant) */
function pertenece_al_tenant(string $tabla, int $id): bool
{
    $permitidas = ['pacientes', 'usuarios', 'citas', 'consultas', 'recetas', 'facturas', 'archivos', 'productos',
                   'servicios', 'presupuestos', 'hosp_estancias', 'recursos', 'sucursales', 'cuestionarios', 'cuestionario_respuestas'];
    if ($id <= 0 || !in_array($tabla, $permitidas, true)) return false;
    $st = db()->prepare("SELECT 1 FROM $tabla WHERE id = ? AND consultorio_id = ?");
    $st->execute([$id, tenant_id()]);
    return (bool) $st->fetchColumn();
}

/** ¿El consultorio está bloqueado (prueba vencida, suspendido o suscripción terminada)? */
function tenant_bloqueado(): bool
{
    $t = tenant();
    if (!$t) return false;
    // Membresía activa (incluye la activación manual desde la plataforma) manda:
    // nunca se bloquea, aunque haya restos de una suscripción MP cancelada.
    if (($t['estado'] ?? '') === 'activa') return false;
    if (in_array($t['estado'], ['suspendida', 'expirada'], true)) return true;
    if ($t['estado'] === 'trial' && (trial_dias_restantes() ?? 0) < 0) return true;
    // Suscripción cancelada/pausada: acceso hasta el fin del periodo ya pagado.
    if (in_array($t['mp_estado'] ?? '', ['cancelled', 'paused'], true)
        && !empty($t['proximo_cobro'])
        && strtotime($t['proximo_cobro']) < strtotime('today')) {
        return true;
    }
    return false;
}

/* --------------------------------------------------------------------
 *  Entitlements: módulos activos según el plan del consultorio
 * ------------------------------------------------------------------ */

/* --------------------------------------------------------------------
 *  Prueba gratis: qué plan la incluye
 *
 *  Vive aquí, y no en auth/registro.php, porque la landing tiene que poder
 *  preguntarlo para rotular sus botones. Cuando el texto vivía en la landing y
 *  la regla en el registro, los tres planes decían "Probarlo 15 días gratis" y
 *  dos de ellos mandaban directo a pagar.
 * ------------------------------------------------------------------ */

/** Días que dura la prueba gratis. */
function trial_dias_oferta(): int
{
    return 15;
}

/**
 * ¿Este plan incluye prueba gratis sin tarjeta?
 * Desde nov-2026, los tres planes: quien elegía Básico o Clínica caía directo
 * al pago, no pagaba y volvía a registrarse con otro correo para probar el
 * Profesional (cuentas duplicadas). Ahora todos prueban 15 días con el plan
 * que eligieron y pagan al terminar.
 */
function plan_con_prueba(string $clave): bool
{
    return true;
}

/** Texto del botón de un plan en la landing, según lo que ese plan hace de verdad. */
function plan_cta(string $clave): string
{
    return plan_con_prueba($clave)
        ? t('Probarlo') . ' ' . trial_dias_oferta() . ' ' . t('días gratis')
        : t('Elegir este plan');
}

/**
 * Módulos activos para el consultorio en sesión.
 * Devuelve ['*'] cuando aplica acceso total (fail-open): súper-admin, sin
 * tenant, en prueba vigente, plan sin mapeo, o tablas aún no creadas. Así
 * ninguna función desaparece por accidente; el gating real solo recorta
 * cuando el plan define explícitamente su lista de módulos.
 */
function modulos_activos(bool $reset = false): array
{
    static $cache = [];
    if ($reset) { $cache = []; return ['*']; }
    if (es_superadmin()) return ['*'];

    $tid = tenant_id();
    if (isset($cache[$tid])) return $cache[$tid];

    $t = tenant();
    // Sin tenant o en prueba vigente: acceso completo para evaluar.
    if (!$t || ($t['estado'] === 'trial' && (trial_dias_restantes() ?? 1) >= 0)) {
        return $cache[$tid] = ['*'];
    }

    try {
        $st = db()->prepare('SELECT modulo_clave FROM plan_modulos WHERE plan_clave = ?');
        $st->execute([$t['plan'] ?? '']);
        $mods = $st->fetchAll(PDO::FETCH_COLUMN);

        // Overrides por consultorio (add-ons activan, activo=0 desactiva).
        $ov = db()->prepare('SELECT modulo_clave, activo FROM consultorio_modulos WHERE consultorio_id = ?');
        $ov->execute([$tid]);
        $overrides = $ov->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($overrides as $clave => $on) {
            if ($on) { $mods[] = $clave; } else { $mods = array_diff($mods, [$clave]); }
        }

        // Plan sin mapeo y sin overrides: fail-open (no bloquear).
        if (!$mods && !$overrides) return $cache[$tid] = ['*'];
        return $cache[$tid] = array_values(array_unique($mods));
    } catch (Throwable $e) {
        return $cache[$tid] = ['*']; // tablas de planes aún no creadas
    }
}

/** ¿El consultorio activo tiene contratado el módulo $clave? */
function modulo_activo(string $clave): bool
{
    $m = modulos_activos();
    return in_array('*', $m, true) || in_array($clave, $m, true);
}

/**
 * ¿El consultorio $cid tiene contratado el módulo $clave?
 * Para contextos donde aún no hay sesión y por tanto tenant_id() no sirve:
 * el login del portal resuelve el consultorio a partir del paciente.
 */
function modulo_activo_en(int $cid, string $clave): bool
{
    $previo = tenant_override();
    tenant_override($cid);
    $ok = modulo_activo($clave);
    $previo === null ? tenant_override(null, true) : tenant_override($previo);
    return $ok;
}

/** Exige que el módulo esté activo; si no, redirige a la página de planes. */
function require_modulo(string $clave): void
{
    if (!modulo_activo($clave)) {
        flash('Esa función no está incluida en tu plan. Mejora tu plan para activarla.', 'warning');
        redirect('/pagos/index');
    }
}

/**
 * Igual que require_modulo(), pero para endpoints que responden JSON: un
 * redirect 302 llegaría al fetch como HTML y reventaría el parseo sin decir
 * por qué. Aquí el front recibe un 403 que sí puede mostrar.
 */
function require_modulo_json(string $clave): void
{
    if (!modulo_activo($clave)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => t('Esa función no está incluida en tu plan.')]);
        exit;
    }
}

/* --------------------------------------------------------------------
 *  Configuración del consultorio (clave-valor, POR consultorio)
 * ------------------------------------------------------------------ */

/** Devuelve los ajustes del consultorio activo (cacheado por tenant). */
function cfg_all(bool $reset = false): array
{
    static $cache = [];
    if ($reset) { $cache = []; return []; }
    $tid = tenant_id();
    if (isset($cache[$tid])) return $cache[$tid];
    $out = [];
    try {
        $st = db()->prepare('SELECT clave, valor FROM configuracion WHERE consultorio_id = ?');
        $st->execute([$tid]);
        foreach ($st as $row) { $out[$row['clave']] = $row['valor']; }
    } catch (Throwable $e) {
        $out = []; // la tabla aún no existe
    }
    $cache[$tid] = $out;
    return $out;
}

/** Lee un ajuste; devuelve $default si está vacío o no existe. */
function cfg(string $clave, $default = '')
{
    $all = cfg_all();
    $v = $all[$clave] ?? null;
    return ($v === null || $v === '') ? $default : $v;
}

/** Guarda (upsert) ajustes del consultorio activo. */
function guardar_cfg(array $pares): void
{
    $tid  = tenant_id();
    $stmt = db()->prepare(
        'INSERT INTO configuracion (consultorio_id, clave, valor) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor)'
    );
    foreach ($pares as $k => $v) {
        $stmt->execute([$tid, $k, $v]);
    }
    cfg_all(true); // invalida la caché
}

/** Nombre comercial del consultorio (white-label). */
function marca_nombre(): string
{
    return cfg('marca_nombre', APP_NAME);
}

/** Código de moneda configurado. */
function moneda(): string
{
    return cfg('moneda', MONEDA);
}

/** Color de acento validado (#rrggbb); cae al de marca por defecto. */
function color_acento(): string
{
    $c = cfg('color_acento', '#2563eb');
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : '#2563eb';
}

/**
 * Color de texto legible sobre $hex: blanco sobre colores oscuros, casi negro
 * sobre claros. El acento lo elige cada consultorio (puede ser un amarillo), y
 * un botón con texto blanco sobre amarillo no se lee.
 */
function color_texto_sobre(string $hex): string
{
    if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)) return '#fff';
    $lin = function (string $h): float {
        $c = hexdec($h) / 255;
        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    };
    $L = 0.2126 * $lin($m[1]) + 0.7152 * $lin($m[2]) + 0.0722 * $lin($m[3]);
    // Contraste contra blanco (1.05/(L+.05)) vs. contra #111 ((L+.05)/.056): gana el mayor.
    return (1.05 / ($L + 0.05)) >= (($L + 0.05) / 0.056) ? '#fff' : '#111';
}

/** Tema activo: preferencia del usuario (cookie) o el default del consultorio. */
function tema_actual(): string
{
    $valid  = ['dark', 'light', 'auto'];
    $cookie = $_COOKIE['tema'] ?? '';
    if (in_array($cookie, $valid, true)) {
        return $cookie;
    }
    $def = cfg('tema_default', 'light');
    return in_array($def, $valid, true) ? $def : 'light';
}

/* --------------------------------------------------------------------
 *  Idioma / i18n
 * ------------------------------------------------------------------ */

/** Idioma activo: cookie del usuario, o el default del consultorio, o 'es'. */
function idioma_actual(): string
{
    $valid  = ['es', 'en'];
    $cookie = $_COOKIE['lang'] ?? '';
    if (in_array($cookie, $valid, true)) return $cookie;
    $def = cfg('idioma_default', 'es');
    return in_array($def, $valid, true) ? $def : 'es';
}

/**
 * Traduce un texto. El idioma base es español: la clave ES el texto en
 * español, así que en 'es' se devuelve tal cual. Para otros idiomas se busca
 * en lang/<idioma>.php (mapa español => traducción); si falta, cae al español.
 */
function t(string $texto): string
{
    $idi = idioma_actual();
    // En español se aplica el vocabulario del giro (veterinaria: paciente →
    // mascota; psicología: consulta → sesión…). Ver includes/giros.php.
    if ($idi === 'es') return giro_vocab($texto);
    static $cache = [];
    if (!isset($cache[$idi])) {
        $f = __DIR__ . '/../lang/' . $idi . '.php';
        $cache[$idi] = is_file($f) ? (require $f) : [];
    }
    return $cache[$idi][$texto] ?? $texto;
}

/** Escapa y traduce en un solo paso (para imprimir en HTML). */
function et(string $texto): string { return e(t($texto)); }

/**
 * Traduce un aviso ya armado (flash, error de formulario, título). En español
 * lo devuelve intacto; en inglés busca la frase completa y, si lleva datos
 * (nombres, montos, folios), el patrón que le corresponde.
 */
function aviso(string $m): string
{
    if (idioma_actual() !== 'en') return $m;
    $x = t($m);
    if ($x !== $m) return $x;
    static $pat = [
        '/^¡Bienvenido\(a\), (.+)!$/u' => 'Welcome, %s!',
        '/^¡Tu consultorio fue creado! Tienes (\d+) días de prueba gratis\.$/u' => 'Your clinic has been created! You have a %s-day free trial.',
        '/^Consulta guardada, pero el archivo no se adjuntó: (.+)$/us' => 'Visit saved, but the file was not attached: %s',
        '/^No se pudo subir la foto: (.+)$/us' => 'The photo could not be uploaded: %s',
        '/^No se pudo cancelar: (.+)$/us' => 'Could not cancel: %s',
        '/^No se pudo iniciar el pago[:.] (.+)$/us' => 'The payment could not be started: %s',
        '/^Estudio marcado como (.+)\.$/u' => 'Study marked as %s.',
        '/^Orden marcada como (.+)\.$/u' => 'Order marked as %s.',
        '/^Factura marcada como (.+)\.$/u' => 'Invoice marked as %s.',
        '/^Factura (\S+) creada\.$/u' => 'Invoice %s created.',
        '/^Venta cobrada · (.+)$/u' => 'Sale charged · %s',
        '/^Se agregaron (\d+) plantillas por especialidad\.$/u' => '%s specialty templates were added.',
        '/^Se agendaron (\d+) citas\.$/u' => '%s appointments were booked.',
        '/^Estado de la cita actualizado a “(.+)”\.$/u' => 'Appointment status updated to “%s”.',
        '/^El abono no puede ser mayor que el saldo: (.+)$/u' => 'The payment cannot be greater than the balance: %s',
        '/^Abono registrado: (.+)$/u' => 'Payment recorded: %s',
        '/^Cuestionario previo pasado al expediente \((.+)$/u' => 'Pre-visit questionnaire copied to the record (%s',
        '/^El archivo supera el máximo de (.+)$/u' => 'The file exceeds the maximum of %s',
        '/^Error de conexión con Mercado Pago: (.+)$/us' => 'Connection error with Mercado Pago: %s',
        '/^Mercado Pago respondió error: (.+)$/us' => 'Mercado Pago returned an error: %s',
        '/^No se pudo conectar con WhatsApp: (.+)$/us' => 'Could not connect to WhatsApp: %s',
        '/^No se pudo conectar con el servicio de IA: (.+)$/us' => 'Could not connect to the AI service: %s',
        '/^Tu e\.firma venció el (.+)$/u' => 'Your e.firma expired on %s',
    ];
    foreach ($pat as $re => $en) {
        if (preg_match($re, $m, $c)) {
            $d = $c[1];
            $y = aviso($d);
            if ($y === $d) { $y = t(mb_strtoupper(mb_substr($d, 0, 1)) . mb_substr($d, 1)); $y = $y === mb_strtoupper(mb_substr($d, 0, 1)) . mb_substr($d, 1) ? $d : mb_strtolower($y); }
            return sprintf($en, $y);
        }
    }
    return $m;
}

/**
 * Selector de idioma ES | EN (guarda la cookie 'lang' y recarga). No depende de
 * ningún script de la página, así que sirve en cualquier pantalla.
 * $flotante: fijo arriba a la derecha (login, registro y demás accesos).
 */
function idioma_selector(string $clase = '', bool $flotante = false): string
{
    $act  = idioma_actual();
    $html = '<span class="idioma-sel d-inline-flex ' . e($clase) . '" role="group" aria-label="Idioma / Language" translate="no" style="gap:2px;padding:2px;'
          . 'border:1px solid rgba(127,127,127,.35);border-radius:999px;font-size:.78rem;font-weight:700;line-height:1;white-space:nowrap;'
          . ($flotante ? 'position:fixed;top:14px;right:14px;z-index:1040;background:var(--bs-body-bg,#fff);' : '') . '">';
    foreach (['es' => ['ES', 'Español'], 'en' => ['EN', 'English']] as $k => [$corto, $nombre]) {
        $on = $k === $act;
        $html .= '<button type="button" lang="' . $k . '" title="' . $nombre . '" aria-label="' . $nombre . '" aria-pressed="' . ($on ? 'true' : 'false') . '"'
               . ' onclick="document.cookie=\'lang=' . $k . ';path=' . e(BASE_URL) . '/;max-age=31536000;samesite=Lax\';location.replace(location.pathname+location.search)"'
               . ' style="border:0;border-radius:999px;padding:6px 10px;font:inherit;cursor:pointer;'
               . ($on ? 'background:var(--brand,#2563eb);color:var(--on-brand,#fff)' : 'background:transparent;color:inherit') . '">' . $corto . '</button>';
    }
    return $html . '</span>';
}

require_once __DIR__ . '/abonos.php';  // pagos parciales: saldo por cobrar
require_once __DIR__ . '/giros.php';   // interfaz por giro (vocabulario y accesos)
require_once __DIR__ . '/giro_kits.php';   // contenido propio de cada giro (plantillas, servicios, consentimientos)
require_once __DIR__ . '/fisioterapia.php';   // historia clínica, notas SOAP y planes de ejercicio
require_once __DIR__ . '/psiquiatria.php';   // examen mental, riesgo suicida, escalas y psicofármacos

require_once __DIR__ . '/paises.php';   // país, moneda, zona horaria y teléfonos

// PHP y MySQL en la hora del consultorio.
aplicar_zona_horaria();

/* --------------------------------------------------------------------
 *  Salida segura / utilidades
 * ------------------------------------------------------------------ */

/** Escapa texto para HTML. */
function e(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** URL de un asset con cache-busting (?v=fecha de modificación). */
function asset(string $rel): string
{
    $rel = ltrim($rel, '/');
    $v   = @filemtime(__DIR__ . '/../' . $rel) ?: 1;
    return BASE_URL . '/' . $rel . '?v=' . $v;
}

/** Redirige a una ruta relativa a BASE_URL y termina. */
function redirect(string $path): void
{
    header('Location: ' . BASE_URL . $path);
    exit;
}

/**
 * Cierra la respuesta al navegador para seguir trabajando en segundo plano
 * (p. ej. enviar un correo por SMTP) sin que el usuario espere. En Hostinger
 * (PHP-FPM/LiteSpeed) el navegador recibe la página al instante y el correo se
 * envía después. Libera antes el lock de sesión para no bloquear la siguiente
 * petición del propio usuario.
 */
function cerrar_respuesta(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request'))      { @fastcgi_finish_request(); return; }
    if (function_exists('litespeed_finish_request'))    { @litespeed_finish_request(); return; }
    // Fallback (mod_php): al menos vacía los búferes de salida.
    while (ob_get_level() > 0) @ob_end_flush();
    @flush();
}

/* --------------------------------------------------------------------
 *  Auditoría (bitácora de actividad)
 * ------------------------------------------------------------------ */

/** IP del cliente (considera proxies comunes; valida el formato). */
function client_ip(): ?string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        $v = $_SERVER[$k] ?? '';
        if ($v) {
            $ip = trim(explode(',', $v)[0]); // primer salto en X-Forwarded-For
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return null;
}

/**
 * Registra un evento en la bitácora. Nunca interrumpe la aplicación: si la
 * tabla no existe o falla, lo ignora en silencio.
 *
 * @param int|null $tenant_id  Consultorio; por defecto el de la sesión.
 * @param array{id?:int,nombre?:string}|null $actor  Usuario; por defecto el de la sesión.
 */
function auditar(string $accion, ?string $entidad = null, ?int $entidad_id = null,
                 ?string $detalle = null, ?int $tenant_id = null, ?array $actor = null): void
{
    $GLOBALS['__auditado'] = true;   // bitacora_auto() ya no necesita registrar esta petición
    try {
        $u = $actor ?? current_user();
        db()->prepare(
            'INSERT INTO auditoria
             (consultorio_id, usuario_id, usuario_nombre, accion, entidad, entidad_id, detalle, ip, user_agent)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $tenant_id ?? tenant_id(),
            isset($u['id']) ? (int) $u['id'] : null,
            $u['nombre'] ?? null,
            $accion,
            $entidad,
            $entidad_id,
            $detalle !== null ? mb_substr($detalle, 0, 255) : null,
            client_ip(),
            mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255) ?: null,
        ]);
    } catch (Throwable $e) { /* la tabla aún no existe o no se pudo registrar */ }
}

/* --------------------------------------------------------------------
 *  Bitácora inalterable: sello SHA-256 encadenado por consultorio
 *  (cada registro incluye el sello del anterior; cambiar o borrar uno
 *  rompe la cadena desde ahí). Se sella en lote: al abrir la bitácora y
 *  en el cron horario.
 * ------------------------------------------------------------------ */
function asegurar_auditoria_sello(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        if (!db()->query("SHOW COLUMNS FROM auditoria LIKE 'sello'")->fetch()) {
            db()->exec('ALTER TABLE auditoria ADD COLUMN sello CHAR(64) NULL, ADD COLUMN sello_prev CHAR(64) NULL');
        }
        return $ok = true;
    } catch (Throwable $e) { return $ok = false; }
}

function auditoria_canon(array $r): string
{
    return implode('|', [$r['id'], (int) $r['consultorio_id'], (string) $r['usuario_id'], (string) $r['usuario_nombre'], $r['accion'],
        (string) $r['entidad'], (string) $r['entidad_id'], (string) $r['detalle'], (string) $r['ip'], $r['creado_en']]);
}

/** Sella los registros pendientes de un consultorio (0 = registros sin consultorio). */
function auditoria_sellar(int $cid, int $max = 20000): int
{
    if (!asegurar_auditoria_sello()) return 0;
    $pdo = db();
    // El sello incluye la fecha: siempre se lee en la misma hora (CDMX), sin
    // importar la zona del consultorio, o la cadena parecería alterada.
    $hora = db_hora('-06:00');
    $lock = 'aud_sello_' . $cid;
    $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lock) . ', 10)');
    try {
        $w = $cid ? 'consultorio_id = ' . $cid : '(consultorio_id IS NULL OR consultorio_id = 0)';
        $prev = (string) ($pdo->query("SELECT sello FROM auditoria WHERE $w AND sello IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn() ?: str_repeat('0', 64));
        $st = $pdo->query("SELECT id, consultorio_id, usuario_id, usuario_nombre, accion, entidad, entidad_id, detalle, ip, creado_en FROM auditoria
                           WHERE $w AND sello IS NULL ORDER BY id LIMIT " . (int) $max);
        $up = $pdo->prepare('UPDATE auditoria SET sello = ?, sello_prev = ? WHERE id = ? AND sello IS NULL');
        $n = 0;
        foreach ($st->fetchAll() as $r) {
            $s = hash('sha256', $prev . '|' . auditoria_canon($r));
            $up->execute([$s, $prev, $r['id']]);
            $prev = $s; $n++;
        }
        return $n;
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lock) . ')');
        db_hora($hora);
    }
}

/** Recorre la cadena completa. ['ok'=>bool, 'total'=>n, 'roto'=>id|null]. */
function auditoria_verificar(int $cid): array
{
    if (!asegurar_auditoria_sello()) return ['ok' => true, 'total' => 0, 'roto' => null];
    $w = $cid ? 'consultorio_id = ' . $cid : '(consultorio_id IS NULL OR consultorio_id = 0)';
    $hora = db_hora('-06:00');   // misma hora con la que se selló
    $st = db()->query("SELECT id, consultorio_id, usuario_id, usuario_nombre, accion, entidad, entidad_id, detalle, ip, creado_en, sello, sello_prev
                       FROM auditoria WHERE $w AND sello IS NOT NULL ORDER BY id");
    db_hora($hora);
    $prev = str_repeat('0', 64); $n = 0;
    while ($r = $st->fetch()) {
        if ($r['sello_prev'] !== $prev || !hash_equals($r['sello'], hash('sha256', $prev . '|' . auditoria_canon($r)))) {
            return ['ok' => false, 'total' => $n, 'roto' => (int) $r['id']];
        }
        $prev = $r['sello']; $n++;
    }
    return ['ok' => true, 'total' => $n, 'roto' => null];
}

/* --------------------------------------------------------------------
 *  Mensajes flash
 * ------------------------------------------------------------------ */

function flash(string $mensaje, string $tipo = 'success'): void
{
    $_SESSION['flash'][] = ['msg' => $mensaje, 'tipo' => $tipo];
}

/** Devuelve y limpia los mensajes flash pendientes. */
function get_flash(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    foreach ($f as &$x) $x['msg'] = aviso((string) $x['msg']);
    unset($x);
    return $f;
}

/* --------------------------------------------------------------------
 *  CSRF
 * ------------------------------------------------------------------ */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Campo oculto para formularios. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

/** ¿El POST trae el token de esta sesión? Una sesión sin token nunca es válida. */
function csrf_valido(): bool
{
    $esperado = $_SESSION['csrf'] ?? '';
    $token    = $_POST['csrf'] ?? '';
    return is_string($token) && $esperado !== '' && hash_equals($esperado, $token);
}

/** Aviso para los formularios de acceso, que se vuelven a mostrar con un token nuevo. */
function csrf_mensaje(): string
{
    return t('La página estuvo abierta mucho tiempo y caducó. Ya la renovamos: vuelve a escribir tu contraseña.');
}

/** Verifica el token en peticiones POST; aborta si es inválido. */
function verify_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || csrf_valido()) return;

    http_response_code(419);
    // Peticiones de JavaScript: texto simple. Solo la navegación normal ve la página.
    $modo = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate';
    if ($modo !== 'navigate' || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        die('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
    }
    // Una sola diagonal inicial: "//otro.com" sería un enlace a otro sitio.
    $url = '/' . ltrim((string) ($_SERVER['REQUEST_URI'] ?? ''), '/\\');
    ?>
<!doctype html>
<html lang="<?= e(idioma_actual()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= et('La página caducó') ?></title>
    <style>
        body { margin:0; min-height:100vh; display:grid; place-items:center; background:#f1f5f9; color:#0f172a; font:16px/1.5 system-ui,sans-serif }
        main { background:#fff; max-width:420px; margin:16px; padding:32px; border-radius:16px; text-align:center; box-shadow:0 8px 30px rgba(15,23,42,.1) }
        h1 { font-size:1.3rem; margin:0 0 8px } p { color:#475569; margin:0 0 24px }
        a { display:block; padding:12px; border-radius:10px; background:#2563eb; color:#fff; text-decoration:none; font-weight:600 }
        a + a { background:none; color:#475569; font-weight:400; margin-top:8px }
    </style>
</head>
<body>
<main>
    <h1><?= et('La página caducó') ?></h1>
    <p><?= et('Estuvo abierta mucho tiempo y, por seguridad, no se guardó lo que enviaste. Vuelve a cargarla e inténtalo de nuevo.') ?></p>
    <a href="<?= e($url) ?>"><?= et('Volver a cargar') ?></a>
    <a href="#" onclick="history.back();return false"><?= et('Regresar para copiar lo que escribí') ?></a>
</main>
</body>
</html>
    <?php
    exit;
}

/* --------------------------------------------------------------------
 *  Autenticación y roles
 * ------------------------------------------------------------------ */

function current_user(): ?array
{
    return $_SESSION['usuario'] ?? null;
}

function is_logged_in(): bool
{
    return isset($_SESSION['usuario']);
}

/** Exige sesión iniciada; si no, manda al login. */
function require_login(): void
{
    if (!is_logged_in()) {
        // Sin flash: el mensaje quedaba en la sesión y, tras iniciar sesión, se
        // mostraba dentro del dashboard ("inicia sesión") aunque ya estabas
        // dentro. El redirect al login ya es suficientemente claro.
        redirect('/auth/login');
    }
    sesion_inactividad();
    // Si el código llegó antes que la migración, el esquema se crea aquí en vez
    // de dejar el sitio caído (fotos) o el módulo invisible (agenda en línea).
    asegurar_esquema_fotos();
    asegurar_esquema_agenda();
    asegurar_esquema_medicos();
    // Canceló y ya terminó lo que pagó: se cierra aquí, sin depender del cron.
    if (!defined('ALLOW_INACTIVE') && !es_superadmin()) {
        $t = tenant();
        if (in_array($t['mp_estado'] ?? '', ['cancelled', 'paused', 'pending'], true) && ($t['estado'] ?? '') === 'activa'
            && !empty($t['proximo_cobro']) && $t['proximo_cobro'] < date('Y-m-d')
            && time() - (int) ($_SESSION['suscripcion_revisada'] ?? 0) > 3600) {   // una consulta por hora como mucho
            $_SESSION['suscripcion_revisada'] = time();
            require_once __DIR__ . '/mercadopago.php';
            if (mp_por_cerrar($t)) { mp_cerrar_vencida((int) $t['id']); tenant(true); modulos_activos(true); }
        }
    }
    // Gating de suscripción: si la prueba venció o el consultorio está suspendido,
    // se bloquea el acceso (salvo páginas que declaran ALLOW_INACTIVE, p. ej.
    // la pantalla de suscripción o el cierre de sesión).
    if (!defined('ALLOW_INACTIVE') && !es_superadmin() && tenant_bloqueado()) {
        redirect('/auth/suscripcion');
    }
    // El consultorio puede exigir verificación en dos pasos a todo su personal.
    if (!es_superadmin() && cfg('exigir_2fa') === '1') {
        if (!isset($_SESSION['usuario']['totp'])) {
            try {
                $q = db()->prepare('SELECT COALESCE(totp_activo,0) FROM usuarios WHERE id = ?');
                $q->execute([(int) ($_SESSION['usuario']['id'] ?? 0)]);
                $_SESSION['usuario']['totp'] = (int) $q->fetchColumn();
            } catch (Throwable $e) { $_SESSION['usuario']['totp'] = 1; }   // sin columna aún: no bloquear
        }
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if (!$_SESSION['usuario']['totp'] && !preg_match('#/(usuarios/seguridad|auth/logout|auth/ping)\.php$#', $script)) {
            flash('Tu consultorio pide verificación en dos pasos. Actívala para continuar.', 'warning');
            redirect('/usuarios/seguridad#dos-pasos');
        }
    }
    // Bitácora completa: todo lo que se guarda queda registrado, aunque la
    // pantalla no llame a auditar() con una acción propia.
    static $bitacora = false;
    if (!$bitacora && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $bitacora = true;
        register_shutdown_function('bitacora_auto');
    }
}

/**
 * Registro automático de cualquier POST con sesión que no dejó su propia
 * huella en la bitácora (acción 'cambio_auto'). Guarda la pantalla, la
 * acción del formulario y el id afectado; nunca el contenido (datos clínicos).
 */
function bitacora_auto(): void
{
    if (!empty($GLOBALS['__auditado']) || !is_logged_in()) return;
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
    $ruta = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $base = rtrim(BASE_URL, '/');
    if ($base !== '' && str_starts_with($ruta, $base)) $ruta = substr($ruta, strlen($base));
    $ruta = preg_replace('/\.php$/', '', trim($ruta, '/')) ?: 'dashboard';
    if (preg_match('#^(auth/ping|cie10/|dispositivos/codigo)#', $ruta)) return;   // consultas, no cambios
    $modulo = explode('/', $ruta)[0];
    $sub = $_POST['accion'] ?? $_POST['action'] ?? $_POST['op'] ?? '';
    $id = (int) ($_POST['id'] ?? $_GET['id'] ?? $_POST['paciente_id'] ?? $_GET['paciente_id'] ?? 0);
    auditar('cambio_auto', $modulo, $id ?: null, $ruta . (is_string($sub) && $sub !== '' ? ' · ' . mb_substr($sub, 0, 40) : ''));
}

/**
 * Minutos sin actividad tras los que se cierra la sesión (NOM-024: los
 * sistemas de expediente deben cerrar sesiones desatendidas). Lo elige cada
 * consultorio en Configuración; 0 = nunca (no recomendado).
 */
function sesion_minutos(): int
{
    $m = (int) cfg('sesion_inactividad_min', '60');
    return in_array($m, [0, 15, 30, 60, 120, 240], true) ? $m : 60;
}

/** Cierra la sesión si pasó el tiempo sin actividad; si no, renueva la marca. */
function sesion_inactividad(): void
{
    $min = sesion_minutos();
    $ahora = time();
    $ultimo = (int) ($_SESSION['ultimo_mov'] ?? $ahora);
    if ($min > 0 && $ahora - $ultimo > $min * 60) {
        auditar('sesion_expirada', null, null, 'Sin actividad por más de ' . $min . ' min');
        $_SESSION = [];
        session_regenerate_id(true);
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            http_response_code(401);
            header('Content-Type: application/json');
            exit('{"error":"sesion_expirada"}');
        }
        flash(t('Tu sesión se cerró por inactividad para proteger los datos de tus pacientes. Vuelve a entrar.'), 'info');
        redirect('/auth/login');
    }
    // Las consultas automáticas de fondo (?sinmov=1) no cuentan como actividad.
    if (empty($_GET['sinmov'])) $_SESSION['ultimo_mov'] = $ahora;
}

/** Exige súper-administrador (panel de gestión de consultorios). */
function require_superadmin(): void
{
    require_login();
    if (!es_superadmin()) {
        http_response_code(403);
        die('<h3 style="font-family:sans-serif;padding:2rem">403 — Solo para súper-administradores.</h3>');
    }
}

/* --------------------------------------------------------------------
 *  Plataforma (consola del dueño) — sesión INDEPENDIENTE del consultorio.
 *  Vive en $_SESSION['plataforma_admin'] (tabla plataforma_admins), aparte
 *  de $_SESSION['usuario'] (personal de un consultorio).
 * ------------------------------------------------------------------ */

/** Súper usuario de plataforma en sesión, o null. */
function platform_admin(): ?array
{
    return $_SESSION['plataforma_admin'] ?? null;
}

/** Exige sesión de plataforma; si no, manda al login de plataforma. */
function require_platform(): void
{
    if (empty($_SESSION['plataforma_admin'])) {
        redirect('/platform/login');
    }
}

/** Crea/actualiza las tablas de admins de plataforma si aún no existen. */
function ensure_plataforma_admins_table(): void
{
    $db = db();
    $db->exec(
        "CREATE TABLE IF NOT EXISTS plataforma_admins (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            nombre        VARCHAR(120) NOT NULL,
            email         VARCHAR(150) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            activo        TINYINT(1) NOT NULL DEFAULT 1,
            ultimo_acceso TIMESTAMP NULL DEFAULT NULL,
            creado_en     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    // Rol: 'super' (dueño, acceso total) o 'socio' (acceso a los consultorios
    // que el dueño le asigne). Los admins existentes quedan como 'super'.
    try { $db->exec("ALTER TABLE plataforma_admins ADD COLUMN IF NOT EXISTS rol ENUM('super','socio') NOT NULL DEFAULT 'super'"); }
    catch (Throwable $e) { /* MySQL viejo sin IF NOT EXISTS: se ignora */ }
    try { $db->exec("ALTER TABLE plataforma_admins ADD COLUMN IF NOT EXISTS telefono VARCHAR(30) DEFAULT NULL"); }
    catch (Throwable $e) { /* idem */ }
    // Qué consultorios ve/gestiona cada socio (el super los ve todos).
    $db->exec(
        "CREATE TABLE IF NOT EXISTS plataforma_admin_consultorios (
            admin_id       INT NOT NULL,
            consultorio_id INT NOT NULL,
            creado_en      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (admin_id, consultorio_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/** ¿El admin de plataforma en sesión es el dueño (súper), no un socio? */
function platform_es_super(): bool
{
    $pa = platform_admin();
    // Sin rol en sesión (admins creados antes de esta feature) = súper.
    return $pa !== null && (($pa['rol'] ?? 'super') === 'super');
}

/** Exige sesión de plataforma Y que sea el dueño. Los socios no entran. */
function require_platform_super(): void
{
    require_platform();
    if (!platform_es_super()) {
        flash('Esa sección es solo del dueño del sistema.', 'warning');
        redirect('/platform/index');
    }
}

/**
 * IDs de consultorios que el admin de plataforma puede ver. null = todos
 * (cuando es súper). Para socios, los que el dueño les asignó.
 */
function platform_consultorios_visibles(): ?array
{
    if (platform_es_super()) return null;
    $pa = platform_admin();
    $st = db()->prepare('SELECT consultorio_id FROM plataforma_admin_consultorios WHERE admin_id = ?');
    $st->execute([(int) ($pa['id'] ?? 0)]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** ¿El admin actual puede ver/gestionar el consultorio $cid? */
function platform_puede_ver(int $cid): bool
{
    $vis = platform_consultorios_visibles();
    return $vis === null || in_array($cid, $vis, true);
}

/** Guard para páginas por-consultorio: 403 si el socio no lo tiene asignado. */
function require_platform_consultorio(int $cid): void
{
    require_platform();
    if (!platform_puede_ver($cid)) {
        flash('No tienes acceso a ese consultorio.', 'warning');
        redirect('/platform/index');
    }
}

/* --------------------------------------------------------------------
 *  Configuración GLOBAL de la plataforma (del dueño, no de un consultorio).
 *  Vive en `plataforma_config`; la edita solo la consola de plataforma.
 * ------------------------------------------------------------------ */

/** Crea la tabla de configuración de plataforma si aún no existe. */
function ensure_plataforma_config_table(): void
{
    db()->exec(
        "CREATE TABLE IF NOT EXISTS plataforma_config (
            clave          VARCHAR(60) PRIMARY KEY,
            valor          TEXT DEFAULT NULL,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Programa social (BETASYD Social): fundaciones, A.C. e I.A.P. que usan MediOS
 * sin costo. Es una marca sobre el consultorio y no un plan, para que nunca
 * aparezca en la landing, el registro ni el checkout: solo la activa el dueño
 * desde /platform/consultorio, después de revisar los papeles de la
 * organización (acta constitutiva o constancia de donataria autorizada).
 */
function asegurar_programa_social(): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        db()->exec("ALTER TABLE consultorios
            ADD COLUMN IF NOT EXISTS programa_social      TINYINT(1)   NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS programa_social_nota VARCHAR(255) DEFAULT NULL");
    } catch (Throwable $e) { /* MySQL viejo sin IF NOT EXISTS: se ignora */ }
}

/** ¿Este consultorio está en el programa social (sin costo)? */
function es_programa_social(?array $c): bool
{
    return !empty($c['programa_social']);
}

/**
 * Lee un ajuste global. Devuelve $default si está vacío, no existe, o la tabla
 * aún no se ha creado: así el sistema arranca sin tocar la base.
 */
function plataforma_cfg(string $clave, string $default = '', bool $reset = false): string
{
    static $cache = null;
    if ($reset) { $cache = null; return $default; }
    if ($cache === null) {
        $cache = [];
        try {
            foreach (db()->query('SELECT clave, valor FROM plataforma_config') as $row) {
                $cache[$row['clave']] = (string) $row['valor'];
            }
        } catch (Throwable $e) { /* la tabla aún no existe */ }
    }
    $v = $cache[$clave] ?? '';
    return $v !== '' ? $v : $default;
}

/** Guarda (upsert) ajustes globales de plataforma. */
function guardar_plataforma_cfg(array $pares): void
{
    ensure_plataforma_config_table();
    $stmt = db()->prepare(
        'INSERT INTO plataforma_config (clave, valor) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor)'
    );
    foreach ($pares as $k => $v) { $stmt->execute([$k, $v]); }
    plataforma_cfg('', '', true); // invalida la caché
}

/** Muestra solo los últimos 4 caracteres de un secreto: APP_USR-…3f2a. */
function secreto_enmascarado(string $valor): string
{
    if ($valor === '') return '';
    $cola = mb_substr($valor, -4);
    $cabeza = str_contains($valor, '-') ? explode('-', $valor)[0] . '-' : '';
    return $cabeza . str_repeat('•', 10) . $cola;
}

/* --------------------------------------------------------------------
 *  Meta Pixel (anuncios de Facebook/Instagram).
 *  Solo va en páginas de marketing (landing y registro) y en el evento de
 *  alta de cuenta. NUNCA en micrositios, portal del paciente ni pantallas
 *  clínicas: ahí hay datos de salud y Meta no debe verlos.
 *  Sin ID configurado no se imprime nada.
 * ------------------------------------------------------------------ */

/** ID del Pixel: el de la consola de plataforma manda sobre el de secretos. */
function meta_pixel_id(): string
{
    // En local no se mide: ensuciaría las estadísticas de los anuncios.
    if (preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', (string) ($_SERVER['HTTP_HOST'] ?? ''))) return '';
    $id = plataforma_cfg('meta_pixel_id', defined('META_PIXEL_ID') ? (string) META_PIXEL_ID : '');
    return preg_match('/^\d{10,20}$/', $id) ? $id : '';
}

/**
 * Encola un evento estándar para dispararlo en la siguiente página que pinte
 * el Pixel. $params: parámetros estándar (value, currency, content_name).
 */
function meta_pixel_evento(string $evento, array $params = []): void
{
    $_SESSION['meta_pixel_eventos'][] = [$evento, $params];
}

/**
 * Código del Pixel para el <head>. $pageview = false en páginas del panel:
 * ahí solo se mandan los eventos encolados (y si no hay, no se imprime nada).
 */
function meta_pixel_head(bool $pageview = true): string
{
    $id = meta_pixel_id();
    $eventos = [];
    foreach ($_SESSION['meta_pixel_eventos'] ?? [] as $ev) {
        [$nombre, $params] = is_array($ev) ? $ev + [1 => []] : [$ev, []];
        if (!in_array($nombre, ['CompleteRegistration', 'StartTrial', 'InitiateCheckout', 'Lead', 'Subscribe'], true)) continue;
        $params = array_intersect_key((array) $params, array_flip(['value', 'currency', 'content_name']));
        $eventos[] = "fbq('track','" . $nombre . "'" . ($params ? ',' . json_encode($params, JSON_HEX_TAG | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) : '') . ");";
    }
    unset($_SESSION['meta_pixel_eventos']);
    if ($id === '' || (!$pageview && !$eventos)) return '';

    $js = "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?"
        . "n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;"
        . "n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;"
        . "t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,"
        . "document,'script','https://connect.facebook.net/en_US/fbevents.js');\n"
        // En el panel no se dejan los eventos automáticos del Pixel (clics y
        // metadatos de la página): ahí puede haber datos de pacientes.
        . ($pageview ? '' : "fbq('set','autoConfig',false,'" . $id . "');\n")
        . "fbq('init','" . $id . "');\n";
    if ($pageview) $js .= "fbq('track','PageView');\n";
    foreach ($eventos as $ev) $js .= $ev . "\n";

    $noscript = $pageview
        ? '<noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id='
          . $id . '&ev=PageView&noscript=1"></noscript>'
        : '';
    return "<!-- Meta Pixel -->\n<script>\n" . $js . "</script>\n" . $noscript . "\n";
}

/* --------------------------------------------------------------------
 *  Analítica de tráfico (pageviews) — para las métricas de plataforma.
 * ------------------------------------------------------------------ */

/** Crea la tabla de visitas si no existe. */
function ensure_pageviews_table(): void
{
    db()->exec(
        "CREATE TABLE IF NOT EXISTS pageviews (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            area VARCHAR(20) NOT NULL,
            path VARCHAR(120) NOT NULL,
            consultorio_id INT NULL,
            actor_type VARCHAR(20) NOT NULL DEFAULT 'guest',
            visitor CHAR(32) NULL,
            ip VARCHAR(45) NULL,
            ua VARCHAR(255) NULL,
            referer VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_created (created_at),
            INDEX idx_area_created (area, created_at),
            INDEX idx_visitor (visitor)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

/**
 * Registra una visita (una vez por request GET). Áreas:
 * 'publico' | 'panel' | 'portal' | 'plataforma'. Nunca rompe la página.
 */
function track_pageview(string $area): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    // Precarga del navegador (assets/js/flow.js): aún no es una visita real.
    if (stripos((string) ($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? ''), 'prefetch') !== false) return;

    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua !== '' && preg_match('~bot|crawl|spider|slurp|bingpreview|facebookexternalhit|preview|monitor|headless|curl|wget|python-requests~i', $ua)) return;

    try {
        ensure_pageviews_table();
        $vid = (string) ($_COOKIE['viz'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $vid)) {
            $vid = bin2hex(random_bytes(16));
            if (!headers_sent()) {
                $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
                    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
                setcookie('viz', $vid, ['expires' => time() + 31536000, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
            }
        }
        $path = trim(str_replace(BASE_URL, '', (string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/') ?: 'index.php';
        $actor = platform_admin() ? 'platform' : (is_logged_in() ? 'admin' : (current_paciente() ? 'member' : 'guest'));
        // Navegador marcado como del equipo (botón en /platform/metrics): nunca cuenta como visita ajena.
        if (($_COOKIE['viz_interno'] ?? '') === '1' && $actor === 'guest') $actor = 'interno';
        $ip = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
        if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        db()->prepare("INSERT INTO pageviews (area, path, consultorio_id, actor_type, visitor, ip, ua, referer) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$area, substr($path, 0, 120), tenant_id(), $actor, $vid, substr($ip, 0, 45), substr($ua, 0, 255), substr($ref, 0, 255)]);
    } catch (Throwable $e) { /* silencioso */ }
}

/** Nombre legible de un módulo a partir de su ruta, para reportes de tráfico. */
function pageview_module_label(string $area, string $path): string
{
    if ($path === 'index.php' || $path === '') return $area === 'publico' ? 'Inicio' : ucfirst($area);
    if ($path === 'dashboard.php') return 'Dashboard';
    $folders = [
        'citas' => 'Agenda', 'pacientes' => 'Pacientes', 'expediente' => 'Expediente', 'recetas' => 'Recetas',
        'facturacion' => 'Facturación', 'crm' => 'CRM', 'inventario' => 'Inventario', 'reportes' => 'Reportes',
        'corte' => 'Corte de caja', 'egresos' => 'Egresos', 'pos' => 'Punto de venta', 'reactivacion' => 'Reactivación',
        'usuarios' => 'Personal', 'configuracion' => 'Configuración', 'pagos' => 'Suscripción', 'plantillas' => 'Plantillas',
        'soporte' => 'Ayuda', 'feedback' => 'Comentarios', 'auth' => 'Acceso', 'portal' => 'Portal',
        'admin' => 'Súper-admin', 'platform' => 'Plataforma', 'odontograma' => 'Odontograma',
        'presupuestos' => 'Presupuestos', 'servicios' => 'Catálogo de servicios',
    ];
    if (str_contains($path, '/')) {
        $seg = explode('/', $path);
        return $folders[$seg[0]] ?? ucfirst($seg[0]);
    }
    return ucfirst(str_replace(['_', '.php'], [' ', ''], $path));
}

/** Etiqueta legible de un área de tráfico. */
function pageview_area_label(string $area): string
{
    return ['publico' => 'Sitio público', 'panel' => 'Panel del consultorio', 'portal' => 'Portal del paciente', 'plataforma' => 'Consola de plataforma'][$area] ?? ucfirst($area);
}

/** Exige uno de los roles indicados. */
function require_role(string ...$roles): void
{
    require_login();
    $u = current_user();
    if (!in_array($u['rol'], $roles, true)) {
        http_response_code(403);
        die('<h3 style="font-family:sans-serif;padding:2rem">403 — No tienes permiso para esta sección.</h3>'
            . '<p style="font-family:sans-serif;padding:0 2rem"><a href="' . BASE_URL . '/index.php">Volver al inicio</a></p>');
    }
}

function has_role(string ...$roles): bool
{
    $u = current_user();
    return $u && in_array($u['rol'], $roles, true);
}

/** Etiqueta del tipo de paciente (evita el homónimo "Médico"=doctor vs tipo). */
function tipo_paciente_label(string $tipo): string
{
    if ($tipo === 'dental') return t('Dental');
    if ($tipo === 'optica') return t('Óptica');
    return idioma_actual() === 'en' ? 'Medical' : 'Médico';
}

/** Etiqueta legible de un rol. */
function rol_label(string $rol): string
{
    return t([
        'admin'     => 'Administrador',
        'medico'    => 'Médico',   // el vocabulario del giro lo vuelve Odontólogo, Psicólogo, Tratante…
        'recepcion' => 'Recepción',
    ][$rol] ?? $rol);
}

/* --------------------------------------------------------------------
 *  Formato
 * ------------------------------------------------------------------ */

/** Formatea una fecha según el formato regional configurado (por defecto dd/mm/YYYY). */
function fmt_fecha(?string $f): string
{
    if (!$f) return '—';
    $t = strtotime($f);
    return $t ? date(cfg('formato_fecha', 'd/m/Y'), $t) : e($f);
}

/** Formatea una hora HH:MM:SS como HH:MM. */
function fmt_hora(?string $h): string
{
    if (!$h) return '—';
    $t = strtotime($h);
    return $t ? date('H:i', $t) : e($h);
}

/** Fecha de hoy en el idioma activo: "jueves, 18 de junio de 2026" / "Thursday, June 18, 2026". */
function fecha_hoy_larga(): string
{
    if (idioma_actual() === 'en') return date('l, F j, Y');
    $dias  = ['domingo','lunes','martes','miércoles','jueves','viernes','sábado'];
    $meses = ['','enero','febrero','marzo','abril','mayo','junio','julio','agosto',
              'septiembre','octubre','noviembre','diciembre'];
    return sprintf('%s, %d de %s de %s',
        $dias[(int) date('w')], (int) date('j'), $meses[(int) date('n')], date('Y'));
}

/** Calcula la edad a partir de la fecha de nacimiento. */
function edad(?string $fnac): string
{
    if (!$fnac) return '—';
    try {
        $d = new DateTime($fnac);
        return (new DateTime())->diff($d)->y . (idioma_actual() === 'en' ? ' years' : ' años');
    } catch (Exception $e) {
        return '—';
    }
}

/**
 * Índice de Masa Corporal a partir de peso (kg) y estatura (cm).
 * Devuelve null si faltan datos; o ['valor','categoria','color'(badge)].
 */
function imc($peso, $estatura_cm): ?array
{
    // El campo pide cm, pero es muy común capturar 1.72 (metros): menos de 3
    // se toma como metros. Antes 1.72 "cm" daba un IMC de 299,148.
    $peso = (float) $peso; $e = (float) $estatura_cm; $h = $e > 0 && $e < 3 ? $e : $e / 100;
    if ($peso <= 0 || $h <= 0) return null;
    $v = round($peso / ($h * $h), 1);
    if ($v < 18.5)      [$cat, $col] = ['Bajo peso', 'info'];
    elseif ($v < 25)    [$cat, $col] = ['Normal', 'success'];
    elseif ($v < 30)    [$cat, $col] = ['Sobrepeso', 'warning'];
    else                [$cat, $col] = ['Obesidad', 'danger'];
    return ['valor' => $v, 'categoria' => $cat, 'color' => $col];
}

/** Estatura legible: 1.72 → "1.72 m", 172 → "172 cm" (se capturan de las dos formas). */
function fmt_estatura($v): string
{
    $v = (float) $v;
    if ($v <= 0) return '';
    return $v < 3 ? rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . ' m' : rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') . ' cm';
}

/**
 * Formatea un número como dinero en la moneda del consultorio, ej: $1,250.00 o
 * €1,250.00. $moneda fija otra (lo que cobra la plataforma va en 'MXN').
 * Las monedas sin centavos solo muestran decimales si el monto los trae.
 */
function fmt_money($n, ?string $moneda = null): string
{
    $m = moneda_info($moneda);
    $n = (float) $n;
    $dec = $m['dec'] === 0 && abs($n - round($n)) >= 0.005 ? 2 : $m['dec'];
    return $m['simbolo'] . number_format($n, $dec);
}

/** Tamaño legible de un archivo en bytes, ej: 1.2 MB. */
function fmt_bytes($bytes): string
{
    $bytes = (float) $bytes;
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($u) - 1) { $bytes /= 1024; $i++; }
    return ($i === 0 ? (int) $bytes : number_format($bytes, 1)) . ' ' . $u[$i];
}

/* --------------------------------------------------------------------
 *  Archivos del expediente
 * ------------------------------------------------------------------ */

/** Tipos permitidos en el expediente: extensión => MIME esperado. */
function archivo_tipos_permitidos(): array
{
    return [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'txt'  => 'text/plain',
    ];
}

/** Tamaño máximo permitido por archivo (bytes). */
function archivo_max_bytes(): int
{
    return 10 * 1024 * 1024; // 10 MB
}

/**
 * Permite médicos SIN login: email y contraseña dejan de ser obligatorios, y se
 * agrega la cédula profesional. Un médico sin correo no inicia sesión pero sí
 * recibe citas. Se ejecuta una vez; deja marca en `configuracion`.
 */
function asegurar_esquema_medicos(): void
{
    static $listo = false;
    if ($listo) return;
    $listo = true;

    try {
        if (cfg('esquema_medicos') === '1') return;

        // email y password: de NOT NULL a NULL (médicos sin acceso).
        $col = db()->query("SHOW COLUMNS FROM usuarios LIKE 'email'")->fetch();
        if ($col && stripos((string) ($col['Null'] ?? ''), 'NO') !== false) {
            db()->exec('ALTER TABLE usuarios MODIFY COLUMN email VARCHAR(150) NULL');
        }
        $col = db()->query("SHOW COLUMNS FROM usuarios LIKE 'password_hash'")->fetch();
        if ($col && stripos((string) ($col['Null'] ?? ''), 'NO') !== false) {
            db()->exec('ALTER TABLE usuarios MODIFY COLUMN password_hash VARCHAR(255) NULL');
        }
        // cédula profesional.
        if (!db()->query("SHOW COLUMNS FROM usuarios LIKE 'cedula'")->fetch()) {
            db()->exec('ALTER TABLE usuarios ADD COLUMN cedula VARCHAR(40) DEFAULT NULL AFTER especialidad');
        }

        guardar_cfg(['esquema_medicos' => '1']);
    } catch (Throwable $e) {
        // Sin permisos de DDL: queda la vía manual (sql/medicos.sql).
    }
}

/**
 * Crea, si faltan, la tabla y la columna donde vive la foto del paciente.
 *
 * Las vistas consultan pacientes.foto_mime; si el código se despliega antes de
 * correr sql/foto_paciente.sql, esa columna no existe y MySQL tumba TODAS las
 * páginas que listan pacientes. Un despliegue no debe poder tirar el sitio por
 * una migración pendiente, así que el esquema se asegura solo.
 *
 * Se ejecuta una vez por petición como mucho, y deja de comprobar en cuanto la
 * marca queda guardada en `configuracion`.
 */
function asegurar_esquema_fotos(): void
{
    static $listo = false;
    if ($listo) return;
    $listo = true;

    try {
        if (cfg('esquema_fotos') === '1') return;

        db()->exec(
            'CREATE TABLE IF NOT EXISTS paciente_fotos (
               paciente_id    INT PRIMARY KEY,
               consultorio_id INT NOT NULL DEFAULT 1,
               mime           VARCHAR(40) NOT NULL,
               bytes          LONGBLOB    NOT NULL,
               actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
               CONSTRAINT fk_pfoto_paciente FOREIGN KEY (paciente_id)
                   REFERENCES pacientes(id) ON DELETE CASCADE,
               INDEX idx_pfoto_tenant (consultorio_id)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $col = db()->query("SHOW COLUMNS FROM pacientes LIKE 'foto_mime'")->fetch();
        if (!$col) {
            db()->exec('ALTER TABLE pacientes ADD COLUMN foto_mime VARCHAR(40) DEFAULT NULL');
        }

        guardar_cfg(['esquema_fotos' => '1']);
    } catch (Throwable $e) {
        // Sin permisos de DDL: queda la vía manual (sql/foto_paciente.sql).
    }
}

/**
 * Crea, si faltan, las columnas y el módulo de la agenda en línea.
 *
 * Sin esto, un despliegue sin migración deja dos daños: la tarjeta de "Agenda en
 * línea" no aparece en Configuración (el módulo no existe en el catálogo) y, peor,
 * la agenda truena al generar los enlaces de WhatsApp (citas.token no existe).
 * Una migración pendiente no debe romper el sistema.
 */
function asegurar_esquema_agenda(): void
{
    static $listo = false;
    if ($listo) return;
    $listo = true;

    try {
        if (cfg('esquema_agenda') === '2') return;

        $col = db()->query("SHOW COLUMNS FROM citas LIKE 'token'")->fetch();
        if (!$col) {
            db()->exec(
                "ALTER TABLE citas
                   ADD COLUMN token         VARCHAR(32) DEFAULT NULL,
                   ADD COLUMN confirmada_en DATETIME    DEFAULT NULL,
                   ADD COLUMN cancelada_en  DATETIME    DEFAULT NULL,
                   ADD COLUMN cancelada_por ENUM('paciente','consultorio') DEFAULT NULL,
                   ADD COLUMN origen        ENUM('mostrador','online') NOT NULL DEFAULT 'mostrador',
                   ADD UNIQUE INDEX uq_cita_token (token)"
            );
        }

        // Liga cobro→cita para el pago en línea de la reserva. Sin esto,
        // cobro_crear() con cita_id fallaría al cobrar una cita agendada.
        $c2 = db()->query("SHOW COLUMNS FROM cobros LIKE 'cita_id'")->fetch();
        if (!$c2) {
            db()->exec('ALTER TABLE cobros ADD COLUMN cita_id INT DEFAULT NULL AFTER presupuesto_id');
            // La FK va aparte: si falla (motor sin soporte), la columna basta.
            try {
                db()->exec('ALTER TABLE cobros ADD CONSTRAINT fk_cobro_cita
                            FOREIGN KEY (cita_id) REFERENCES citas(id) ON DELETE SET NULL');
            } catch (Throwable $e) { /* la columna ya sirve sin la FK */ }
        }

        // El módulo y su plan: sin la fila en `modulos`, modulo_activo() lo niega
        // y la agenda en línea queda invisible aunque el código esté desplegado.
        db()->exec("INSERT INTO modulos (clave, nombre, fase, orden)
                    VALUES ('agenda_online', 'Agenda en línea', 2, 21)
                    ON DUPLICATE KEY UPDATE nombre = VALUES(nombre)");
        db()->exec("INSERT INTO plan_modulos (plan_clave, modulo_clave)
                    VALUES ('profesional','agenda_online'), ('clinica','agenda_online')
                    ON DUPLICATE KEY UPDATE plan_clave = VALUES(plan_clave)");

        guardar_cfg(['esquema_agenda' => '2']);
        modulos_activos(true);   // invalida la caché: el módulo ya existe
    } catch (Throwable $e) {
        // Sin permisos de DDL: queda la vía manual (sql/agenda_online.sql).
    }
}

/**
 * Reduce una imagen para guardarla como foto de perfil: recorta al cuadrado por
 * el centro y la deja en $lado px. Una foto de celular de 5 MB acaba pesando
 * unos 50 KB, que es lo que hace viable guardarla en la base de datos.
 * Devuelve [bytes, mime]; si GD no está disponible, devuelve el original.
 */
function foto_redimensionar(string $bytes, string $mime, int $lado = 400): array
{
    if (!function_exists('imagecreatefromstring')) return [$bytes, $mime];

    $img = @imagecreatefromstring($bytes);
    if (!$img) return [$bytes, $mime];

    $w = imagesx($img);
    $h = imagesy($img);
    $corte = min($w, $h);                 // lado del cuadrado a recortar
    $destino = min($lado, $corte);        // no agrandar una foto pequeña

    $out = imagecreatetruecolor($destino, $destino);
    imagecopyresampled(
        $out, $img,
        0, 0,
        (int) (($w - $corte) / 2), (int) (($h - $corte) / 2),   // centrado
        $destino, $destino, $corte, $corte
    );

    ob_start();
    imagejpeg($out, null, 82);            // JPEG: la foto de perfil no necesita alfa
    $nuevo = (string) ob_get_clean();

    imagedestroy($img);
    imagedestroy($out);

    return $nuevo !== '' ? [$nuevo, 'image/jpeg'] : [$bytes, $mime];
}

/**
 * Guarda la foto de un paciente EN LA BASE DE DATOS (tabla paciente_fotos).
 *
 * Antes se guardaba en uploads/, pero esa carpeta no estaba en .gitignore y el
 * despliegue (git clean) borraba las fotos en cada subida de cambios. En la base
 * entran en los respaldos y ya no dependen de cómo se comporte el deploy.
 *
 * Devuelve el mime guardado, o null si no vino archivo o no es una imagen válida.
 * Actualiza también pacientes.foto_mime, que es la marca barata que consultan los
 * listados para saber si hay foto sin cargar el blob.
 */
function guardar_foto_paciente(?array $f, int $paciente_id): ?string
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) return null;
    if ($f['size'] > 6 * 1024 * 1024) return null; // 6 MB de entrada

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
    if (!isset(['image/jpeg' => 1, 'image/png' => 1, 'image/webp' => 1][$mime])) return null;

    $bytes = (string) file_get_contents($f['tmp_name']);
    if ($bytes === '') return null;
    [$bytes, $mime] = foto_redimensionar($bytes, $mime);

    return paciente_foto_escribir($paciente_id, $bytes, $mime) ? $mime : null;
}

/** Escribe (o reemplaza) los bytes de la foto de un paciente del consultorio activo. */
function paciente_foto_escribir(int $paciente_id, string $bytes, string $mime): bool
{
    if (!$paciente_id || !pertenece_al_tenant('pacientes', $paciente_id)) return false;

    $st = db()->prepare(
        'INSERT INTO paciente_fotos (paciente_id, consultorio_id, mime, bytes)
         VALUES (?,?,?,?)
         ON DUPLICATE KEY UPDATE mime = VALUES(mime), bytes = VALUES(bytes)'
    );
    $st->bindValue(1, $paciente_id, PDO::PARAM_INT);
    $st->bindValue(2, tenant_id(), PDO::PARAM_INT);
    $st->bindValue(3, $mime);
    $st->bindValue(4, $bytes, PDO::PARAM_LOB);
    $st->execute();

    db()->prepare('UPDATE pacientes SET foto_mime = ? WHERE id = ? AND consultorio_id = ?')
        ->execute([$mime, $paciente_id, tenant_id()]);

    return true;
}

/** Borra la foto de un paciente (de la base y, si quedaba, del disco). */
function eliminar_foto_paciente(int $paciente_id, ?string $ruta_vieja = null): void
{
    db()->prepare('DELETE FROM paciente_fotos WHERE paciente_id = ? AND consultorio_id = ?')
        ->execute([$paciente_id, tenant_id()]);
    db()->prepare('UPDATE pacientes SET foto_mime = NULL, foto = NULL WHERE id = ? AND consultorio_id = ?')
        ->execute([$paciente_id, tenant_id()]);

    // Restos de la época en que la foto vivía en disco.
    if ($ruta_vieja) {
        $ruta = str_replace(['..', "\0"], '', $ruta_vieja);
        $abs  = __DIR__ . '/../' . ltrim($ruta, '/');
        if (is_file($abs)) { @unlink($abs); }
    }
}

/**
 * URL de la foto de un paciente (o '' si no tiene).
 *
 * NO se enlaza a /uploads directo: esa carpeta está bloqueada por .htaccess y
 * devolvía 403 (la imagen salía rota). Se sirve por pacientes/foto.php, que
 * verifica sesión y consultorio. El sufijo ?v= es para que el navegador note
 * el cambio cuando el paciente se cambia la foto.
 *
 * @param array|null $p Fila del paciente (necesita 'id' y 'foto').
 */
function foto_paciente_url(?array $p): string
{
    // 'foto_mime' es la marca actual (foto en la base); 'foto' es la ruta vieja
    // en disco, que sigue valiendo hasta que se migre sola al abrirla.
    $marca = $p['foto_mime'] ?? $p['foto'] ?? null;
    if (empty($p['id']) || empty($marca)) return '';
    return BASE_URL . '/pacientes/foto?id=' . (int) $p['id'];
}

/**
 * Avatar del paciente: su foto, o un círculo con sus iniciales si no tiene.
 * Devuelve el HTML listo para imprimir, para no repetir el mismo bloque en cada
 * listado. Los nombres de columna varían entre módulos (p.nombre vs pac_nombre),
 * por eso recibe los valores sueltos y no la fila entera.
 *
 * @param int $px Diámetro en píxeles (40 en listados, 72 en encabezados).
 */
function avatar_paciente(?int $id, ?string $nombre, ?string $apellidos, ?string $foto, int $px = 40): string
{
    $url = foto_paciente_url(['id' => $id, 'foto' => $foto]);
    $lado = (int) $px;

    if ($url) {
        return '<img src="' . e($url) . '" class="rounded-circle flex-shrink-0" alt=""'
             . ' style="width:' . $lado . 'px;height:' . $lado . 'px;object-fit:cover">';
    }

    $ini = strtoupper(mb_substr((string) $nombre, 0, 1) . mb_substr((string) $apellidos, 0, 1));
    return '<span class="rounded-circle d-inline-flex align-items-center justify-content-center fw-semibold flex-shrink-0"'
         . ' style="width:' . $lado . 'px;height:' . $lado . 'px;font-size:' . round($lado * 0.36) . 'px;'
         . 'background:color-mix(in srgb,var(--brand) 18%,transparent);color:var(--brand)">'
         . e($ini) . '</span>';
}

/** Carpeta física donde se guardan los archivos de un paciente (la crea si falta). */
function archivo_dir(int $paciente_id): string
{
    $dir = __DIR__ . '/../uploads/expedientes/' . tenant_id() . '/' . $paciente_id;
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    return $dir;
}

/** Icono de Bootstrap según la extensión del archivo. */
function archivo_icono(string $nombre): string
{
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) return 'bi-file-earmark-image';
    if ($ext === 'pdf')                       return 'bi-file-earmark-pdf';
    if (in_array($ext, ['doc', 'docx'], true)) return 'bi-file-earmark-word';
    if (in_array($ext, ['xls', 'xlsx'], true)) return 'bi-file-earmark-excel';
    if ($ext === 'txt')                       return 'bi-file-earmark-text';
    return 'bi-file-earmark';
}

/**
 * Valida y guarda un archivo subido al expediente de un paciente.
 * No imprime nada: el llamador decide qué hacer con el resultado.
 *
 * @param array|null $f           Entrada de $_FILES (o null si no vino).
 * @param int        $consulta_id Liga opcional a una consulta (0 = ninguna).
 * @return array{estado:string,mensaje:string}  estado: 'ok' | 'vacio' | 'error'.
 */
function guardar_archivo_expediente(?array $f, int $paciente_id, int $usuario_id,
                                    ?string $descripcion = null, int $consulta_id = 0): array
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['estado' => 'vacio', 'mensaje' => 'No se seleccionó ningún archivo.'];
    }
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        return ['estado' => 'error', 'mensaje' => 'El archivo supera el tamaño máximo permitido.'];
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return ['estado' => 'error', 'mensaje' => 'No se pudo subir el archivo. Inténtalo de nuevo.'];
    }
    if ($f['size'] > archivo_max_bytes()) {
        return ['estado' => 'error', 'mensaje' => 'El archivo supera el máximo de ' . fmt_bytes(archivo_max_bytes()) . '.'];
    }

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset(archivo_tipos_permitidos()[$ext])) {
        return ['estado' => 'error', 'mensaje' => 'Tipo de archivo no permitido. Usa PDF, imagen, Word, Excel o texto.'];
    }
    // Comprueba el MIME real del contenido, no solo la extensión.
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';

    $nombre_guardado = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], archivo_dir($paciente_id) . '/' . $nombre_guardado)) {
        return ['estado' => 'error', 'mensaje' => 'No se pudo guardar el archivo en el servidor.'];
    }

    db()->prepare(
        'INSERT INTO archivos
         (consultorio_id, paciente_id, consulta_id, subido_por, nombre_original, nombre_guardado, mime, tamano, descripcion)
         VALUES (?,?,?,?,?,?,?,?,?)'
    )->execute([
        tenant_id(), $paciente_id, $consulta_id ?: null, $usuario_id,
        mb_substr($f['name'], 0, 255), $nombre_guardado, $mime, (int) $f['size'],
        ($descripcion = trim((string) $descripcion)) !== '' ? $descripcion : null,
    ]);
    // El id se devuelve para que el llamador pueda ligar el archivo a otra cosa
    // (p. ej. laboratorio marca el PDF del resultado con su orden).
    return ['estado' => 'ok', 'mensaje' => 'Archivo agregado al expediente.',
            'id' => (int) db()->lastInsertId()];
}

/**
 * Normaliza los campos editables de un paciente desde $_POST.
 * Devuelve un mapa columna => valor (listo para INSERT/UPDATE), compartido
 * por pacientes/create.php y edit.php para no duplicar la lista.
 */
/**
 * Política de contraseñas del personal (SGSI): mínimo 10 caracteres, con
 * letras y números, distinta del correo y fuera de la lista de las más
 * usadas. Devuelve el motivo del rechazo o null si es aceptable.
 */
function password_politica(string $pass, string $email = ''): ?string
{
    if (mb_strlen($pass) < 10) return t('La contraseña debe tener al menos 10 caracteres.');
    if (!preg_match('/\pL/u', $pass) || !preg_match('/\d/', $pass)) return t('La contraseña debe combinar letras y números.');
    $l = mb_strtolower($pass);
    $usuario = mb_strtolower((string) strtok($email, '@'));
    if ($usuario !== '' && strlen($usuario) >= 4 && str_contains($l, $usuario)) return t('La contraseña no debe contener tu correo.');
    foreach (['1234567890', 'contrasena', 'contraseña', 'password', 'qwerty', 'consultorio', 'mediagenda', 'medios', 'doctor', 'clinica', '12345678', 'abc123'] as $x) {
        if (str_contains($l, $x)) return t('Esa contraseña es muy fácil de adivinar. Usa una frase o combinación propia.');
    }
    if (preg_match('/(.)\1{4,}/u', $pass)) return t('La contraseña no debe repetir el mismo carácter tantas veces.');
    return null;
}

/* --------------------------------------------------------------------
 *  Identificación del paciente (NOM-024, Tabla 1: datos mínimos)
 * ------------------------------------------------------------------ */

/** Entidades federativas: clave INEGI => [nombre, clave RENAPO usada en la CURP]. */
function entidades_inegi(): array
{
    return [
        '01' => ['Aguascalientes', 'AS'], '02' => ['Baja California', 'BC'], '03' => ['Baja California Sur', 'BS'], '04' => ['Campeche', 'CC'],
        '05' => ['Coahuila de Zaragoza', 'CL'], '06' => ['Colima', 'CM'], '07' => ['Chiapas', 'CS'], '08' => ['Chihuahua', 'CH'],
        '09' => ['Ciudad de México', 'DF'], '10' => ['Durango', 'DG'], '11' => ['Guanajuato', 'GT'], '12' => ['Guerrero', 'GR'],
        '13' => ['Hidalgo', 'HG'], '14' => ['Jalisco', 'JC'], '15' => ['México', 'MC'], '16' => ['Michoacán de Ocampo', 'MN'],
        '17' => ['Morelos', 'MS'], '18' => ['Nayarit', 'NT'], '19' => ['Nuevo León', 'NL'], '20' => ['Oaxaca', 'OC'],
        '21' => ['Puebla', 'PL'], '22' => ['Querétaro', 'QT'], '23' => ['Quintana Roo', 'QR'], '24' => ['San Luis Potosí', 'SP'],
        '25' => ['Sinaloa', 'SL'], '26' => ['Sonora', 'SR'], '27' => ['Tabasco', 'TC'], '28' => ['Tamaulipas', 'TS'],
        '29' => ['Tlaxcala', 'TL'], '30' => ['Veracruz de Ignacio de la Llave', 'VZ'], '31' => ['Yucatán', 'YN'], '32' => ['Zacatecas', 'ZS'],
        'NE' => ['Nacido en el extranjero', 'NE'],
    ];
}

/** Motivos válidos para registrar a un paciente sin CURP (el sistema nunca la genera). */
function curp_motivos(): array
{
    return ['extranjero' => 'Extranjero sin CURP', 'recien_nacido' => 'Recién nacido sin registro', 'no_la_tiene' => 'No tiene o no la proporcionó', 'urgencia' => 'Atención de urgencia, se obtendrá después'];
}

/** Nacionalidades frecuentes (ISO 3166 alfa-3). */
function nacionalidades(): array
{
    return ['MEX' => 'Mexicana', 'USA' => 'Estadounidense', 'GTM' => 'Guatemalteca', 'HND' => 'Hondureña', 'SLV' => 'Salvadoreña', 'NIC' => 'Nicaragüense',
            'CUB' => 'Cubana', 'VEN' => 'Venezolana', 'COL' => 'Colombiana', 'HTI' => 'Haitiana', 'ARG' => 'Argentina', 'PER' => 'Peruana', 'ECU' => 'Ecuatoriana',
            'CHL' => 'Chilena', 'ESP' => 'Española', 'CAN' => 'Canadiense', 'BRA' => 'Brasileña', 'OTR' => 'Otra'];
}

/** Columnas de identificación NOM-024 en pacientes (migración perezosa). */
function asegurar_identificacion(): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        $cols = array_column(db()->query('SHOW COLUMNS FROM pacientes')->fetchAll(), 'Field');
        $add = [];
        foreach (['primer_apellido' => 'VARCHAR(100) NULL', 'segundo_apellido' => 'VARCHAR(100) NULL', 'entidad_nacimiento' => 'VARCHAR(2) NULL',
                  'nacionalidad' => "VARCHAR(3) NULL", 'curp_motivo' => 'VARCHAR(20) NULL',
                  'res_entidad' => 'VARCHAR(2) NULL', 'res_municipio' => 'VARCHAR(5) NULL', 'res_localidad' => 'VARCHAR(9) NULL',
                  'consent_datos_en' => 'DATETIME NULL', 'consent_datos_por' => 'INT NULL', 'consent_compartir' => 'TINYINT(1) NOT NULL DEFAULT 0'] as $c => $def) {
            if (!in_array($c, $cols, true)) $add[] = "ADD COLUMN $c $def";
        }
        if ($add) db()->exec('ALTER TABLE pacientes ' . implode(', ', $add));
    } catch (Throwable $e) { /* sin permisos de DDL */ }
}

/** Lo que le falta a un paciente para cumplir los datos mínimos de identificación. */
function paciente_faltantes_nom024(array $p): array
{
    $f = [];
    if (trim((string) ($p['nombre'] ?? '')) === '') $f[] = 'nombre';
    if (trim((string) ($p['primer_apellido'] ?? '')) === '') $f[] = 'primer apellido';
    if (empty($p['fecha_nacimiento'])) $f[] = 'fecha de nacimiento';
    if (empty($p['sexo'])) $f[] = 'sexo';
    if (empty($p['entidad_nacimiento'])) $f[] = 'entidad de nacimiento';
    if (empty($p['nacionalidad'])) $f[] = 'nacionalidad';
    if (empty($p['curp']) && empty($p['curp_motivo'])) $f[] = 'CURP (o el motivo por el que no tiene)';
    return $f;
}

function paciente_post_campos(array $post): array
{
    $t = fn(string $k) => (($v = trim((string) ($post[$k] ?? ''))) !== '' ? $v : null);
    $up = fn(string $k) => (($v = strtoupper(trim((string) ($post[$k] ?? '')))) !== '' ? $v : null);
    $sangres = ['O+','O-','A+','A-','B+','B-','AB+','AB-'];
    // Veterinaria: la ficha es de una mascota; "apellidos" son los del propietario.
    $vet = [];
    if (es_veterinaria()) {
        asegurar_campos_veterinaria();
        $vet = [
            'especie'      => in_array($post['especie'] ?? '', especies_vet(), true) ? $post['especie'] : null,
            'raza'         => $t('raza'),
            'color'        => $t('color'),
            'propietario'  => $t('propietario'),
            'microchip'    => $t('microchip'),
            'esterilizado' => in_array($post['esterilizado'] ?? '', ['0', '1'], true) ? (int) $post['esterilizado'] : null,
        ];
    }
    // Tipo de paciente: el que se eligió, o el del giro (dental → dental).
    $tipoDef = giro()['tipo'] ?? 'medico';
    return array_merge($vet + [
        'nombre'                  => trim((string) ($post['nombre'] ?? '')),
        'apellidos'               => trim((string) ($post['apellidos'] ?? '')),
        'fecha_nacimiento'        => ($post['fecha_nacimiento'] ?? '') ?: null,
        'sexo'                    => in_array($post['sexo'] ?? '', ['M','F','O'], true) ? $post['sexo'] : null,
        'telefono'                => $t('telefono'),
        'email'                   => $t('email'),
        'direccion'               => $t('direccion'),
        'tipo'                    => in_array($post['tipo'] ?? '', ['medico','dental'], true) ? $post['tipo'] : $tipoDef,
        'curp'                    => $up('curp'),
        'rfc'                     => $up('rfc'),
        'ine'                     => $up('ine'),
        'tipo_sangre'             => in_array($post['tipo_sangre'] ?? '', $sangres, true) ? $post['tipo_sangre'] : null,
        'contacto_nombre'         => $t('contacto_nombre'),
        'contacto_telefono'       => $t('contacto_telefono'),
        'contacto_parentesco'     => $t('contacto_parentesco'),
        'alergias'                => $t('alergias'),
        'antecedentes'            => $t('antecedentes'),
        'antecedentes_familiares' => $t('antecedentes_familiares'),
        'cirugias'                => $t('cirugias'),
        'vacunas'                 => $t('vacunas'),
        'enf_cronicas'            => $t('enf_cronicas'),
        'habitos'                 => $t('habitos'),
        'notas'                   => $t('notas'),
    ], paciente_campos_identificacion($post));
}

/**
 * Campos de identificación NOM-024 desde el formulario. Si vienen el primer y
 * segundo apellido por separado, "apellidos" (lo que usa todo el sistema para
 * mostrar y buscar) se arma con ellos. Solo se devuelven las columnas que
 * existen, para no romper el guardado si la migración no pudo correr.
 */
function paciente_campos_identificacion(array $post): array
{
    if (es_veterinaria()) return [];
    asegurar_identificacion();
    static $cols = null;
    if ($cols === null) { try { $cols = array_column(db()->query('SHOW COLUMNS FROM pacientes')->fetchAll(), 'Field'); } catch (Throwable $e) { $cols = []; } }
    if (!in_array('primer_apellido', $cols, true)) return [];
    $pa = trim((string) ($post['primer_apellido'] ?? ''));
    $sa = trim((string) ($post['segundo_apellido'] ?? ''));
    $out = [
        'primer_apellido'    => $pa !== '' ? $pa : null,
        'segundo_apellido'   => $sa !== '' ? $sa : null,
        'entidad_nacimiento' => isset(entidades_inegi()[$post['entidad_nacimiento'] ?? '']) ? $post['entidad_nacimiento'] : null,
        'nacionalidad'       => isset(nacionalidades()[$post['nacionalidad'] ?? '']) ? $post['nacionalidad'] : null,
        'curp_motivo'        => isset(curp_motivos()[$post['curp_motivo'] ?? '']) && trim((string) ($post['curp'] ?? '')) === '' ? $post['curp_motivo'] : null,
    ];
    if ($pa !== '') $out['apellidos'] = trim($pa . ' ' . $sa);
    // Domicilio con claves INEGI (entidad 2, municipio 5 = ent+mun, localidad 9 = ent+mun+loc).
    if (in_array('res_entidad', $cols, true)) {
        $re = preg_replace('/\D/', '', (string) ($post['res_entidad'] ?? ''));
        $rm = preg_replace('/\D/', '', (string) ($post['res_municipio'] ?? ''));
        $rl = preg_replace('/\D/', '', (string) ($post['res_localidad'] ?? ''));
        $out['res_entidad']   = isset(entidades_inegi()[$re]) ? $re : null;
        $out['res_municipio'] = strlen($rm) === 5 && str_starts_with($rm, (string) $re) ? $rm : null;
        $out['res_localidad'] = strlen($rl) === 9 && $out['res_municipio'] && str_starts_with($rl, $rm) ? $rl : null;
    }
    // Consentimiento informado para el tratamiento de datos (se guarda la fecha
    // en que se marcó por primera vez y quién lo registró).
    if (in_array('consent_datos_en', $cols, true) && array_key_exists('consent_form', $post)) {
        if (!empty($post['consent_datos'])) {
            $out['consent_datos_en']  = !empty($post['consent_datos_en']) ? $post['consent_datos_en'] : date('Y-m-d H:i:s');
            $out['consent_datos_por'] = !empty($post['consent_datos_por']) ? (int) $post['consent_datos_por'] : (int) (current_user()['id'] ?? 0);
        } else {
            $out['consent_datos_en'] = null; $out['consent_datos_por'] = null;
        }
        $out['consent_compartir'] = !empty($post['consent_compartir']) ? 1 : 0;
    }
    return $out;
}

/* --------------------------------------------------------------------
 *  Recordatorios / WhatsApp (click-to-chat)
 * ------------------------------------------------------------------ */

/** Normaliza un teléfono a solo dígitos en formato internacional (E.164 sin +). */
function tel_e164(?string $tel): string
{
    $d = preg_replace('/\D/', '', (string) $tel);
    // Con "+" o "00" ya trae su lada, sea del país que sea.
    $internacional = (bool) preg_match('/^\s*\(?\s*(\+|00)/', (string) $tel);
    $d = ltrim($d, '0');
    if ($d === '' || $internacional) return $d;
    $lada = lada_actual();
    $max  = tel_max_local($lada);
    if (strlen($d) > $max && strncmp($d, $lada, strlen($lada)) === 0) return $d;
    // Si parece un número local, anteponemos la lada del país.
    if (strlen($d) <= max(10, $max)) { $d = $lada . $d; }
    return $d;
}

/** Plantilla de recordatorio con marcadores reemplazados. */
function mensaje_recordatorio(string $paciente, string $fecha, string $hora, ?string $enlace = null): string
{
    // Con enlace, la plantilla por omisión pide confirmar con un clic. Es la
    // diferencia entre "por favor confirme" (que nadie hace) y un botón.
    $porOmision = $enlace
        ? 'Hola {paciente}, le recordamos su cita en {consultorio} el {fecha} a las {hora}. '
          . 'Confirme o cancele aquí: {enlace}'
        : 'Hola {paciente}, le recordamos su cita en {consultorio} el {fecha} a las {hora}. '
          . 'Por favor confirme su asistencia. ¡Gracias!';
    // Veterinaria: el mensaje lo lee el dueño; se habla DE la mascota.
    if (es_veterinaria()) {
        $porOmision = 'Hola, le recordamos la cita de {paciente} en {consultorio} el {fecha} a las {hora}. '
            . ($enlace ? 'Confirme o cancele aquí: {enlace}' : 'Por favor confirme su asistencia. ¡Gracias!');
    }

    $plantilla = cfg('recordatorio_plantilla', $porOmision);

    // Si el consultorio personalizó su plantilla y no puso {enlace}, se agrega
    // al final: la confirmación no debe perderse por olvidar un marcador.
    if ($enlace && strpos($plantilla, '{enlace}') === false) {
        $plantilla .= ' ' . t('Confirme o cancele aquí') . ': {enlace}';
    }

    return strtr($plantilla, [
        '{paciente}'    => $paciente,
        '{consultorio}' => marca_nombre(),
        '{fecha}'       => $fecha,
        '{hora}'        => $hora,
        '{enlace}'      => $enlace ?? '',
    ]);
}

/** URL wa.me para abrir WhatsApp con un mensaje pre-cargado. '' si no hay tel. */
function wa_link(?string $telefono, string $mensaje): string
{
    $tel = tel_e164($telefono);
    if ($tel === '') return '';
    return 'https://wa.me/' . $tel . '?text=' . rawurlencode($mensaje);
}

/**
 * Enlace de WhatsApp SIN destinatario: abre el selector de contactos con el
 * mensaje ya escrito. wa_link() necesita un teléfono; esto es para cuando el
 * dueño quiere mandar algo y todavía no sabe a quién.
 */
function wa_compartir(string $texto): string
{
    return 'https://wa.me/?text=' . rawurlencode($texto);
}

/** Devuelve color de badge Bootstrap según el estado de la cita. */
function estado_badge(string $estado): string
{
    return [
        'programada'  => 'secondary',
        'confirmada'  => 'info',
        'esperando'   => 'warning',
        'en_consulta' => 'primary',
        'atendida'    => 'success',
        'cancelada'   => 'danger',
        'no_asistio'  => 'dark',
    ][$estado] ?? 'secondary';
}

function estado_label(string $estado): string
{
    return t([
        'programada'  => 'Programada',
        'confirmada'  => 'Confirmada',
        'esperando'   => 'En espera',
        'en_consulta' => 'En consulta',
        'atendida'    => 'Atendida',
        'cancelada'   => 'Cancelada',
        'no_asistio'  => 'No asistió',
    ][$estado] ?? $estado);
}

/* --------------------------------------------------------------------
 *  Presupuestos / planes de tratamiento
 * ------------------------------------------------------------------ */

/** Estados de un presupuesto: clave => [etiqueta, color de badge]. */
function presupuesto_estados(): array
{
    return [
        'borrador'  => ['Borrador',  'secondary'],
        'propuesto' => ['Propuesto', 'info'],
        'aceptado'  => ['Aceptado',  'primary'],
        'terminado' => ['Terminado', 'success'],
        'rechazado' => ['Rechazado', 'danger'],
        'cancelado' => ['Cancelado', 'dark'],
    ];
}

function presupuesto_estado_label(string $estado): string
{
    return t(presupuesto_estados()[$estado][0] ?? $estado);
}

function presupuesto_estado_badge(string $estado): string
{
    return presupuesto_estados()[$estado][1] ?? 'secondary';
}

/**
 * Un presupuesto cuenta como trabajo comprometido (y por tanto su saldo es
 * cobrable) solo cuando el paciente ya lo aceptó.
 */
function presupuesto_es_cobrable(string $estado): bool
{
    return in_array($estado, ['aceptado', 'terminado'], true);
}

/** Suma de abonos registrados a un presupuesto. */
function presupuesto_pagado(int $presupuesto_id): float
{
    $st = db()->prepare(
        'SELECT COALESCE(SUM(monto),0) FROM presupuesto_pagos
         WHERE presupuesto_id = ? AND consultorio_id = ?'
    );
    $st->execute([$presupuesto_id, tenant_id()]);
    return (float) $st->fetchColumn();
}

/**
 * Siguiente folio de presupuesto del consultorio, por año: PRE-2026-0007.
 * Se calcula sobre el consecutivo ya usado en el año, no sobre el id, para que
 * cada consultorio lleve su propia numeración corrida.
 */
function presupuesto_siguiente_folio(): string
{
    $prefijo = 'PRE-' . date('Y') . '-';
    $desde   = strlen($prefijo) + 1; // posición del consecutivo dentro del folio
    $st = db()->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(folio, $desde) AS UNSIGNED)), 0)
         FROM presupuestos WHERE consultorio_id = ? AND folio LIKE ?"
    );
    $st->execute([tenant_id(), $prefijo . '%']);
    $n = (int) $st->fetchColumn() + 1;
    return $prefijo . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/**
 * Construye una URL absoluta del sitio (Mercado Pago exige back/notification
 * URL completas, y rechaza las que no son https).
 *
 * Tras un proxy o balanceador (Hostinger, Cloudflare) la conexión al servidor
 * es HTTP y `$_SERVER['HTTPS']` viene vacío: el esquema real lo dice
 * X-Forwarded-Proto. Sin mirarlo, las URLs saldrían como http:// y Mercado
 * Pago rechazaría la preferencia.
 */
function url_absoluta(string $path): string
{
    // Por CLI (el cron de recordatorios) no hay HTTP_HOST: el enlace saldría
    // como http://localhost y llegaría roto al correo del paciente. SITIO_URL
    // (variable de entorno o constante en el archivo de secretos) da el dominio
    // real en ese caso.
    if (PHP_SAPI === 'cli' || empty($_SERVER['HTTP_HOST'])) {
        $base = getenv('SITIO_URL') ?: (defined('SITIO_URL') ? SITIO_URL : '');
        $base = rtrim((string) $base, '/');
        if ($base !== '') return $base . BASE_URL . $path;
    }

    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['SERVER_PORT'] ?? '') == 443
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https://' : 'http://') . $host . BASE_URL . $path;
}

/* --------------------------------------------------------------------
 *  Agenda en línea y confirmación de cita
 * ------------------------------------------------------------------ */

/**
 * Token del enlace que se le manda al paciente para confirmar o cancelar.
 * Se genera una vez y vive en la propia cita: muere con ella, así que el enlace
 * se invalida solo cuando la cita se borra.
 */
function cita_token(int $cita_id): string
{
    $st = db()->prepare('SELECT token FROM citas WHERE id = ? AND consultorio_id = ?');
    $st->execute([$cita_id, tenant_id()]);
    $token = (string) ($st->fetchColumn() ?: '');

    if ($token === '') {
        $token = bin2hex(random_bytes(16));
        db()->prepare('UPDATE citas SET token = ? WHERE id = ? AND consultorio_id = ?')
            ->execute([$token, $cita_id, tenant_id()]);
    }
    return $token;
}

/** URL pública para que el paciente confirme o cancele su cita. */
function cita_enlace(int $cita_id): string
{
    return url_absoluta('/agenda/confirmar?t=' . cita_token($cita_id));
}

/**
 * Folio legible de una cita a partir de su id: CITA-000123. No es una columna
 * nueva — se deriva del id, así que sirve de inmediato para citas ya creadas y
 * es estable y único. Da al paciente y al personal un código fácil de citar.
 */
function cita_folio(int $cita_id): string
{
    return 'CITA-' . str_pad((string) $cita_id, 6, '0', STR_PAD_LEFT);
}

/** URL pública de la página de reservas de un consultorio. */
function agenda_online_url(string $slug): string
{
    return url_absoluta('/agenda/reservar?c=' . rawurlencode($slug));
}

/**
 * Guarda una imagen de marca subida por el consultorio (logo o portada) y
 * devuelve su URL pública.
 *
 * Vive aquí porque lo necesitan dos campos y la validación no es trivial:
 * extensión, MIME real del contenido y tamaño. Duplicarla era pedir que una
 * de las dos copias se quedara sin alguna comprobación.
 *
 * Ambas van a assets/logos/ —ya está fuera de git y excluida del despliegue,
 * así que un archivo subido por el consultorio nunca se pierde al publicar—
 * y se distinguen por el prefijo del nombre.
 *
 * @return array{ok:bool, url:string, error:string}
 */
function subir_imagen_marca(?array $f, string $prefijo): array
{
    $nada = ['ok' => false, 'url' => '', 'error' => ''];
    if (!$f || empty($f['name'])) return $nada;   // no subieron nada: no es error

    $perm = ['jpg' => 1, 'jpeg' => 1, 'png' => 1, 'gif' => 1, 'webp' => 1];
    $ext  = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));

    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return ['ok' => false, 'url' => '', 'error' => t('No se pudo subir la imagen. Inténtalo de nuevo.')];
    }
    // Se comprueba el contenido real, no solo la extensión del nombre.
    if (!isset($perm[$ext]) || strpos((string) mime_content_type($f['tmp_name']), 'image/') !== 0) {
        return ['ok' => false, 'url' => '', 'error' => t('Debe ser una imagen PNG, JPG, WEBP o GIF.')];
    }
    if ($f['size'] > 2 * 1024 * 1024) {
        return ['ok' => false, 'url' => '', 'error' => t('La imagen supera el máximo de 2 MB.')];
    }

    $dir = __DIR__ . '/../assets/logos';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $nombre = $prefijo . '_' . tenant_id() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $nombre)) {
        return ['ok' => false, 'url' => '', 'error' => t('No se pudo guardar la imagen en el servidor.')];
    }
    return ['ok' => true, 'url' => BASE_URL . '/assets/logos/' . $nombre, 'error' => ''];
}

/**
 * Columnas del catálogo para la página pública: descripción, foto, si se
 * publica y si se enseña el precio. Se agregan solas la primera vez.
 */
function asegurar_servicios_publicos(): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        if (db()->query("SHOW COLUMNS FROM servicios LIKE 'mostrar_precio'")->fetch()) return;
        db()->exec("ALTER TABLE servicios
            ADD COLUMN IF NOT EXISTS descripcion    TEXT DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS foto           VARCHAR(255) DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS publico        TINYINT(1) NOT NULL DEFAULT 1,
            ADD COLUMN IF NOT EXISTS mostrar_precio TINYINT(1) NOT NULL DEFAULT 1");
    } catch (Throwable $e) { /* sin permisos de ALTER: la página pública usa lo básico */ }
}

/* --------------------------------------------------------------------
 *  Reseñas de pacientes
 * ------------------------------------------------------------------ */

/**
 * Crea (o recupera) la invitación a reseñar de una cita atendida y devuelve su
 * token. Idempotente: reenviar la invitación no genera una reseña nueva ni
 * borra la que el paciente ya escribió.
 *
 * Devuelve '' si la cita no da derecho a reseña.
 */
function resena_invitar(int $cita_id): string
{
    $st = db()->prepare(
        "SELECT id, paciente_id, medico_id, estado FROM citas
         WHERE id = ? AND consultorio_id = ?"
    );
    $st->execute([$cita_id, tenant_id()]);
    $c = $st->fetch();
    // Solo se pide opinión de una consulta que de verdad ocurrió.
    if (!$c || $c['estado'] !== 'atendida') return '';

    $ya = db()->prepare('SELECT token FROM resenas WHERE cita_id = ? AND consultorio_id = ?');
    $ya->execute([$cita_id, tenant_id()]);
    if ($tok = $ya->fetchColumn()) return (string) $tok;

    $token = bin2hex(random_bytes(16));
    try {
        db()->prepare(
            'INSERT INTO resenas (consultorio_id, cita_id, paciente_id, medico_id, token, invitada_en)
             VALUES (?,?,?,?,?,NOW())'
        )->execute([tenant_id(), $cita_id, (int) $c['paciente_id'],
                    ((int) $c['medico_id']) ?: null, $token]);
    } catch (Throwable $e) {
        return '';   // carrera contra otra pestaña, o la tabla aún no existe
    }
    return $token;
}

/** URL pública donde el paciente deja su reseña. */
function resena_enlace(string $token): string
{
    return url_absoluta('/resena/index?t=' . $token);
}

/**
 * Promedio y total de las reseñas PUBLICADAS de un consultorio.
 * @return array{promedio:float, total:int}
 */
function resenas_resumen(?int $cid = null): array
{
    $cid = $cid ?: tenant_id();
    try {
        $st = db()->prepare(
            "SELECT ROUND(AVG(estrellas), 1) AS promedio, COUNT(*) AS total
             FROM resenas WHERE consultorio_id = ? AND estado = 'publicada' AND estrellas IS NOT NULL"
        );
        $st->execute([$cid]);
        $r = $st->fetch() ?: [];
        return ['promedio' => (float) ($r['promedio'] ?? 0), 'total' => (int) ($r['total'] ?? 0)];
    } catch (Throwable $e) {
        return ['promedio' => 0.0, 'total' => 0];
    }
}

/**
 * Reseñas publicadas de un consultorio, para la página pública.
 * El nombre del paciente se recorta a nombre + inicial del apellido: la
 * reseña es pública y el expediente no.
 */
function resenas_publicas(?int $cid = null, int $limite = 12): array
{
    $cid = $cid ?: tenant_id();
    try {
        $st = db()->prepare(
            "SELECT r.estrellas, r.comentario, r.respuesta, r.respondida_en,
                    p.nombre AS pac_nombre, p.apellidos AS pac_ape, u.nombre AS med_nombre
             FROM resenas r
             JOIN pacientes p ON p.id = r.paciente_id
             LEFT JOIN usuarios u ON u.id = r.medico_id
             WHERE r.consultorio_id = ? AND r.estado = 'publicada' AND r.estrellas IS NOT NULL
             ORDER BY r.respondida_en DESC
             LIMIT " . max(1, min(50, $limite))
        );
        $st->execute([$cid]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $ini = trim((string) $r['pac_ape']) !== '' ? mb_substr(trim($r['pac_ape']), 0, 1) . '.' : '';
            $out[] = [
                'estrellas'  => (int) $r['estrellas'],
                'comentario' => (string) ($r['comentario'] ?? ''),
                'respuesta'  => (string) ($r['respuesta'] ?? ''),
                'fecha'      => (string) ($r['respondida_en'] ?? ''),
                'autor'      => trim($r['pac_nombre'] . ' ' . $ini),
                'medico'     => (string) ($r['med_nombre'] ?? ''),
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/** Pinta las estrellas de una calificación (llenas y vacías). */
function resena_estrellas(float $n, string $clase = ''): string
{
    $html = '<span class="' . e($clase) . '">';
    for ($i = 1; $i <= 5; $i++) {
        $html .= '<i class="bi bi-star' . ($i <= round($n) ? '-fill' : '') . '"></i>';
    }
    return $html . '</span>';
}

/**
 * Coordenadas de un enlace de Google Maps, o '' si no se pueden sacar.
 *
 * El consultorio pega la URL que le da "Compartir" en Maps. Las formas útiles
 * traen la posición dentro de la propia URL:
 *   .../@19.4326,-99.1332,17z/...      el centro del mapa
 *   ...!3d19.4326!4d-99.1332           el pin exacto del lugar
 * Los enlaces cortos (maps.app.goo.gl) NO la traen: son una redirección, y
 * seguirla desde el servidor en cada visita sería lento y frágil. En ese caso
 * se devuelve '' y el mapa cae a buscar por dirección, que es lo que había.
 */
function mapa_coords(string $url): string
{
    $url = trim($url);
    if ($url === '') return '';

    // El pin real (!3d lat !4d lng) manda sobre el centro de la vista (@).
    if (preg_match('/!3d(-?\d{1,3}\.\d+)!4d(-?\d{1,3}\.\d+)/', $url, $m)) {
        return $m[1] . ',' . $m[2];
    }
    if (preg_match('/@(-?\d{1,3}\.\d+),(-?\d{1,3}\.\d+)/', $url, $m)) {
        return $m[1] . ',' . $m[2];
    }
    // También se acepta pegar las coordenadas a secas: "19.4326, -99.1332".
    if (preg_match('/^\s*(-?\d{1,3}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)\s*$/', $url, $m)) {
        return $m[1] . ',' . $m[2];
    }
    return '';
}

/**
 * URL del mapa embebido del consultorio. Prefiere las coordenadas exactas y
 * cae a la dirección en texto: una dirección como "Consultorio 3, Centro" la
 * sitúa Google donde puede, y muchas veces no es donde está la clínica.
 * Devuelve '' si no hay ni una cosa ni la otra.
 */
function mapa_embed_url(string $mapa, string $direccion): string
{
    $q = mapa_coords($mapa) ?: trim($direccion);
    if ($q === '') return '';
    return 'https://maps.google.com/maps?q=' . rawurlencode($q) . '&z=16&output=embed';
}

/** URL para ABRIR el mapa en la app o en el navegador (botón "Cómo llegar"). */
function mapa_ir_url(string $mapa, string $direccion): string
{
    $q = mapa_coords($mapa) ?: trim($direccion);
    if ($q === '') return '';
    return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($q);
}

/**
 * Añade foto y semblanza a `usuarios` si aún no existen (self-healing, igual
 * que ensure_cardio_table y compañía). El equipo del micrositio las necesita
 * y no conviene que la página falle porque falta correr un .sql.
 */
function asegurar_perfil_medico(): void
{
    static $listo = false;
    if ($listo) return;
    $listo = true;
    try {
        if (!db()->query("SHOW COLUMNS FROM usuarios LIKE 'foto'")->fetch()) {
            db()->exec('ALTER TABLE usuarios ADD COLUMN foto VARCHAR(255) DEFAULT NULL');
        }
        if (!db()->query("SHOW COLUMNS FROM usuarios LIKE 'semblanza'")->fetch()) {
            db()->exec('ALTER TABLE usuarios ADD COLUMN semblanza VARCHAR(600) DEFAULT NULL');
        }
    } catch (Throwable $e) { /* sin permisos de ALTER: el perfil queda sin foto */ }
}

/**
 * URL de la página pública del consultorio (su micrositio).
 * Sin argumento usa el consultorio en sesión, que es el caso normal desde
 * el panel: el dueño quiere abrir LA SUYA, no la de nadie más.
 */
function micrositio_url(?string $slug = null): string
{
    $slug = $slug ?? (string) (tenant()['slug'] ?? '');
    return $slug !== '' ? url_absoluta('/c/' . rawurlencode($slug)) : '';
}

/**
 * ¿La página pública del consultorio en sesión está visible para cualquiera?
 * consultorio_publico() solo sirve las de estado 'activa' o 'trial': una
 * cuenta suspendida o vencida deja de tener página, y el panel debe decirlo
 * en vez de ofrecer un enlace que da 404.
 */
function micrositio_visible(): bool
{
    $t = tenant();
    return $t !== null && ($t['slug'] ?? '') !== ''
        && in_array($t['estado'] ?? '', ['activa', 'trial'], true);
}

/**
 * Checklist de la página pública del consultorio: TODOS los puntos, cada uno
 * con si ya está cumplido, su etiqueta y dónde se arregla.
 *
 * Existe porque un consultorio recién dado de alta estrena micrositio vacío:
 * sin logo, sin servicios y con el nombre del producto en vez del suyo. La
 * página funciona igual, pero no vende, y el dueño no tiene forma de saber qué
 * le falta salvo abrirla y compararla con lo que imaginaba.
 *
 * Devuelve la lista COMPLETA (no solo lo pendiente) para que el porcentaje y
 * los botones salgan del mismo sitio: con dos listas separadas, añadir una
 * comprobación y olvidar el total daba un avance mentiroso.
 *
 * @return list<array{clave:string, ok:bool, etiqueta:string, url:string}>
 */
function micrositio_checklist(): array
{
    $cfgUrl = BASE_URL . '/configuracion/index';
    $lleno  = fn(string $k) => trim((string) cfg($k, '')) !== '';

    /** Cuenta filas de una consulta; 0 si la tabla aún no existe. */
    $cuenta = function (string $sql) {
        try {
            $st = db()->prepare($sql);
            $st->execute([tenant_id()]);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    };

    return [
        // El nombre por omisión es el del PRODUCTO: si sigue ahí, el paciente
        // lee "MediOS" en vez del nombre de su clínica. El peor de los vacíos.
        ['clave' => 'marca',    'ok' => $lleno('marca_nombre') && marca_nombre() !== APP_NAME,
         'etiqueta' => 'Ponle el nombre de tu consultorio', 'url' => $cfgUrl],
        ['clave' => 'logo',     'ok' => $lleno('marca_logo'),
         'etiqueta' => 'Sube tu logo', 'url' => $cfgUrl],
        ['clave' => 'titular',  'ok' => $lleno('web_titular') || $lleno('marca_lema'),
         'etiqueta' => 'Escribe el titular de tu página', 'url' => $cfgUrl],
        ['clave' => 'acerca',   'ok' => $lleno('web_acerca'),
         'etiqueta' => 'Cuenta quiénes son en "Sobre nosotros"', 'url' => $cfgUrl],
        ['clave' => 'foto',     'ok' => $lleno('web_foto'),
         'etiqueta' => 'Sube la foto de portada', 'url' => $cfgUrl],
        ['clave' => 'contacto', 'ok' => $lleno('telefono') && $lleno('direccion'),
         'etiqueta' => 'Completa teléfono y dirección', 'url' => $cfgUrl],

        // Servicios, equipo y horarios NO se configuran: salen de la operación
        // diaria. Si están vacíos, la página se ve a medio hacer.
        ['clave' => 'servicios', 'ok' => $cuenta('SELECT COUNT(*) FROM servicios WHERE consultorio_id = ? AND activo = 1') > 0,
         'etiqueta' => 'Da de alta tus servicios y precios', 'url' => BASE_URL . '/servicios/index'],
        ['clave' => 'medicos',   'ok' => $cuenta("SELECT COUNT(*) FROM usuarios WHERE consultorio_id = ? AND activo = 1 AND rol = 'medico'") > 0,
         'etiqueta' => 'Registra a tus médicos', 'url' => BASE_URL . '/medicos/index'],
        // Un equipo sin caras se lee como una lista de nombres. La foto es lo
        // que convierte al médico en una persona a la que pedirle cita.
        ['clave' => 'fotos_med', 'ok' => $cuenta("SELECT COUNT(*) FROM usuarios WHERE consultorio_id = ? AND activo = 1 AND rol = 'medico' AND foto IS NOT NULL AND foto <> ''") > 0,
         'etiqueta' => 'Ponle foto a tus médicos', 'url' => BASE_URL . '/medicos/index'],
        ['clave' => 'horarios',  'ok' => $cuenta('SELECT COUNT(*) FROM medico_horarios h
                                                  JOIN usuarios u ON u.id = h.medico_id
                                                  WHERE u.consultorio_id = ?') > 0,
         'etiqueta' => 'Define el horario de atención', 'url' => BASE_URL . '/citas/horarios'],
    ];
}

/**
 * Solo lo que falta, como [clave, etiqueta, url] para pintarlo directo.
 * Lista vacía = la página está completa.
 */
function micrositio_pendientes(): array
{
    $falta = [];
    foreach (micrositio_checklist() as $p) {
        if (!$p['ok']) $falta[] = [$p['clave'], $p['etiqueta'], $p['url']];
    }
    return $falta;
}

/** Porcentaje de la página pública que ya está lleno (0-100). */
function micrositio_avance(): int
{
    $lista = micrositio_checklist();
    if (!$lista) return 100;
    $ok = count(array_filter($lista, fn($p) => $p['ok']));
    return (int) round(100 * $ok / count($lista));
}

/**
 * Huecos libres de un médico en un día.
 *
 * Un hueco se ofrece solo si: cae dentro del horario que el médico configuró
 * para ese día de la semana, no choca con un bloqueo (vacaciones, comida), no
 * choca con una cita ya agendada, y no está en el pasado. Ofrecer un hueco que
 * no existe es peor que no ofrecer nada: el paciente se presenta y no hay lugar.
 *
 * @return string[] Horas 'HH:MM' disponibles, en orden.
 */
function agenda_huecos(int $medico_id, string $fecha, int $duracion = 30): array
{
    $tid = tenant_id();
    $dia = (int) date('w', strtotime($fecha));   // 0=domingo, como medico_horarios

    // 1) Horario del médico ese día. Sin horario configurado, no atiende.
    $st = db()->prepare(
        'SELECT hora_inicio, hora_fin FROM medico_horarios
         WHERE medico_id = ? AND consultorio_id = ? AND dia_semana = ?'
    );
    $st->execute([$medico_id, $tid, $dia]);
    $franjas = $st->fetchAll();
    if (!$franjas) return [];

    // 2) Citas ya agendadas ese día (las canceladas y las faltas no ocupan).
    $st = db()->prepare(
        "SELECT hora, duracion FROM citas
         WHERE medico_id = ? AND consultorio_id = ? AND fecha = ?
           AND estado NOT IN ('cancelada','no_asistio')"
    );
    $st->execute([$medico_id, $tid, $fecha]);
    $ocupadas = $st->fetchAll();

    // 3) Bloqueos que pisan ese día (del médico o de todo el consultorio).
    $st = db()->prepare(
        'SELECT inicio, fin FROM bloqueos
         WHERE consultorio_id = ? AND (medico_id = ? OR medico_id IS NULL)
           AND DATE(inicio) <= ? AND DATE(fin) >= ?'
    );
    $st->execute([$tid, $medico_id, $fecha, $fecha]);
    $bloqueos = $st->fetchAll();

    $ahora  = time();
    $huecos = [];
    $paso   = max(5, $duracion) * 60;

    foreach ($franjas as $f) {
        $ini = strtotime($fecha . ' ' . $f['hora_inicio']);
        $cierre = strtotime($fecha . ' ' . $f['hora_fin']);

        for ($t = $ini; $t + $duracion * 60 <= $cierre; $t += $paso) {
            if ($t <= $ahora) continue;                    // nadie reserva en el pasado
            if (hueco_ocupado($t, $t + $duracion * 60, $ocupadas, $bloqueos, $fecha)) continue;
            $huecos[] = date('H:i', $t);
        }
    }

    sort($huecos);
    return array_values(array_unique($huecos));
}

/**
 * ¿El hueco [$ini, $fin) pisa una cita ya agendada o un bloqueo?
 *
 * Dos intervalos se solapan si cada uno empieza antes de que termine el otro.
 * La comparación es con < y > (no <=): una cita que TERMINA a las 10:00 no
 * estorba a un hueco que EMPIEZA a las 10:00; si no, se perdería un hueco bueno
 * en cada frontera.
 *
 * Función aparte (y pura) porque es donde se agenda a dos pacientes en la misma
 * hora si uno se equivoca: se puede probar sola.
 */
function hueco_ocupado(int $ini, int $fin, array $ocupadas, array $bloqueos, string $fecha): bool
{
    foreach ($ocupadas as $c) {
        $ci = strtotime($fecha . ' ' . $c['hora']);
        $cf = $ci + (((int) $c['duracion']) ?: 30) * 60;
        if ($ini < $cf && $fin > $ci) return true;
    }
    foreach ($bloqueos as $b) {
        $bi = strtotime($b['inicio']);
        $bf = strtotime($b['fin']);
        if ($ini < $bf && $fin > $bi) return true;
    }
    return false;
}

/** ¿El consultorio tiene abierta su página pública de reservas? */
function agenda_online_activa(): bool
{
    return modulo_activo('agenda_online') && cfg('agenda_online', '0') === '1';
}

/**
 * ¿La hora exacta ($hora "HH:MM") sigue libre para ese médico ese día?
 *
 * Se usa al CONFIRMAR la reserva (no al mostrar los huecos). A diferencia de
 * agenda_huecos(), NO rechaza por "ya pasó la hora": si el paciente tardó unos
 * minutos en llenar el formulario, el hueco que eligió no debe invalidarse por
 * eso. Solo importa que no choque con otra cita ya agendada — que es el conflicto
 * real que evita agendar a dos personas a la misma hora.
 */
function agenda_hora_disponible(int $medico_id, string $fecha, string $hora, int $duracion = 30): bool
{
    if (!preg_match('/^\d{1,2}:\d{2}$/', $hora)) return false;

    $tid = tenant_id();
    $ini = strtotime($fecha . ' ' . $hora);
    if (!$ini) return false;
    $fin = $ini + $duracion * 60;

    // 1) Debe caer dentro de una franja del horario del médico ese día.
    $dia = (int) date('w', $ini);
    $st = db()->prepare('SELECT hora_inicio, hora_fin FROM medico_horarios
                         WHERE medico_id = ? AND consultorio_id = ? AND dia_semana = ?');
    $st->execute([$medico_id, $tid, $dia]);
    $dentro = false;
    foreach ($st->fetchAll() as $f) {
        if ($ini >= strtotime($fecha . ' ' . $f['hora_inicio'])
            && $fin <= strtotime($fecha . ' ' . $f['hora_fin'])) { $dentro = true; break; }
    }
    if (!$dentro) return false;

    // 2) No debe chocar con una cita ya agendada (canceladas/faltas no cuentan).
    $st = db()->prepare(
        "SELECT hora, duracion FROM citas
         WHERE medico_id = ? AND consultorio_id = ? AND fecha = ?
           AND estado NOT IN ('cancelada','no_asistio')"
    );
    $st->execute([$medico_id, $tid, $fecha]);
    foreach ($st->fetchAll() as $c) {
        $ci = strtotime($fecha . ' ' . $c['hora']);
        $cf = $ci + (((int) $c['duracion']) ?: 30) * 60;
        if ($ini < $cf && $fin > $ci) return false;   // se encima
    }
    return true;
}

/**
 * Resuelve un consultorio por su slug para mostrar su MICROSITIO público.
 * Solo consultorios vigentes (activa o en prueba): uno suspendido o expirado no
 * debe tener una página pública en pie. Devuelve la fila o null.
 */
function consultorio_publico(string $slug): ?array
{
    $slug = preg_replace('/[^a-z0-9\-_]/i', '', $slug);
    if ($slug === '') return null;

    try {
        $st = db()->prepare(
            "SELECT * FROM consultorios WHERE slug = ? AND estado IN ('activa','trial') LIMIT 1"
        );
        $st->execute([$slug]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Horario de atención en texto, resumido a partir de medico_horarios.
 * Agrupa los días que comparten el mismo horario ("Lun a Vie: 9:00–14:00,
 * 16:00–19:00") porque nadie quiere leer siete renglones idénticos. Toma la
 * UNIÓN de las franjas de todos los médicos: es el horario en que el consultorio
 * abre, no el de una persona.
 */
function horario_atencion_texto(int $consultorio_id, ?int $medico_id = null): array
{
    try {
        // Con $medico_id se devuelve el calendario de ESE médico (cada uno tiene
        // el suyo). Sin él, la unión de todos (el horario general del consultorio).
        $sql = 'SELECT DISTINCT dia_semana, hora_inicio, hora_fin FROM medico_horarios
                WHERE consultorio_id = ?';
        $params = [$consultorio_id];
        if ($medico_id) { $sql .= ' AND medico_id = ?'; $params[] = $medico_id; }
        $sql .= ' ORDER BY dia_semana, hora_inicio';
        $st = db()->prepare($sql);
        $st->execute($params);
        $filas = $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    if (!$filas) return [];

    $hm = fn($h) => date('G:i', strtotime($h));   // "9:00", "16:00"
    // Firma de cada día = sus franjas concatenadas, para saber cuáles son iguales.
    $porDia = [];
    foreach ($filas as $f) {
        $porDia[(int) $f['dia_semana']][] = $hm($f['hora_inicio']) . '–' . $hm($f['hora_fin']);
    }

    $dias = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
    $orden = [1, 2, 3, 4, 5, 6, 0];   // arranca en lunes, domingo al final
    $out = [];
    $grupo = null;
    foreach ($orden as $d) {
        if (!isset($porDia[$d])) { if ($grupo) { $out[] = $grupo; $grupo = null; } continue; }
        $franjas = implode(', ', $porDia[$d]);
        if ($grupo && $grupo['franjas'] === $franjas) {
            $grupo['fin'] = $dias[$d];   // extiende el rango de días
        } else {
            if ($grupo) $out[] = $grupo;
            $grupo = ['ini' => $dias[$d], 'fin' => $dias[$d], 'franjas' => $franjas];
        }
    }
    if ($grupo) $out[] = $grupo;

    return array_map(function ($g) {
        $dias = $g['ini'] === $g['fin'] ? $g['ini'] : $g['ini'] . ' a ' . $g['fin'];
        return ['dias' => $dias, 'horas' => $g['franjas']];
    }, $out);
}

/* --------------------------------------------------------------------
 *  Documentos clínicos (constancias, incapacidades, resúmenes)
 * ------------------------------------------------------------------ */

/** Siguiente folio de documento del consultorio, por año: DOC-2026-0007. */
function documento_siguiente_folio(): string
{
    $prefijo = 'DOC-' . date('Y') . '-';
    $desde   = strlen($prefijo) + 1;
    $st = db()->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(folio, $desde) AS UNSIGNED)), 0)
         FROM documentos WHERE consultorio_id = ? AND folio LIKE ?"
    );
    $st->execute([tenant_id(), $prefijo . '%']);
    $n = (int) $st->fetchColumn() + 1;
    return $prefijo . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/** Marcadores disponibles en una plantilla: clave => para qué sirve. */
function documento_marcadores(): array
{
    return [
        '{paciente}'    => 'Nombre completo del paciente',
        '{edad}'        => 'Edad del paciente',
        '{sexo}'        => 'Sexo (masculino / femenino)',
        '{fecha}'       => 'Fecha de hoy, en letra',
        '{diagnostico}' => 'Diagnóstico de su última consulta',
        '{medico}'      => 'Nombre del médico que firma',
        '{especialidad}'=> 'Especialidad del médico',
        '{consultorio}' => 'Nombre del consultorio',
        '{dias}'        => 'Días de reposo (se pregunta al generar)',
    ];
}

/**
 * Resuelve los marcadores de una plantilla con los datos que el sistema YA
 * tiene. El médico corrige después lo que quiera: esto solo le ahorra teclear
 * lo que ya está capturado.
 */
function documento_resolver(string $cuerpo, array $paciente, ?array $medico = null,
                            ?string $diagnostico = null, array $extra = []): string
{
    $sexo = ['M' => 'masculino', 'F' => 'femenino'][$paciente['sexo'] ?? ''] ?? '';

    $mapa = [
        '{paciente}'     => trim(($paciente['nombre'] ?? '') . ' ' . ($paciente['apellidos'] ?? '')),
        '{edad}'         => str_replace(' years', ' años', edad($paciente['fecha_nacimiento'] ?? null)),  // el documento está en español
        '{sexo}'         => $sexo,
        '{fecha}'        => fecha_larga(),
        '{diagnostico}'  => $diagnostico ?: '—',
        '{medico}'       => $medico['nombre'] ?? '',
        '{especialidad}' => $medico['especialidad'] ?? '',
        '{consultorio}'  => marca_nombre(),
    ];
    foreach ($extra as $k => $v) { $mapa['{' . $k . '}'] = (string) $v; }

    return strtr($cuerpo, $mapa);
}

/** Fecha de hoy en letra: "13 de julio de 2026" (así se escribe en un oficio). */
function fecha_larga(?string $f = null): string
{
    $t = $f ? strtotime($f) : time();
    $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
              'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return (int) date('j', $t) . ' de ' . $meses[(int) date('n', $t)] . ' de ' . date('Y', $t);
}

/**
 * Plantillas de arranque: los cuatro papeles que un consultorio extiende todas
 * las semanas. Se cargan con un botón y se editan como cualquier plantilla.
 */
function documento_plantillas_comunes(): array
{
    return [
        ['Constancia de buena salud',
         "A QUIEN CORRESPONDA:\n\n" .
         "Por medio de la presente hago constar que {paciente}, de {edad}, " .
         "fue valorado(a) clínicamente en este consultorio el día de hoy, encontrándose " .
         "en buen estado de salud general, sin datos de enfermedad infectocontagiosa " .
         "activa ni impedimento aparente para realizar sus actividades habituales.\n\n" .
         "Se extiende la presente a petición del interesado(a) para los fines legales " .
         "que a este convengan, en {consultorio}, a {fecha}.\n"],

        ['Justificante / incapacidad',
         "A QUIEN CORRESPONDA:\n\n" .
         "Hago constar que {paciente}, de {edad}, acudió a consulta médica " .
         "el día de hoy con diagnóstico de {diagnostico}, por lo cual se indica " .
         "reposo domiciliario por {dias} días a partir de esta fecha.\n\n" .
         "Se extiende la presente para los fines que al interesado(a) convengan, " .
         "en {consultorio}, a {fecha}.\n"],

        ['Referencia a especialista',
         "ESTIMADO(A) COLEGA:\n\n" .
         "Le envío a {paciente}, de {edad}, con diagnóstico de {diagnostico}, " .
         "para su valoración y manejo especializado.\n\n" .
         "Resumen del caso:\n\n\n" .
         "Agradezco de antemano su atención y quedo a sus órdenes para cualquier " .
         "información adicional.\n\n" .
         "Atentamente,\n{medico} · {especialidad}\n{consultorio}, a {fecha}.\n"],

        ['Resumen clínico',
         "RESUMEN CLÍNICO\n\n" .
         "Paciente: {paciente}\nEdad: {edad}\nFecha: {fecha}\n\n" .
         "Antecedentes de importancia:\n\n\n" .
         "Padecimiento actual:\n\n\n" .
         "Exploración física:\n\n\n" .
         "Diagnóstico: {diagnostico}\n\n" .
         "Plan de tratamiento:\n\n\n" .
         "Atentamente,\n{medico} · {especialidad}\n"],
    ];
}

/**
 * Resumen clínico del paciente: lo que un médico necesita saber ANTES de
 * entrar, sin leerse el expediente completo. Todo sale de datos que ya están
 * capturados; no hay nada que adivinar aquí.
 *
 * Lo primero son las alergias, y a propósito: es el dato que, si se pasa por
 * alto, hace daño de verdad.
 */
function paciente_resumen(int $paciente_id, array $p): array
{
    $tid = tenant_id();

    $q = db()->prepare(
        "SELECT COUNT(*) AS consultas,
                MAX(fecha) AS ultima
         FROM consultas WHERE paciente_id = ? AND consultorio_id = ?"
    );
    $q->execute([$paciente_id, $tid]);
    $c = $q->fetch() ?: [];

    // Próxima cita agendada (la que el paciente pregunta al llegar).
    $q = db()->prepare(
        "SELECT fecha, hora FROM citas
         WHERE paciente_id = ? AND consultorio_id = ? AND fecha >= CURDATE()
           AND estado IN ('programada','confirmada')
         ORDER BY fecha, hora LIMIT 1"
    );
    $q->execute([$paciente_id, $tid]);
    $prox = $q->fetch() ?: null;

    // Diagnósticos que más se repiten: el padecimiento crónico sale solo.
    $q = db()->prepare(
        "SELECT diagnostico, COUNT(*) n FROM consultas
         WHERE paciente_id = ? AND consultorio_id = ? AND diagnostico IS NOT NULL AND diagnostico <> ''
         GROUP BY diagnostico ORDER BY n DESC, MAX(fecha) DESC LIMIT 3"
    );
    $q->execute([$paciente_id, $tid]);
    $dx = $q->fetchAll();

    // Últimos signos vitales capturados (peso, estatura, presión).
    $q = db()->prepare(
        "SELECT peso, estatura, presion, temperatura, fecha FROM consultas
         WHERE paciente_id = ? AND consultorio_id = ?
           AND (peso IS NOT NULL OR presion IS NOT NULL)
         ORDER BY fecha DESC LIMIT 1"
    );
    $q->execute([$paciente_id, $tid]);
    $vitales = $q->fetch() ?: null;

    return [
        'alergias'     => trim((string) ($p['alergias'] ?? '')),
        'antecedentes' => trim((string) ($p['antecedentes'] ?? '')),
        'consultas'    => (int) ($c['consultas'] ?? 0),
        'ultima'       => $c['ultima'] ?? null,
        'proxima'      => $prox,
        'diagnosticos' => $dx,
        'vitales'      => $vitales,
        'imc'          => $vitales ? imc($vitales['peso'] ?? 0, $vitales['estatura'] ?? 0) : null,
    ];
}

/* --------------------------------------------------------------------
 *  Óptica (graduaciones, micas y órdenes de trabajo)
 * ------------------------------------------------------------------ */

/**
 * Formatea una dioptría como la escribe un optometrista: SIEMPRE con signo y
 * dos decimales (-0.75, +1.25, 0.00). El signo importa: +2.00 y -2.00 son
 * graduaciones opuestas, y un "2.00" a secas es ambiguo en una receta.
 */
function fmt_dioptria($v): string
{
    if ($v === null || $v === '') return '—';
    return sprintf('%+.2f', (float) $v);
}

/** Eje del cilindro: 0 a 180 grados, como "85°". */
function fmt_eje($v): string
{
    return ($v === null || $v === '') ? '—' : ((int) $v) . '°';
}

/** Tipos de lente que se pueden recetar. */
function optica_tipos_lente(): array
{
    return [
        'monofocal'   => 'Monofocal',
        'bifocal'     => 'Bifocal',
        'progresivo'  => 'Progresivo',
        'ocupacional' => 'Ocupacional',
    ];
}

/** Estados de una orden de trabajo: clave => [etiqueta, color de badge]. */
function optica_estados(): array
{
    return [
        'pedido'         => ['Pedido',          'secondary'],
        'en_laboratorio' => ['En laboratorio',  'info'],
        'recibido'       => ['Recibido',        'primary'],
        'entregado'      => ['Entregado',       'success'],
        'cancelado'      => ['Cancelado',       'dark'],
    ];
}

function optica_estado_label(string $estado): string
{
    return t(optica_estados()[$estado][0] ?? $estado);
}

function optica_estado_badge(string $estado): string
{
    return optica_estados()[$estado][1] ?? 'secondary';
}

/**
 * Un trabajo va tarde si ya pasó la fecha que se le prometió al cliente y
 * todavía no se entrega. Es LA métrica del mostrador: el cliente que viene por
 * sus lentes y no están es el que no vuelve.
 */
function optica_trabajo_atrasado(array $t): bool
{
    if (in_array($t['estado'], ['entregado', 'cancelado'], true)) return false;
    return !empty($t['fecha_promesa']) && $t['fecha_promesa'] < date('Y-m-d');
}

/** Siguiente folio de orden de trabajo del consultorio, por año: OPT-2026-0007. */
function optica_siguiente_folio(): string
{
    $prefijo = 'OPT-' . date('Y') . '-';
    $desde   = strlen($prefijo) + 1;
    $st = db()->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(folio, $desde) AS UNSIGNED)), 0)
         FROM optica_trabajos WHERE consultorio_id = ? AND folio LIKE ?"
    );
    $st->execute([tenant_id(), $prefijo . '%']);
    $n = (int) $st->fetchColumn() + 1;
    return $prefijo . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/**
 * Resumen de una graduación en una línea, como se dicta al laboratorio:
 *   OD -1.25 -0.50 x 90°  ·  OI -1.00 -0.75 x 85°  ·  ADD +2.00  ·  DIP 62
 */
function optica_graduacion_resumen(array $g): string
{
    $ojo = function (string $p) use ($g): string {
        $s = fmt_dioptria($g[$p . '_esfera'] ?? null);
        $c = $g[$p . '_cilindro'] ?? null;
        $txt = $s;
        if ($c !== null && $c !== '') {
            $txt .= ' ' . fmt_dioptria($c) . ' x ' . fmt_eje($g[$p . '_eje'] ?? null);
        }
        return $txt;
    };

    $partes = ['OD ' . $ojo('od'), 'OI ' . $ojo('oi')];

    $add = $g['od_adicion'] ?? $g['oi_adicion'] ?? null;
    if ($add !== null && $add !== '') $partes[] = 'ADD ' . fmt_dioptria($add);
    if (!empty($g['dip']))            $partes[] = 'DIP ' . rtrim(rtrim((string) $g['dip'], '0'), '.');

    return implode(' · ', $partes);
}

/**
 * Micas del catálogo que cubren una graduación.
 *
 * El precio de una mica NO es fijo: depende del rango de graduación (tallar un
 * -6.00 cuesta más que un -1.00). Aquí se filtra el catálogo por la esfera más
 * fuerte de los dos ojos y por el cilindro más alto, para no ofrecerle al
 * vendedor una mica que no se puede fabricar con esa receta.
 */
function optica_micas_para(array $g, ?string $tipo_lente = null): array
{
    // La esfera "que manda" es la de mayor valor absoluto entre ambos ojos.
    $esferas = array_filter([$g['od_esfera'] ?? null, $g['oi_esfera'] ?? null],
                            fn($v) => $v !== null && $v !== '');
    $cils    = array_filter([$g['od_cilindro'] ?? null, $g['oi_cilindro'] ?? null],
                            fn($v) => $v !== null && $v !== '');

    $esfera = 0.0;
    foreach ($esferas as $v) { if (abs((float) $v) > abs($esfera)) $esfera = (float) $v; }
    $cil = 0.0;
    foreach ($cils as $v) { if (abs((float) $v) > abs($cil)) $cil = (float) $v; }

    $sql = 'SELECT * FROM optica_micas
            WHERE consultorio_id = ? AND activo = 1
              AND (esfera_min   IS NULL OR ? >= esfera_min)
              AND (esfera_max   IS NULL OR ? <= esfera_max)
              AND (cilindro_max IS NULL OR ? <= cilindro_max)';
    $params = [tenant_id(), $esfera, $esfera, abs($cil)];

    $tipo = $tipo_lente ?: ($g['tipo_lente'] ?? null);
    if ($tipo && isset(optica_tipos_lente()[$tipo])) {
        $sql .= ' AND tipo_lente = ?';
        $params[] = $tipo;
    }
    $sql .= ' ORDER BY precio';

    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/**
 * Micas de arranque, para que el catálogo no nazca vacío. Precios en 0 a
 * propósito: los pone la óptica según lo que le cobre su laboratorio.
 * [nombre, tipo, material, tratamientos, esfera_min, esfera_max, cil_max, días]
 */
function optica_micas_comunes(): array
{
    return [
        ['Monofocal CR-39',                    'monofocal',  'CR-39',            null,                        -4,  4, 2, 2],
        ['Monofocal CR-39 antirreflejante',    'monofocal',  'CR-39',            'Antirreflejante',           -4,  4, 2, 3],
        ['Monofocal policarbonato AR',         'monofocal',  'Policarbonato',    'Antirreflejante',           -8,  6, 4, 3],
        ['Monofocal alto índice 1.67 AR',      'monofocal',  'Alto índice 1.67', 'Antirreflejante',          -12,  8, 6, 5],
        ['Monofocal fotocromático AR',         'monofocal',  'Policarbonato',    'Fotocromático, AR',         -8,  6, 4, 5],
        ['Monofocal filtro azul AR',           'monofocal',  'CR-39',            'Filtro azul, AR',           -6,  6, 4, 4],
        ['Bifocal flat-top CR-39',             'bifocal',    'CR-39',            null,                        -6,  6, 4, 4],
        ['Progresivo estándar CR-39 AR',       'progresivo', 'CR-39',            'Antirreflejante',           -6,  6, 4, 5],
        ['Progresivo digital policarbonato AR','progresivo', 'Policarbonato',    'Antirreflejante',           -8,  6, 4, 7],
        ['Progresivo premium alto índice AR',  'progresivo', 'Alto índice 1.67', 'Antirreflejante, filtro azul', -12, 8, 6, 10],
        ['Ocupacional (oficina) AR',           'ocupacional','CR-39',            'Antirreflejante',           -6,  6, 4, 6],
    ];
}

/* --------------------------------------------------------------------
 *  Laboratorio (órdenes de estudio y resultados)
 * ------------------------------------------------------------------ */

/** Estados de una orden de laboratorio: clave => [etiqueta, color de badge]. */
function lab_estados(): array
{
    return [
        'solicitada' => ['Solicitada',  'secondary'],
        'en_proceso' => ['En proceso',  'info'],
        'lista'      => ['Lista',       'primary'],
        'entregada'  => ['Entregada',   'success'],
        'cancelada'  => ['Cancelada',   'dark'],
    ];
}

function lab_estado_label(string $estado): string
{
    return t(lab_estados()[$estado][0] ?? $estado);
}

function lab_estado_badge(string $estado): string
{
    return lab_estados()[$estado][1] ?? 'secondary';
}

/** Siguiente folio de orden de laboratorio del consultorio, por año: LAB-2026-0007. */
function lab_siguiente_folio(): string
{
    $prefijo = 'LAB-' . date('Y') . '-';
    $desde   = strlen($prefijo) + 1;
    $st = db()->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(folio, $desde) AS UNSIGNED)), 0)
         FROM lab_ordenes WHERE consultorio_id = ? AND folio LIKE ?"
    );
    $st->execute([tenant_id(), $prefijo . '%']);
    $n = (int) $st->fetchColumn() + 1;
    return $prefijo . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/**
 * Estudios de laboratorio de arranque, para que el catálogo no nazca vacío.
 * El consultorio los carga con un botón y luego ajusta precios a su realidad:
 * los de aquí van en 0 a propósito, para que nadie cobre un precio inventado.
 */
function lab_estudios_comunes(): array
{
    return [
        ['Biometría hemática completa', 'Sangre', 'Sangre venosa', 'Ayuno de 8 h',  '', ''],
        ['Química sanguínea (6 elementos)', 'Sangre', 'Sangre venosa', 'Ayuno de 8 h', '', ''],
        ['Glucosa en ayuno',            'Sangre', 'Sangre venosa', 'Ayuno de 8 h',  'mg/dL', '70 - 100'],
        ['Hemoglobina glucosilada (HbA1c)', 'Sangre', 'Sangre venosa', '',           '%',     '< 5.7'],
        ['Perfil de lípidos',           'Sangre', 'Sangre venosa', 'Ayuno de 12 h', '', ''],
        ['Colesterol total',            'Sangre', 'Sangre venosa', 'Ayuno de 12 h', 'mg/dL', '< 200'],
        ['Triglicéridos',               'Sangre', 'Sangre venosa', 'Ayuno de 12 h', 'mg/dL', '< 150'],
        ['Ácido úrico',                 'Sangre', 'Sangre venosa', 'Ayuno de 8 h',  'mg/dL', '3.4 - 7.0'],
        ['Creatinina',                  'Sangre', 'Sangre venosa', '',              'mg/dL', '0.6 - 1.2'],
        ['Urea / BUN',                  'Sangre', 'Sangre venosa', '',              'mg/dL', '7 - 20'],
        ['Pruebas de función hepática', 'Sangre', 'Sangre venosa', 'Ayuno de 8 h',  '', ''],
        ['Perfil tiroideo (TSH, T3, T4)', 'Sangre', 'Sangre venosa', '',            '', ''],
        ['Examen general de orina',     'Orina',  'Orina',         'Primera micción del día', '', ''],
        ['Coprológico',                 'Heces',  'Heces',         '',              '', ''],
        ['Prueba de embarazo (BhCG)',   'Sangre', 'Sangre venosa', '',              '', ''],
        ['Radiografía de tórax',        'Imagen', '—',             '',              '', ''],
        ['Ultrasonido abdominal',       'Imagen', '—',             'Ayuno de 6 h',  '', ''],
        ['Electrocardiograma',          'Imagen', '—',             '',              '', ''],
    ];
}

/* --------------------------------------------------------------------
 *  Ultrasonido / Imagenología (estudios e informes)
 * ------------------------------------------------------------------ */

/** Estados de un estudio de imagen: clave => [etiqueta, color de badge]. */
function usg_estados(): array
{
    return [
        'programado' => ['Programado', 'secondary'],
        'realizado'  => ['Realizado',  'info'],
        'informado'  => ['Informado',  'primary'],
        'entregado'  => ['Entregado',  'success'],
        'cancelado'  => ['Cancelado',  'dark'],
    ];
}

function usg_estado_label(string $estado): string
{
    return t(usg_estados()[$estado][0] ?? $estado);
}

function usg_estado_badge(string $estado): string
{
    return usg_estados()[$estado][1] ?? 'secondary';
}

/** Siguiente folio de estudio de imagen del consultorio, por año: USG-2026-0007. */
function usg_siguiente_folio(): string
{
    $prefijo = 'USG-' . date('Y') . '-';
    $desde   = strlen($prefijo) + 1;
    $st = db()->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(folio, $desde) AS UNSIGNED)), 0)
         FROM img_estudios WHERE consultorio_id = ? AND folio LIKE ?"
    );
    $st->execute([tenant_id(), $prefijo . '%']);
    $n = (int) $st->fetchColumn() + 1;
    return $prefijo . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/** Tipos de renglón de un protocolo: clave => etiqueta para el editor. */
function usg_tipos_campo(): array
{
    return [
        'texto'  => 'Texto corto',
        'area'   => 'Texto largo',
        'numero' => 'Medición',
        'opcion' => 'Lista de opciones',
    ];
}

/**
 * Normaliza el JSON de `img_plantillas.campos` a una lista de renglones con
 * todas sus claves presentes. Una plantilla editada a mano puede traer campos
 * incompletos o JSON roto: aquí se saneia una sola vez y el resto del módulo
 * ya asume la forma completa.
 */
function usg_campos(?string $json): array
{
    $datos = json_decode((string) $json, true);
    if (!is_array($datos)) return [];

    $tipos  = usg_tipos_campo();
    $campos = [];
    foreach ($datos as $i => $c) {
        if (!is_array($c)) continue;
        $etiqueta = trim((string) ($c['etiqueta'] ?? ''));
        if ($etiqueta === '') continue;
        $tipo = (string) ($c['tipo'] ?? 'texto');
        $campos[] = [
            'clave'      => mb_substr(trim((string) ($c['clave'] ?? '')) ?: ('c' . $i), 0, 60),
            'etiqueta'   => mb_substr($etiqueta, 0, 120),
            'tipo'       => isset($tipos[$tipo]) ? $tipo : 'texto',
            'unidad'     => mb_substr(trim((string) ($c['unidad'] ?? '')), 0, 30),
            'referencia' => mb_substr(trim((string) ($c['referencia'] ?? '')), 0, 60),
            'opciones'   => mb_substr(trim((string) ($c['opciones'] ?? '')), 0, 255),
        ];
    }
    return $campos;
}

/**
 * Protocolos de ultrasonido de arranque, para que el catálogo no nazca vacío.
 * Cada uno lista lo que se mide y lo que se describe en esa región; el
 * consultorio los carga con un botón y luego los ajusta a su forma de reportar.
 * Los precios van en 0 a propósito: nadie debe cobrar un precio inventado.
 *
 * Formato de cada renglón: [clave, etiqueta, tipo, unidad, referencia, opciones]
 * y los valores de referencia son los de adulto normal, como recordatorio para
 * quien reporta, NO como un criterio que el sistema valide por su cuenta.
 */
function usg_protocolos(): array
{
    $normal = 'Normal|Anormal|No valorable';

    return [
        'abdominal' => [
            'nombre'      => 'Ultrasonido abdominal completo',
            'preparacion' => 'Ayuno de 6 a 8 h. Evitar bebidas gaseosas el día previo.',
            'tecnica'     => 'Estudio en tiempo real, escala de grises, transductor convexo de 3.5 MHz, '
                           . 'cortes longitudinales, transversales y oblicuos.',
            'campos'      => [
                ['higado_long',   'Hígado (lóbulo derecho)',       'numero', 'mm', '< 155',    ''],
                ['higado_eco',    'Ecogenicidad hepática',         'opcion', '',   '',         'Normal|Aumentada (esteatosis)|Heterogénea'],
                ['via_biliar',    'Vía biliar intrahepática',      'opcion', '',   '',         'No dilatada|Dilatada'],
                ['coledoco',      'Colédoco',                      'numero', 'mm', '< 6',      ''],
                ['vesicula',      'Vesícula biliar',               'area',   '',   '',         ''],
                ['pared_vesicula','Pared vesicular',               'numero', 'mm', '< 3',      ''],
                ['pancreas',      'Páncreas',                      'area',   '',   '',         ''],
                ['bazo',          'Bazo (eje mayor)',              'numero', 'mm', '< 120',    ''],
                ['rinon_der',     'Riñón derecho',                 'area',   '',   '',         ''],
                ['rinon_izq',     'Riñón izquierdo',               'area',   '',   '',         ''],
                ['aorta',         'Aorta abdominal',               'numero', 'mm', '< 30',     ''],
                ['liquido_libre', 'Líquido libre en cavidad',      'opcion', '',   '',         'Ausente|Presente'],
            ],
        ],

        'higado_vias' => [
            'nombre'      => 'Ultrasonido de hígado y vías biliares',
            'preparacion' => 'Ayuno de 8 h.',
            'tecnica'     => 'Transductor convexo de 3.5 MHz, cortes subcostales e intercostales, '
                           . 'en inspiración sostenida.',
            'campos'      => [
                ['higado_long',   'Hígado (lóbulo derecho)',       'numero', 'mm', '< 155',    ''],
                ['higado_eco',    'Ecogenicidad hepática',         'opcion', '',   '',         'Normal|Grado I|Grado II|Grado III'],
                ['contornos',     'Contornos hepáticos',           'opcion', '',   '',         'Regulares|Irregulares'],
                ['lesiones',      'Lesiones focales',              'area',   '',   '',         ''],
                ['vesicula',      'Vesícula biliar',               'area',   '',   '',         ''],
                ['litos',         'Litos vesiculares',             'opcion', '',   '',         'Ausentes|Único|Múltiples'],
                ['pared_vesicula','Pared vesicular',               'numero', 'mm', '< 3',      ''],
                ['coledoco',      'Colédoco',                      'numero', 'mm', '< 6',      ''],
                ['porta',         'Vena porta',                    'numero', 'mm', '< 13',     ''],
                ['murphy',        'Murphy ecográfico',             'opcion', '',   '',         'Negativo|Positivo'],
            ],
        ],

        'renal' => [
            'nombre'      => 'Ultrasonido renal y de vías urinarias',
            'preparacion' => 'Vejiga llena: tomar 1 L de agua una hora antes y no orinar.',
            'tecnica'     => 'Transductor convexo de 3.5 MHz, decúbito supino y decúbito lateral, '
                           . 'con medición de residuo posmiccional.',
            'campos'      => [
                ['rd_long',       'Riñón derecho (eje mayor)',     'numero', 'mm', '90 - 120', ''],
                ['rd_cortical',   'Cortical derecha',              'numero', 'mm', '> 10',     ''],
                ['rd_desc',       'Riñón derecho: descripción',    'area',   '',   '',         ''],
                ['ri_long',       'Riñón izquierdo (eje mayor)',   'numero', 'mm', '90 - 120', ''],
                ['ri_cortical',   'Cortical izquierda',            'numero', 'mm', '> 10',     ''],
                ['ri_desc',       'Riñón izquierdo: descripción',  'area',   '',   '',         ''],
                ['litiasis',      'Litiasis',                      'area',   '',   '',         ''],
                ['ectasia',       'Ectasia pielocalicial',         'opcion', '',   '',         'Ausente|Grado I|Grado II|Grado III|Grado IV'],
                ['vejiga',        'Vejiga',                        'area',   '',   '',         ''],
                ['residuo',       'Residuo posmiccional',          'numero', 'ml', '< 50',     ''],
                ['prostata_vol',  'Próstata (volumen)',            'numero', 'ml', '< 30',     ''],
            ],
        ],

        'pelvico' => [
            'nombre'      => 'Ultrasonido pélvico ginecológico',
            'preparacion' => 'Vía abdominal: vejiga llena. Vía endovaginal: vejiga vacía.',
            'tecnica'     => 'Transductor convexo de 3.5 MHz por vía abdominal y endocavitario de '
                           . '7.5 MHz por vía endovaginal, cortes longitudinales y transversales.',
            'campos'      => [
                ['via',           'Vía de abordaje',               'opcion', '',   '',         'Abdominal|Endovaginal|Ambas'],
                ['utero_long',    'Útero: longitud',               'numero', 'mm', '70 - 90',  ''],
                ['utero_ap',      'Útero: anteroposterior',        'numero', 'mm', '30 - 50',  ''],
                ['utero_trans',   'Útero: transverso',             'numero', 'mm', '40 - 60',  ''],
                ['posicion',      'Posición uterina',              'opcion', '',   '',         'Anteverso|Retroverso|Medio'],
                ['miometrio',     'Miometrio',                     'area',   '',   '',         ''],
                ['endometrio',    'Endometrio (grosor)',           'numero', 'mm', '',         ''],
                ['endo_desc',     'Endometrio: descripción',       'texto',  '',   '',         ''],
                ['ovario_der',    'Ovario derecho',                'area',   '',   '',         ''],
                ['ovario_izq',    'Ovario izquierdo',              'area',   '',   '',         ''],
                ['fondo_saco',    'Fondo de saco de Douglas',      'opcion', '',   '',         'Libre|Con líquido'],
                ['diu',           'DIU',                           'opcion', '',   '',         'No aplica|Bien posicionado|Descendido'],
            ],
        ],

        'obstetrico_1t' => [
            'nombre'      => 'Ultrasonido obstétrico de primer trimestre',
            'preparacion' => 'Vía abdominal: vejiga llena. Vía endovaginal: sin preparación.',
            'tecnica'     => 'Transductor endocavitario de 7.5 MHz y/o convexo de 3.5 MHz, '
                           . 'biometría embrionaria y evaluación de anexos.',
            'campos'      => [
                ['fum',           'FUM referida',                  'texto',  '',   '',         ''],
                ['sdg_fum',       'SDG por FUM',                   'numero', 'sem','',         ''],
                ['saco',          'Saco gestacional (diámetro)',   'numero', 'mm', '',         ''],
                ['saco_impl',     'Implantación',                  'opcion', '',   '',         'Intrauterina normoinserta|Baja|Ectópica|No visible'],
                ['vitelino',      'Saco vitelino',                 'opcion', '',   '',         'Presente|Ausente'],
                ['lcc',           'Longitud craneocaudal (LCC)',   'numero', 'mm', '',         ''],
                ['sdg_usg',       'SDG por USG',                   'numero', 'sem','',         ''],
                ['fcf',           'Frecuencia cardiaca fetal',     'numero', 'lpm','120 - 180',''],
                ['tn',            'Translucencia nucal',           'numero', 'mm', '< 3',      ''],
                ['numero_fetos',  'Número de fetos',               'texto',  '',   '',         ''],
                ['fpp',           'FPP por USG',                   'texto',  '',   '',         ''],
                ['anexos',        'Anexos y hematomas',            'area',   '',   '',         ''],
            ],
        ],

        'obstetrico' => [
            'nombre'      => 'Ultrasonido obstétrico (2.º y 3.er trimestre)',
            'preparacion' => 'No requiere preparación.',
            'tecnica'     => 'Transductor convexo de 3.5 MHz, biometría fetal, valoración de placenta, '
                           . 'líquido amniótico y bienestar fetal.',
            'campos'      => [
                ['fum',           'FUM referida',                  'texto',  '',   '',         ''],
                ['sdg_fum',       'SDG por FUM',                   'numero', 'sem','',         ''],
                ['situacion',     'Situación',                     'opcion', '',   '',         'Longitudinal|Transversa|Oblicua'],
                ['presentacion',  'Presentación',                  'opcion', '',   '',         'Cefálica|Pélvica|Variable'],
                ['dorso',         'Dorso',                         'opcion', '',   '',         'Izquierdo|Derecho|Anterior|Posterior'],
                ['fcf',           'Frecuencia cardiaca fetal',     'numero', 'lpm','110 - 160',''],
                ['dbp',           'Diámetro biparietal (DBP)',     'numero', 'mm', '',         ''],
                ['cc',            'Circunferencia cefálica (CC)',  'numero', 'mm', '',         ''],
                ['ca',            'Circunferencia abdominal (CA)', 'numero', 'mm', '',         ''],
                ['lf',            'Longitud femoral (LF)',         'numero', 'mm', '',         ''],
                ['sdg_usg',       'SDG por USG',                   'numero', 'sem','',         ''],
                ['pfe',           'Peso fetal estimado',           'numero', 'g',  '',         ''],
                ['percentil',     'Percentil de peso',             'texto',  '',   '',         ''],
                ['placenta_loc',  'Localización placentaria',      'opcion', '',   '',         'Fúndica|Anterior|Posterior|Lateral|Previa'],
                ['placenta_grado','Grado placentario',             'opcion', '',   '',         'Grado 0|Grado I|Grado II|Grado III'],
                ['ila',           'Índice de líquido amniótico',   'numero', 'cm', '8 - 24',   ''],
                ['bolsillo',      'Bolsillo mayor',                'numero', 'cm', '2 - 8',    ''],
                ['cordon',        'Cordón umbilical',              'texto',  '',   '',         ''],
                ['movimientos',   'Movimientos fetales',           'opcion', '',   '',         'Presentes|Ausentes'],
                ['anatomia',      'Anatomía fetal',                'area',   '',   '',         ''],
                ['fpp',           'FPP por USG',                   'texto',  '',   '',         ''],
            ],
        ],

        'tiroides' => [
            'nombre'      => 'Ultrasonido de tiroides',
            'preparacion' => 'No requiere preparación.',
            'tecnica'     => 'Transductor lineal de alta frecuencia (7.5 - 12 MHz), cortes '
                           . 'longitudinales y transversales, con Doppler color.',
            'campos'      => [
                ['ld_dim',        'Lóbulo derecho (L x AP x T)',   'texto',  'mm', '',         ''],
                ['ld_desc',       'Lóbulo derecho: ecoestructura', 'opcion', '',   '',         'Homogénea|Heterogénea'],
                ['li_dim',        'Lóbulo izquierdo (L x AP x T)', 'texto',  'mm', '',         ''],
                ['li_desc',       'Lóbulo izquierdo: ecoestructura','opcion','',   '',         'Homogénea|Heterogénea'],
                ['istmo',         'Istmo',                         'numero', 'mm', '< 4',      ''],
                ['nodulos',       'Nódulos (número, tamaño, sitio)','area',  '',   '',         ''],
                ['tirads',        'TI-RADS del nódulo dominante',  'opcion', '',   '',         'No aplica|TR1|TR2|TR3|TR4|TR5'],
                ['vascularidad',  'Vascularidad al Doppler',       'opcion', '',   '',         'Normal|Aumentada|Disminuida'],
                ['ganglios',      'Ganglios cervicales',           'area',   '',   '',         ''],
            ],
        ],

        'mama' => [
            'nombre'      => 'Ultrasonido de mama',
            'preparacion' => 'Acudir sin desodorante, talco ni crema en la zona.',
            'tecnica'     => 'Transductor lineal de alta frecuencia (7.5 - 12 MHz), barrido radial y '
                           . 'antirradial de los cuatro cuadrantes y regiones axilares.',
            'campos'      => [
                ['patron',        'Patrón mamario',                'opcion', '',   '',         'Graso|Fibroglandular|Denso'],
                ['md_desc',       'Mama derecha',                  'area',   '',   '',         ''],
                ['md_lesion',     'Mama derecha: lesión dominante','texto',  '',   '',         ''],
                ['mi_desc',       'Mama izquierda',                'area',   '',   '',         ''],
                ['mi_lesion',     'Mama izquierda: lesión dominante','texto','',   '',         ''],
                ['axila_der',     'Región axilar derecha',         'texto',  '',   '',         ''],
                ['axila_izq',     'Región axilar izquierda',       'texto',  '',   '',         ''],
                ['birads',        'BI-RADS',                       'opcion', '',   '',         'BI-RADS 1|BI-RADS 2|BI-RADS 3|BI-RADS 4A|BI-RADS 4B|BI-RADS 4C|BI-RADS 5|BI-RADS 6'],
            ],
        ],

        'testicular' => [
            'nombre'      => 'Ultrasonido testicular / escrotal',
            'preparacion' => 'No requiere preparación.',
            'tecnica'     => 'Transductor lineal de alta frecuencia (7.5 - 12 MHz), estudio bilateral '
                           . 'comparativo con Doppler color.',
            'campos'      => [
                ['td_dim',        'Testículo derecho (L x AP x T)','texto',  'mm', '',         ''],
                ['td_desc',       'Testículo derecho: ecoestructura','opcion','',  '',         $normal],
                ['ti_dim',        'Testículo izquierdo (L x AP x T)','texto','mm', '',         ''],
                ['ti_desc',       'Testículo izquierdo: ecoestructura','opcion','','',         $normal],
                ['epididimos',    'Epidídimos',                    'area',   '',   '',         ''],
                ['hidrocele',     'Hidrocele',                     'opcion', '',   '',         'Ausente|Derecho|Izquierdo|Bilateral'],
                ['varicocele',    'Varicocele',                    'opcion', '',   '',         'Ausente|Grado I|Grado II|Grado III'],
                ['flujo',         'Flujo al Doppler',              'opcion', '',   '',         'Conservado bilateral|Disminuido|Ausente'],
            ],
        ],

        'partes_blandas' => [
            'nombre'      => 'Ultrasonido de partes blandas',
            'preparacion' => 'No requiere preparación.',
            'tecnica'     => 'Transductor lineal de alta frecuencia (7.5 - 12 MHz) sobre la zona de '
                           . 'interés, con estudio comparativo y Doppler color.',
            'campos'      => [
                ['sitio',         'Sitio explorado',               'texto',  '',   '',         ''],
                ['lesion',        'Lesión: descripción',           'area',   '',   '',         ''],
                ['dimensiones',   'Dimensiones (L x AP x T)',      'texto',  'mm', '',         ''],
                ['profundidad',   'Plano / profundidad',           'texto',  '',   '',         ''],
                ['margenes',      'Márgenes',                      'opcion', '',   '',         'Bien definidos|Mal definidos'],
                ['contenido',     'Contenido',                     'opcion', '',   '',         'Sólido|Quístico|Mixto'],
                ['vascularidad',  'Vascularidad al Doppler',       'opcion', '',   '',         'Ausente|Periférica|Central|Mixta'],
                ['ganglios',      'Ganglios regionales',           'texto',  '',   '',         ''],
            ],
        ],

        'doppler_mp' => [
            'nombre'      => 'Doppler venoso de miembros pélvicos',
            'preparacion' => 'No requiere preparación. Acudir con ropa cómoda.',
            'tecnica'     => 'Transductor lineal de 7.5 MHz y convexo de 3.5 MHz, con maniobras de '
                           . 'compresión, Valsalva y Doppler color y espectral.',
            'campos'      => [
                ['lado',          'Extremidad explorada',          'opcion', '',   '',         'Derecha|Izquierda|Bilateral'],
                ['femoral_comun', 'Vena femoral común',            'opcion', '',   '',         'Permeable y compresible|Trombosada'],
                ['femoral_super', 'Vena femoral superficial',      'opcion', '',   '',         'Permeable y compresible|Trombosada'],
                ['poplitea',      'Vena poplítea',                 'opcion', '',   '',         'Permeable y compresible|Trombosada'],
                ['infrapopliteas','Venas infrapoplíteas',          'opcion', '',   '',         'Permeables|Trombosadas|No valorables'],
                ['safena_int',    'Safena interna',                'texto',  '',   '',         ''],
                ['reflujo',       'Reflujo valvular',              'numero', 's',  '< 0.5',    ''],
                ['trombo',        'Trombo: extensión y antigüedad','area',   '',   '',         ''],
            ],
        ],
    ];
}

/* --------------------------------------------------------------------
 *  Telemedicina (videoconsulta por cita)
 * ------------------------------------------------------------------ */

/**
 * Servidor de video del consultorio. Por omisión la instancia pública de
 * Jitsi; un consultorio que monte la suya solo cambia este ajuste y todo lo
 * demás sigue igual, porque el resto del código nunca asume el dominio.
 */
function jitsi_dominio(): string
{
    $d = trim((string) cfg('jitsi_dominio', ''));
    // Solo el host: si alguien pega "https://meet.ejemplo.com/", se limpia.
    $d = preg_replace('#^https?://#i', '', $d);
    $d = trim((string) $d, '/ ');
    return preg_match('/^[a-z0-9.-]+$/i', (string) $d) ? $d : 'meet.jit.si';
}

/**
 * Nombre de la sala de video de una cita. Se genera la primera vez que se pide
 * y vive en la propia cita, igual que cita_token(): muere con ella.
 *
 * Es un valor aleatorio propio, NO el token del paciente. Ver sql/telemedicina.sql.
 */
function cita_sala(int $cita_id): string
{
    $st = db()->prepare('SELECT sala FROM citas WHERE id = ? AND consultorio_id = ?');
    $st->execute([$cita_id, tenant_id()]);
    $sala = (string) ($st->fetchColumn() ?: '');

    if ($sala === '') {
        // El prefijo evita colisionar con salas ajenas en un servidor público.
        $sala = 'medios' . bin2hex(random_bytes(12));
        db()->prepare('UPDATE citas SET sala = ? WHERE id = ? AND consultorio_id = ?')
            ->execute([$sala, $cita_id, tenant_id()]);
    }
    return $sala;
}

/** URL pública para que el paciente entre a su videoconsulta. */
function cita_sala_enlace(int $cita_id): string
{
    return url_absoluta('/telemedicina/consulta?t=' . cita_token($cita_id));
}

/**
 * ¿La sala está abierta? Devuelve 'antes', 'abierta' o 'cerrada'.
 *
 * Se abre 15 min antes de la hora y se cierra una hora después de que la cita
 * debía terminar. La ventana existe para que el enlace del recordatorio, que
 * el paciente recibe el día anterior, no le abra una sala vacía a medianoche
 * ni siga viva una semana después.
 */
function cita_ventana_sala(string $fecha, string $hora, int $duracion = 30): string
{
    $inicio = strtotime($fecha . ' ' . $hora);
    if ($inicio === false) return 'cerrada';

    $ahora = time();
    if ($ahora < $inicio - 15 * 60)                     return 'antes';
    if ($ahora > $inicio + ($duracion + 60) * 60)       return 'cerrada';
    return 'abierta';
}

/** ¿Esta cita es una videoconsulta con el módulo contratado? */
function cita_es_en_linea(array $c): bool
{
    return ($c['modalidad'] ?? 'presencial') === 'en_linea' && modulo_activo('telemedicina');
}

/**
 * Catálogo de especialidades médicas (para etiquetar plantillas, médicos, etc.).
 * Lista abierta: el usuario puede escribir cualquier otra. Orden alfabético.
 */
function especialidades_catalogo(): array
{
    return [
        'Medicina General', 'Medicina Familiar', 'Medicina Interna', 'Pediatría',
        'Ginecología y Obstetricia', 'Traumatología y Ortopedia', 'Dermatología',
        'Cardiología', 'Nutrición', 'Endocrinología', 'Gastroenterología',
        'Neumología', 'Nefrología', 'Neurología', 'Urología', 'Oftalmología',
        'Otorrinolaringología', 'Psicología', 'Psiquiatría', 'Oncología',
        'Alergología e Inmunología', 'Hematología', 'Reumatología', 'Geriatría',
        'Odontología', 'Cirugía General', 'Rehabilitación y Fisioterapia',
    ];
}

/**
 * Plantillas de consulta iniciales por especialidad. Formato de cada fila:
 * [nombre, especialidad, tipo, motivo, exploracion, diagnostico, tratamiento, receta, notas].
 * Son esqueletos editables: el médico las ajusta a su estilo. Cubren muchas
 * áreas de la medicina para que el sistema se sienta integral desde el día 1.
 */
function plantillas_semilla(): array
{
    $g = 'general'; // tipo del expediente (general/medico/dental)
    return [
        ['Consulta de primera vez', 'Medicina General', $g,
            'Motivo de consulta:', "Signos vitales:\nExploración física por aparatos y sistemas:", 'Impresión diagnóstica:', 'Plan de manejo:', '', 'Antecedentes revisados. Se explica diagnóstico y plan al paciente.'],
        ['Control de hipertensión', 'Medicina Interna', $g,
            'Control de presión arterial', "TA: ___/___ mmHg  FC: ___  Peso: ___\nEdema, ruidos cardiacos, campos pulmonares:", 'Hipertensión arterial sistémica en control / descontrol', 'Ajuste de antihipertensivo. Dieta hiposódica. Ejercicio.', '', 'Meta TA <130/80. Cita de control en 1 mes.'],
        ['Control de diabetes', 'Medicina Interna', $g,
            'Control de diabetes mellitus', "Glucosa capilar: ___ mg/dL\nPeso/IMC. Revisión de pies (sensibilidad, pulsos, lesiones):", 'Diabetes mellitus tipo 2 en control / descontrol', 'Ajuste de hipoglucemiante. Dieta y ejercicio. Educación en autocuidado.', '', 'Solicitar HbA1c y perfil de lípidos. Meta HbA1c <7%.'],
        ['Control del niño sano', 'Pediatría', $g,
            'Control de niño sano', "Peso: ___ kg  Talla: ___ cm  PC: ___ cm\nPercentiles. Desarrollo psicomotor. Esquema de vacunación:", 'Niño sano / desarrollo adecuado para la edad', 'Continuar lactancia/alimentación. Vacunas según cartilla.', '', 'Curva de crecimiento actualizada. Próximo control según edad.'],
        ['Control prenatal', 'Ginecología y Obstetricia', $g,
            'Control prenatal', "FUM: ___  SDG: ___  FPP: ___\nTA, peso, FCF, altura uterina, movimientos fetales:", 'Embarazo de ___ semanas de curso normal / con factores de riesgo', 'Ácido fólico/hierro. Signos de alarma explicados. USG y laboratorios según trimestre.', '', 'Próxima cita prenatal en ___ semanas.'],
        ['Valoración ortopédica', 'Traumatología y Ortopedia', $g,
            'Dolor / lesión musculoesquelética', "Inspección, palpación, arcos de movilidad, fuerza, pruebas especiales:\nRadiografías:", 'Impresión diagnóstica ortopédica', 'Inmovilización / analgesia / rehabilitación / referencia a cirugía según el caso.', '', 'Reposo relativo. Datos de alarma. Control con estudios de imagen.'],
        ['Valoración dermatológica', 'Dermatología', $g,
            'Lesión / padecimiento en piel', "Descripción de la lesión (tipo, color, tamaño, distribución, tiempo de evolución):\nDermatoscopía:", 'Diagnóstico dermatológico', 'Tratamiento tópico/sistémico. Fotoprotección. Cuidados de la piel.', '', 'Fotografía clínica para seguimiento comparativo.'],
        ['Valoración cardiológica', 'Cardiología', $g,
            'Valoración cardiovascular', "TA, FC, ruidos cardiacos, soplos, pulsos, edema.\nECG: ___   Riesgo cardiovascular:", 'Impresión diagnóstica cardiológica', 'Manejo farmacológico. Control de factores de riesgo (TA, lípidos, glucosa, tabaquismo).', '', 'Solicitar ECG/ecocardiograma/prueba de esfuerzo según el caso.'],
        ['Consulta de nutrición', 'Nutrición', $g,
            'Valoración nutricional', "Peso: ___  Talla: ___  IMC: ___  % grasa: ___  Cintura: ___ cm\nHábitos alimentarios y actividad física:", 'Diagnóstico nutricional (sobrepeso/obesidad/desnutrición/adecuado)', 'Plan de alimentación individualizado (___ kcal). Metas de peso. Actividad física.', '', 'Próxima medición y ajuste del plan en ___ semanas.'],
        ['Consulta otorrinolaringología', 'Otorrinolaringología', $g,
            'Padecimiento de oído / nariz / garganta', "Otoscopía, rinoscopía, orofaringe, cuello:", 'Diagnóstico ORL', 'Tratamiento médico. Lavados/aseos. Referencia a estudios (audiometría) si aplica.', '', 'Datos de alarma explicados.'],
        ['Consulta psicológica', 'Psicología', $g,
            'Motivo de consulta / valoración emocional', "Estado mental, afecto, discurso, ideación. Escalas aplicadas (ansiedad/depresión):", 'Impresión clínica', 'Plan terapéutico. Número y frecuencia de sesiones.', '', 'Acuerdos de la sesión y tareas.'],
        ['Valoración oftalmológica', 'Oftalmología', $g,
            'Padecimiento ocular / revisión de la vista', "Agudeza visual OD/OI, presión intraocular, segmento anterior, fondo de ojo:", 'Diagnóstico oftalmológico', 'Tratamiento / corrección óptica / referencia según el caso.', '', 'Control y estudios complementarios.'],
        ['Consulta de gastroenterología', 'Gastroenterología', $g,
            'Síntomas digestivos', "Abdomen: inspección, palpación, peristalsis, dolor, visceromegalias:", 'Impresión diagnóstica gastrointestinal', 'Medidas dietéticas y farmacológicas. Estudios (endoscopía/USG) según el caso.', '', 'Datos de alarma digestivos explicados.'],
        ['Valoración de urgencia', 'Medicina General', $g,
            'Urgencia', "Triage. Signos vitales. Exploración dirigida al motivo:", 'Diagnóstico de urgencia', 'Manejo inmediato. Referencia/traslado si amerita.', '', 'Hora de atención y evolución.'],
    ];
}

/**
 * Resumen "de un vistazo" de las verticales por especialidad que TIENEN datos
 * para un paciente. Cada item: [icon, color, label, value, url]. Vacío si no
 * hay nada. Cada consulta va protegida por si la tabla aún no existe.
 */
function resumen_verticales(int $pid): array
{
    $tid = tenant_id();
    $one = function (string $sql, array $p = []) use ($tid) {
        try { $st = db()->prepare($sql); $st->execute($p); return $st->fetch(); }
        catch (Throwable $e) { return false; }
    };
    $out = [];

    // Embarazo activo.
    if ($r = $one("SELECT fum, fpp FROM embarazos WHERE paciente_id=? AND consultorio_id=? AND activo=1 ORDER BY id DESC LIMIT 1", [$pid, $tid])) {
        $sdg = sdg_desde_fum($r['fum']);
        $out[] = ['icon'=>'bi-gender-female','color'=>'#d63384','label'=>t('Embarazo'),
                  'value'=>($sdg ?: '—') . ($r['fpp'] ? ' · FPP ' . fmt_fecha($r['fpp']) : ''),
                  'url'=>'/prenatal/index?paciente_id=' . $pid];
    }
    // Última valoración cardiológica.
    if ($r = $one("SELECT presion, riesgo FROM cardio_valoraciones WHERE paciente_id=? AND consultorio_id=? ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid])) {
        $rl = ['bajo'=>'Bajo','moderado'=>'Moderado','alto'=>'Alto','muy_alto'=>'Muy alto'];
        $v = [];
        if (!empty($r['riesgo'])) $v[] = t('Riesgo') . ' ' . t($rl[$r['riesgo']] ?? $r['riesgo']);
        if (!empty($r['presion'])) $v[] = 'TA ' . $r['presion'];
        $out[] = ['icon'=>'bi-heart-pulse','color'=>'#ef4444','label'=>t('Cardiología'),
                  'value'=>$v ? implode(' · ', $v) : t('registrado'), 'url'=>'/cardiologia/index?paciente_id=' . $pid];
    }
    // Última valoración de nutrición (IMC de peso/estatura más recientes).
    if ($r = $one("SELECT peso, estatura FROM nutricion_valoraciones WHERE paciente_id=? AND consultorio_id=? AND peso>0 ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid])) {
        $est = (float) $r['estatura'];
        if ($est <= 0) { $e2 = $one("SELECT estatura FROM nutricion_valoraciones WHERE paciente_id=? AND consultorio_id=? AND estatura>0 ORDER BY fecha DESC LIMIT 1", [$pid, $tid]); $est = $e2 ? (float) $e2['estatura'] : 0; }
        $b = ($est > 0) ? (float) imc((float) $r['peso'], $est) : 0;
        [$cl] = imc_clasificacion($b);
        $out[] = ['icon'=>'bi-egg-fried','color'=>'#f59e0b','label'=>t('Nutrición'),
                  'value'=>($b ? 'IMC ' . number_format($b,1) . ' · ' . t($cl) : t('registrado')), 'url'=>'/nutricion/index?paciente_id=' . $pid];
    }
    // Última sesión de psicología.
    if ($r = $one("SELECT phq9, gad7 FROM psico_sesiones WHERE paciente_id=? AND consultorio_id=? ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid])) {
        $v = [];
        if ($r['phq9'] !== null) { [$l] = phq9_nivel((int) $r['phq9']); $v[] = 'PHQ-9 ' . (int) $r['phq9'] . ' (' . t($l) . ')'; }
        if ($r['gad7'] !== null) { [$l] = gad7_nivel((int) $r['gad7']); $v[] = 'GAD-7 ' . (int) $r['gad7'] . ' (' . t($l) . ')'; }
        $out[] = ['icon'=>'bi-chat-heart','color'=>'#7c3aed','label'=>t('Psicología'),
                  'value'=>$v ? implode(' · ', $v) : t('sesión registrada'), 'url'=>'/psicologia/index?paciente_id=' . $pid];
    }
    // Psiquiatría: diagnóstico vigente, riesgo suicida y medicación activa.
    if ($r = $one("SELECT COUNT(*) n FROM psiq_notas WHERE paciente_id=? AND consultorio_id=?", [$pid, $tid])) {
        $nm = $one("SELECT COUNT(*) n FROM psiq_meds WHERE paciente_id=? AND consultorio_id=? AND fin IS NULL", [$pid, $tid]);
        if ((int) $r['n'] > 0 || ($nm && (int) $nm['n'] > 0)) {
            $dx = $one("SELECT dx_codigo, dx_texto FROM psiq_notas WHERE paciente_id=? AND consultorio_id=? AND (dx_codigo IS NOT NULL OR dx_texto IS NOT NULL) ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid]);
            $rs = $one("SELECT riesgo_suicida FROM psiq_notas WHERE paciente_id=? AND consultorio_id=? AND riesgo_suicida IS NOT NULL ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid]);
            $v = [];
            if ($dx) $v[] = trim(($dx['dx_codigo'] ?? '') . ' ' . ($dx['dx_texto'] ?? ''));
            if ($rs && in_array($rs['riesgo_suicida'], ['moderado', 'alto'], true)) $v[] = t('Riesgo suicida') . ' ' . mb_strtolower(t(psiq_riesgos()[$rs['riesgo_suicida']]));
            if ($nm && (int) $nm['n'] > 0) $v[] = (int) $nm['n'] . ' ' . t('psicofármacos');
            $out[] = ['icon'=>'bi-person-heart','color'=>($rs && $rs['riesgo_suicida'] === 'alto') ? '#dc2626' : '#6366f1','label'=>t('Psiquiatría'),
                      'value'=>$v ? implode(' · ', $v) : t('registrado'), 'url'=>'/psiquiatria/index?paciente_id=' . $pid];
        }
    }
    // Dental: tratamientos pendientes de la carta y último periodontograma.
    if ($r = $one("SELECT COUNT(DISTINCT diente, estado) n FROM odontograma_marcas WHERE paciente_id=? AND consultorio_id=? AND condicion='requerido'", [$pid, $tid])) {
        $pp = $one("SELECT bop_pct FROM dental_perio WHERE paciente_id=? AND consultorio_id=? ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid]);
        if ((int) $r['n'] > 0 || $pp) {
            $v = [];
            if ((int) $r['n'] > 0) $v[] = (int) $r['n'] . ' ' . t('tratamientos por hacer');
            if ($pp && $pp['bop_pct'] !== null) $v[] = 'BOP ' . (float) $pp['bop_pct'] . '%';
            $out[] = ['icon'=>'bi-emoji-smile','color'=>'#0ea5e9','label'=>t('Dental'),
                      'value'=>implode(' · ', $v), 'url'=>'/dental/index?paciente_id=' . $pid];
        }
    }
    // Fisioterapia: diagnóstico vigente, sesiones y último dolor registrado.
    if ($r = $one("SELECT COUNT(*) n, MAX(fecha) f FROM fisio_notas WHERE paciente_id=? AND consultorio_id=?", [$pid, $tid])) {
        $vf = $one("SELECT tipo, region, eva FROM fisio_valoraciones WHERE paciente_id=? AND consultorio_id=? ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid]);
        if ((int) $r['n'] > 0 || $vf) {
            $ue = $one("SELECT COALESCE(eva_post, eva_pre) e FROM fisio_notas WHERE paciente_id=? AND consultorio_id=? AND (eva_post IS NOT NULL OR eva_pre IS NOT NULL) ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid]);
            $v = [];
            if ($vf && $vf['region']) $v[] = $vf['region'];
            if ((int) $r['n'] > 0) $v[] = (int) $r['n'] . ' ' . t('sesiones');
            $eva = $ue ? $ue['e'] : ($vf['eva'] ?? null);
            if ($eva !== null) $v[] = 'EVA ' . (int) $eva;
            if ($vf && $vf['tipo'] === 'alta') $v[] = t('de alta');
            $out[] = ['icon'=>'bi-person-walking','color'=>'#0d9488','label'=>t('Fisioterapia'),
                      'value'=>implode(' · ', $v), 'url'=>'/fisioterapia/index?paciente_id=' . $pid];
        }
    }
    // Último examen oftalmológico.
    if ($r = $one("SELECT pio_od, pio_oi FROM oftalmo_examenes WHERE paciente_id=? AND consultorio_id=? ORDER BY fecha DESC, id DESC LIMIT 1", [$pid, $tid])) {
        $v = ($r['pio_od'] !== null || $r['pio_oi'] !== null)
            ? 'PIO ' . ($r['pio_od'] ?? '—') . '/' . ($r['pio_oi'] ?? '—') . ' mmHg' : t('registrado');
        $out[] = ['icon'=>'bi-eye','color'=>'#0ea5e9','label'=>t('Oftalmología'),
                  'value'=>$v, 'url'=>'/oftalmologia/index?paciente_id=' . $pid];
    }
    // Lesiones dermatológicas activas.
    if ($r = $one("SELECT COUNT(*) n FROM derma_lesiones WHERE paciente_id=? AND consultorio_id=? AND activo=1", [$pid, $tid])) {
        if ((int) $r['n'] > 0) $out[] = ['icon'=>'bi-bandaid','color'=>'#16a34a','label'=>t('Dermatología'),
                  'value'=>(int) $r['n'] . ' ' . t('lesiones en seguimiento'), 'url'=>'/dermatologia/index?paciente_id=' . $pid];
    }
    return $out;
}

/** Crea la tabla de exámenes de oftalmología si no existe (self-healing). */
function ensure_oftalmo_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS oftalmo_examenes (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, av_od VARCHAR(20), av_oi VARCHAR(20), pio_od DECIMAL(4,1), pio_oi DECIMAL(4,1),
            segmento_ant TEXT, fondo_ojo TEXT, diagnostico VARCHAR(255), plan TEXT, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_oft (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de sesiones de psicología si no existe (self-healing). */
function ensure_psico_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS psico_sesiones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, enfoque VARCHAR(160), notas TEXT, tareas TEXT, phq9 TINYINT, gad7 TINYINT,
            riesgo ENUM('ninguno','bajo','moderado','alto'), creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_psico (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Interpreta el PHQ-9 (depresión, 0-27) → [etiqueta, color]. */
function phq9_nivel(?int $s): array
{
    if ($s === null) return ['—','secondary'];
    if ($s < 5)   return ['Mínima', 'success'];
    if ($s < 10)  return ['Leve', 'info'];
    if ($s < 15)  return ['Moderada', 'warning'];
    if ($s < 20)  return ['Moderada-grave', 'danger'];
    return ['Grave', 'danger'];
}

/** Interpreta el GAD-7 (ansiedad, 0-21) → [etiqueta, color]. */
function gad7_nivel(?int $s): array
{
    if ($s === null) return ['—','secondary'];
    if ($s < 5)   return ['Mínima', 'success'];
    if ($s < 10)  return ['Leve', 'info'];
    if ($s < 15)  return ['Moderada', 'warning'];
    return ['Grave', 'danger'];
}

/** Crea la tabla del mapa corporal si no existe (self-healing). */
function ensure_mapacorporal_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS mapa_corporal_hallazgos (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            region VARCHAR(40) NOT NULL, titulo VARCHAR(160) NOT NULL, nota TEXT,
            severidad ENUM('leve','moderado','grave') NOT NULL DEFAULT 'moderado', activo TINYINT(1) NOT NULL DEFAULT 1,
            pos_x SMALLINT DEFAULT NULL, pos_y SMALLINT DEFAULT NULL,
            creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_mapc (consultorio_id, paciente_id, activo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("ALTER TABLE mapa_corporal_hallazgos ADD COLUMN IF NOT EXISTS pos_x SMALLINT DEFAULT NULL");
        db()->exec("ALTER TABLE mapa_corporal_hallazgos ADD COLUMN IF NOT EXISTS pos_y SMALLINT DEFAULT NULL");
        // Punto en el cuerpo 3D (metros, cuerpo de pie mirando al frente).
        db()->exec("ALTER TABLE mapa_corporal_hallazgos ADD COLUMN IF NOT EXISTS pos3_x DECIMAL(6,3) DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS pos3_y DECIMAL(6,3) DEFAULT NULL, ADD COLUMN IF NOT EXISTS pos3_z DECIMAL(6,3) DEFAULT NULL");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Etiquetas de zona del mapa corporal (para clasificar el hallazgo). */
function mapa_corporal_regiones(): array
{
    return [
        'cabeza'   => 'Cabeza / neurológico', 'ojos' => 'Ojos', 'oidos' => 'Oídos',
        'garganta' => 'Cuello / garganta',    'torax' => 'Tórax', 'corazon' => 'Corazón',
        'pulmones' => 'Pulmones',             'estomago' => 'Estómago', 'higado' => 'Hígado',
        'rinones'  => 'Riñones',              'abdomen' => 'Abdomen / intestino',
        'pelvis'   => 'Pelvis / urogenital',  'espalda' => 'Espalda / columna',
        'brazos'   => 'Brazos', 'manos' => 'Manos', 'piernas' => 'Piernas', 'pies' => 'Pies',
        'piel'     => 'Piel', 'general' => 'General',
    ];
}

/** Crea las tablas de dermatología si no existen (self-healing). */
function ensure_derma_tables(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS derma_lesiones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            region VARCHAR(120), tipo VARCHAR(120), descripcion TEXT, diagnostico VARCHAR(255),
            activo TINYINT(1) NOT NULL DEFAULT 1, creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_derma (consultorio_id, paciente_id, activo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS derma_fotos (
            id INT AUTO_INCREMENT PRIMARY KEY, lesion_id INT NOT NULL, archivo_id INT NOT NULL, fecha DATE NOT NULL,
            notas VARCHAR(255), creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_dfoto (lesion_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existen */ }
}

/** Crea la tabla de valoraciones de cardiología si no existe (self-healing). */
function ensure_cardio_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS cardio_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, presion VARCHAR(20), fc SMALLINT, colesterol_total DECIMAL(5,1), hdl DECIMAL(5,1),
            ldl DECIMAL(5,1), trigliceridos DECIMAL(6,1), glucosa DECIMAL(5,1), tabaquismo TINYINT(1) NOT NULL DEFAULT 0,
            diabetes TINYINT(1) NOT NULL DEFAULT 0, nyha ENUM('I','II','III','IV'),
            riesgo ENUM('bajo','moderado','alto','muy_alto'), ecg_hallazgos TEXT, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_cardio (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de valoraciones de nutrición si no existe (self-healing). */
function ensure_nutricion_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS nutricion_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, peso DECIMAL(5,2), estatura DECIMAL(5,2), grasa_pct DECIMAL(4,1), musculo_pct DECIMAL(4,1),
            cintura DECIMAL(5,1), cadera DECIMAL(5,1), meta_peso DECIMAL(5,2), kcal_plan SMALLINT, plan TEXT, notas TEXT,
            creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_nut (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/**
 * Anillo/medidor circular (SVG donut) reutilizable. $frac es 0..1 (proporción
 * llena). Devuelve el SVG listo para incrustar. Estilo "pro" de dashboard.
 */
function svg_gauge(float $frac, string $color, string $centro, string $sub = '', int $size = 118): string
{
    $frac = max(0.0, min(1.0, $frac));
    $r = 52; $c = 2 * M_PI * $r;          // circunferencia
    $off = $c * (1 - $frac);               // dashoffset
    $cx = 60;
    return '<svg class="gauge" viewBox="0 0 120 120" width="' . $size . '" height="' . $size . '" role="img">'
        . '<circle class="gauge-track" cx="' . $cx . '" cy="60" r="' . $r . '" fill="none" stroke-width="11"/>'
        . '<circle class="gauge-val" cx="' . $cx . '" cy="60" r="' . $r . '" fill="none" stroke="' . e($color) . '" '
        . 'stroke-width="11" stroke-linecap="round" stroke-dasharray="' . round($c, 1) . '" '
        . 'stroke-dashoffset="' . round($off, 1) . '" transform="rotate(-90 60 60)"/>'
        . '<text x="60" y="58" text-anchor="middle" font-size="23" font-weight="800" fill="currentColor">' . e($centro) . '</text>'
        . ($sub !== '' ? '<text x="60" y="77" text-anchor="middle" font-size="10" fill="#94a3b8">' . e($sub) . '</text>' : '')
        . '</svg>';
}

/** Clasificación de IMC (OMS). Devuelve [etiqueta, color-bootstrap]. */
function imc_clasificacion(float $imc): array
{
    if ($imc <= 0)     return ['—', 'secondary'];
    if ($imc < 18.5)   return ['Bajo peso', 'info'];
    if ($imc < 25)     return ['Normal', 'success'];
    if ($imc < 30)     return ['Sobrepeso', 'warning'];
    if ($imc < 35)     return ['Obesidad I', 'danger'];
    if ($imc < 40)     return ['Obesidad II', 'danger'];
    return ['Obesidad III', 'danger'];
}

/** Crea las tablas de control prenatal si no existen (self-healing). */
function ensure_prenatal_tables(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS embarazos (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fum DATE, fpp DATE, grupo_sanguineo VARCHAR(6), gestas TINYINT, partos TINYINT, cesareas TINYINT,
            abortos TINYINT, riesgo ENUM('bajo','alto') NOT NULL DEFAULT 'bajo', activo TINYINT(1) NOT NULL DEFAULT 1,
            desenlace VARCHAR(120), cerrado_en DATE, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_emb (consultorio_id, paciente_id, activo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS prenatal_visitas (
            id INT AUTO_INCREMENT PRIMARY KEY, embarazo_id INT NOT NULL, fecha DATE NOT NULL, sdg DECIMAL(4,1),
            peso DECIMAL(5,2), presion VARCHAR(20), fcf SMALLINT, altura_uterina DECIMAL(4,1), movimientos TINYINT(1),
            edema VARCHAR(40), notas TEXT, creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pv (embarazo_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existen */ }
}

/** Semanas de gestación entre la FUM y una fecha (por omisión hoy). "" si no hay FUM. */
function sdg_desde_fum(?string $fum, ?string $hasta = null): string
{
    if (!$fum) return '';
    try {
        $ini = new DateTime($fum);
        $fin = new DateTime($hasta ?: 'today');
        $dias = (int) $ini->diff($fin)->days;
        if ($fin < $ini) return '';
        $sem = intdiv($dias, 7); $d = $dias % 7;
        return $sem . '.' . $d . ' SDG'; // p. ej. 24.3 SDG (24 semanas 3 días)
    } catch (Throwable $e) { return ''; }
}

/** Fecha probable de parto: FUM + 280 días (regla de Naegele). null si no hay FUM. */
function fpp_desde_fum(?string $fum): ?string
{
    if (!$fum) return null;
    try { return (new DateTime($fum))->modify('+280 days')->format('Y-m-d'); }
    catch (Throwable $e) { return null; }
}

/** Crea la tabla de valoraciones de traumatología si no existe (self-healing). */
function ensure_trauma_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS trauma_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, region VARCHAR(40), lado ENUM('derecho','izquierdo','bilateral','no_aplica'),
            mecanismo VARCHAR(255), eva TINYINT, flexion SMALLINT, extension SMALLINT, abduccion SMALLINT,
            rotacion SMALLINT, fuerza TINYINT, estabilidad ENUM('estable','inestable','no_valorada'),
            pruebas TEXT, imagen TEXT, diagnostico VARCHAR(255),
            plan ENUM('conservador','rehabilitacion','infiltracion','cirugia','vigilancia'),
            notas TEXT, creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_trauma (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de procedimientos quirúrgicos si no existe (self-healing). */
function ensure_cirugia_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS cirugia_procedimientos (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, procedimiento VARCHAR(200) NOT NULL,
            caracter ENUM('programada','urgencia') NOT NULL DEFAULT 'programada',
            abordaje ENUM('abierta','laparoscopica','endoscopica','percutanea','mixta'),
            sede VARCHAR(160), dx_pre VARCHAR(255), dx_post VARCHAR(255), hallazgos TEXT,
            asa ENUM('I','II','III','IV','V'), duracion_min SMALLINT, sangrado_ml SMALLINT,
            anestesia ENUM('local','regional','general','sedacion'), cirujano VARCHAR(160), ayudante VARCHAR(160),
            estado ENUM('programada','realizada','suspendida','cancelada') NOT NULL DEFAULT 'programada',
            complicaciones TEXT, alta_en DATE, seguimiento TEXT, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cirugia (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de valoraciones urológicas si no existe (self-healing). */
function ensure_uro_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS uro_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, ipss TINYINT, calidad_vida TINYINT, psa DECIMAL(6,2), psa_libre DECIMAL(6,2),
            volumen_prostatico DECIMAL(6,1), qmax DECIMAL(5,1), residuo_ml SMALLINT,
            tacto ENUM('normal','aumentada','nodular','no_realizado'),
            ego VARCHAR(160), urocultivo VARCHAR(160), diagnostico VARCHAR(255),
            tratamiento TEXT, notas TEXT, creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_uro (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de valoraciones de otorrinolaringología si no existe (self-healing). */
function ensure_orl_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS orl_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, motivo VARCHAR(255), otoscopia_der TEXT, otoscopia_izq TEXT,
            pta_der SMALLINT, pta_izq SMALLINT, acufeno ENUM('no','derecho','izquierdo','bilateral'),
            vertigo TINYINT(1) NOT NULL DEFAULT 0, rinoscopia TEXT, septum ENUM('central','desviado_der','desviado_izq'),
            cornetes ENUM('normales','hipertroficos'), faringe TEXT,
            amigdalas ENUM('grado_0','grado_1','grado_2','grado_3','grado_4','amigdalectomia'),
            laringoscopia TEXT, diagnostico VARCHAR(255), plan TEXT, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_orl (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de estudios de gastroenterología si no existe (self-healing). */
function ensure_gastro_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS gastro_estudios (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL,
            estudio ENUM('consulta','endoscopia_alta','colonoscopia','rectosigmoidoscopia','cpre','manometria','ph_metria','otro')
                NOT NULL DEFAULT 'consulta',
            indicacion VARCHAR(255), preparacion ENUM('excelente','buena','regular','mala','no_aplica'),
            boston TINYINT, esofago TEXT, estomago TEXT, duodeno TEXT, colon TEXT,
            los_angeles ENUM('A','B','C','D','no_aplica'), helicobacter ENUM('positivo','negativo','no_buscado'),
            polipos SMALLINT, biopsias VARCHAR(255), diagnostico VARCHAR(255), plan TEXT,
            proximo_control DATE, notas TEXT, creado_por INT, creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_gastro (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de valoraciones de neumología si no existe (self-healing). */
function ensure_neumo_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS neumo_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, mmrc TINYINT, sato2 TINYINT, fr SMALLINT,
            fev1 DECIMAL(5,2), fev1_pct SMALLINT, fvc DECIMAL(5,2), relacion DECIMAL(4,2), pef SMALLINT,
            act TINYINT, paquetes_ano DECIMAL(5,1), oxigeno TINYINT(1) NOT NULL DEFAULT 0,
            auscultacion TEXT, diagnostico VARCHAR(255), tratamiento TEXT, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_neumo (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de valoraciones de endocrinología si no existe (self-healing). */
function ensure_endo_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS endo_valoraciones (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, peso DECIMAL(5,2), cintura DECIMAL(5,1), imc DECIMAL(5,2),
            glucosa DECIMAL(5,1), hba1c DECIMAL(4,2), insulina DECIMAL(6,2), homa DECIMAL(5,2),
            tsh DECIMAL(7,3), t4l DECIMAL(5,2), t3 DECIMAL(5,2),
            retinopatia TINYINT(1) NOT NULL DEFAULT 0, nefropatia TINYINT(1) NOT NULL DEFAULT 0,
            neuropatia TINYINT(1) NOT NULL DEFAULT 0, pie_diabetico TINYINT(1) NOT NULL DEFAULT 0,
            diagnostico VARCHAR(255), tratamiento TEXT, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_endo (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de procedimientos estéticos si no existe (self-healing). */
function ensure_estetica_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS estetica_procedimientos (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1, paciente_id INT NOT NULL,
            fecha DATE NOT NULL, procedimiento VARCHAR(200) NOT NULL,
            tipo ENUM('no_invasivo','minimamente_invasivo','quirurgico') NOT NULL DEFAULT 'no_invasivo',
            zona VARCHAR(160), producto VARCHAR(160), cantidad DECIMAL(7,2), unidad VARCHAR(20),
            lote VARCHAR(60), caducidad DATE, sesion SMALLINT, sesiones_total SMALLINT,
            consentimiento TINYINT(1) NOT NULL DEFAULT 0, resultado TEXT, efectos TEXT,
            proxima_sesion DATE, precio DECIMAL(10,2) NOT NULL DEFAULT 0, notas TEXT, creado_por INT,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_estetica (consultorio_id, paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/** Crea la tabla de consentimientos si no existe (self-healing). */
function ensure_consentimientos_table(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS consentimientos (
            id INT AUTO_INCREMENT PRIMARY KEY, consultorio_id INT NOT NULL DEFAULT 1,
            paciente_id INT NOT NULL, medico_id INT DEFAULT NULL,
            titulo VARCHAR(180) NOT NULL, contenido MEDIUMTEXT DEFAULT NULL,
            firma_paciente MEDIUMTEXT DEFAULT NULL, firma_medico MEDIUMTEXT DEFAULT NULL,
            firmante VARCHAR(160) DEFAULT NULL, creado_por INT DEFAULT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_consent (consultorio_id, paciente_id, creado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { /* ya existe */ }
}

/**
 * Plantillas de consentimiento informado (título => cuerpo). {paciente} y
 * {consultorio} se sustituyen al usarlas. Son editables antes de firmar.
 */
function consentimientos_plantillas(): array
{
    // Primero los del giro (psicoterapia, cirugía de mascota, extracción…).
    $kit = giro_kit_consentimientos(giro_actual());
    $aviso = 'Aviso de privacidad y tratamiento de datos (LFPDPPP)';
    $base = 'Yo, {paciente}, declaro que se me ha explicado en lenguaje claro ';
    $generales = [
        'Consentimiento general de atención médica' =>
            $base . 'la naturaleza de mi padecimiento y el plan de atención propuesto en {consultorio}. '
            . "He podido hacer preguntas y se me han respondido. Autorizo la atención médica y los "
            . "procedimientos diagnósticos y terapéuticos que mi médico considere necesarios.",
        'Consentimiento para procedimiento / cirugía' =>
            $base . 'en qué consiste el procedimiento propuesto, sus beneficios, riesgos, posibles '
            . "complicaciones y alternativas, incluida la opción de no realizarlo. Comprendo que la "
            . "medicina no es una ciencia exacta y no se me han garantizado resultados. Autorizo su realización.",
        'Consentimiento para anestesia / sedación' =>
            $base . 'el tipo de anestesia o sedación a emplear, sus riesgos y cuidados. Informé mis '
            . "antecedentes, alergias y medicamentos. Autorizo su administración.",
        'Aviso de privacidad y tratamiento de datos (LFPDPPP)' =>
            'Autorizo a {consultorio} el tratamiento de mis datos personales y de salud para fines de '
            . "atención médica, expediente clínico, facturación y contacto, conforme a la Ley Federal de "
            . "Protección de Datos Personales en Posesión de los Particulares. Conozco mis derechos ARCO.",
        'Consentimiento para fotografía clínica' =>
            $base . 'que se tomarán fotografías clínicas con fines de seguimiento y expediente. Autorizo '
            . "su captura y resguardo confidencial; no se usarán con fines distintos sin mi autorización.",
    ];
    // En veterinaria los generales hablan de una persona: solo queda el aviso de privacidad.
    if (es_veterinaria()) $generales = [$aviso => $generales[$aviso]];
    return $kit + $generales;
}

/** Caras de un diente: clave => etiqueta. Se guardan como "O,M,V". */
function caras_dentales(): array
{
    return [
        'O' => 'Oclusal',
        'M' => 'Mesial',
        'D' => 'Distal',
        'V' => 'Vestibular',
        'L' => 'Lingual/Palatina',
    ];
}

/** Normaliza la lista de caras que llega de un formulario a "O,M,V" (o null). */
function caras_normalizar($caras): ?string
{
    $validas = array_keys(caras_dentales());
    $entrada = is_array($caras) ? $caras : explode(',', (string) $caras);
    $limpias = array_values(array_intersect($validas, array_map('trim', $entrada)));
    return $limpias ? implode(',', $limpias) : null;
}

/** Dientes válidos en notación FDI (permanentes), en orden de arcada. */
function dientes_fdi(): array
{
    return array_merge(
        [18,17,16,15,14,13,12,11], [21,22,23,24,25,26,27,28],
        [48,47,46,45,44,43,42,41], [31,32,33,34,35,36,37,38]
    );
}

/**
 * Enlaces para que el paciente guarde su cita en su calendario: Google
 * Calendar y un .ics (Apple/Outlook) como data URI. $cita trae fecha, hora,
 * duracion y opcionalmente med_nombre.
 */
function cita_calendario_links(array $cita): array
{
    $ini = strtotime($cita['fecha'] . ' ' . substr((string) $cita['hora'], 0, 5));
    if (!$ini) return ['google' => '', 'ics' => ''];
    $fin = $ini + 60 * max(10, (int) ($cita['duracion'] ?? 0) ?: 30);
    $titulo = t('Cita') . ' · ' . marca_nombre();
    $detalle = trim((!empty($cita['med_nombre']) ? t('Te atiende') . ': ' . $cita['med_nombre'] : '')
        . (!empty($cita['id']) ? "\n" . t('Folio') . ': ' . cita_folio((int) $cita['id']) : ''));
    $lugar = (string) cfg('direccion');
    $f = fn ($t) => date('Ymd\THis', $t);
    $google = 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=' . rawurlencode($titulo)
        . '&dates=' . $f($ini) . '/' . $f($fin) . '&ctz=' . rawurlencode(date_default_timezone_get())
        . '&details=' . rawurlencode($detalle) . ($lugar !== '' ? '&location=' . rawurlencode($lugar) : '');
    $esc = fn ($s) => str_replace(["\\", ';', ',', "\n"], ["\\\\", '\;', '\,', '\n'], $s);
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MediOS//Agenda//ES\r\nBEGIN:VEVENT\r\n"
        . 'UID:cita-' . ($cita['id'] ?? $ini) . '@' . ($_SERVER['HTTP_HOST'] ?? 'medios') . "\r\n"
        . 'DTSTAMP:' . gmdate('Ymd\THis\Z') . "\r\n"
        . 'DTSTART;TZID=' . date_default_timezone_get() . ':' . $f($ini) . "\r\n"
        . 'DTEND;TZID=' . date_default_timezone_get() . ':' . $f($fin) . "\r\n"
        . 'SUMMARY:' . $esc($titulo) . "\r\n" . ($detalle !== '' ? 'DESCRIPTION:' . $esc($detalle) . "\r\n" : '')
        . ($lugar !== '' ? 'LOCATION:' . $esc($lugar) . "\r\n" : '')
        . "BEGIN:VALARM\r\nTRIGGER:-PT2H\r\nACTION:DISPLAY\r\nDESCRIPTION:" . $esc($titulo) . "\r\nEND:VALARM\r\n"
        . "END:VEVENT\r\nEND:VCALENDAR\r\n";
    return ['google' => $google, 'ics' => 'data:text/calendar;charset=utf-8,' . rawurlencode($ics)];
}

/** Botones "Agregar a mi calendario" y "Cómo llegar" para las pantallas de cita. */
function cita_botones_extra(array $cita): string
{
    $l = cita_calendario_links($cita);
    if ($l['google'] === '') return '';
    $h = '<div class="d-flex flex-wrap gap-2 justify-content-center mt-3">'
        . '<div class="dropdown"><button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-calendar-plus"></i> ' . et('Agregar a mi calendario') . '</button>'
        . '<ul class="dropdown-menu"><li><a class="dropdown-item" target="_blank" rel="noopener" href="' . e($l['google']) . '"><i class="bi bi-google me-2"></i>Google Calendar</a></li>'
        . '<li><a class="dropdown-item" download="cita.ics" href="' . e($l['ics']) . '"><i class="bi bi-apple me-2"></i>' . et('Apple / Outlook (.ics)') . '</a></li></ul></div>';
    if (cfg('direccion')) {
        $h .= '<a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query='
            . rawurlencode(cfg('direccion')) . '"><i class="bi bi-geo-alt"></i> ' . et('Cómo llegar') . '</a>';
    }
    return $h . '</div>';
}
