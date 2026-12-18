<?php
/**
 * Notificaciones del consultorio. Dos clases:
 *   - Eventos: citas reservadas en línea, confirmadas, canceladas o
 *     reagendadas por el paciente, pacientes nuevos, reseñas (⚠ si ≤ 3 ★),
 *     cuestionarios, presupuestos aceptados, abonos, pagos en línea,
 *     admisiones, accesos al portal, consentimientos firmados, resultados de
 *     laboratorio/imagen, ingresos y altas, y (solo admin) accesos fallidos,
 *     errores de pago o de respaldo.
 *   - Avisos del día (fechados a las 00:00, cuentan como nuevos una vez al
 *     día): citas de mañana sin confirmar, seguimientos y trabajos de óptica
 *     vencidos, cumpleaños, y (solo admin) existencias bajas, lotes por
 *     caducar, fin de la prueba y saldo bajo de WhatsApp o timbres.
 *
 * No hay tabla de eventos: se leen de las tablas que ya existen (cada fuente
 * en su propio try, por si el módulo no está instalado en ese consultorio).
 * Lo único que se guarda es hasta cuándo vio cada usuario sus notificaciones
 * (notificaciones_vistas), y con eso se calcula el contador.
 *
 * Un médico ve las citas, reseñas y cuestionarios de SUS pacientes citados;
 * administración y recepción ven todo.
 */
require_once __DIR__ . '/functions.php';

const NOTIF_DIAS = 60;   // ventana de historial
/** Tipos muy frecuentes: se ven en /notificaciones, pero no suman al contador ni salen en la campana. */
const NOTIF_SOLO_PAGINA = ['portal'];

function asegurar_notificaciones(): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS notificaciones_vistas (
            usuario_id INT NOT NULL PRIMARY KEY, consultorio_id INT NOT NULL, visto_en DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

/** Tipos: clave => [etiqueta, icono, color]. */
function notif_tipos(): array
{
    return [
        'cita_online'   => [t('Citas en línea'), 'bi-calendar-plus', '#0f8dbf'],
        'cita_confirma' => [t('Confirmaciones'), 'bi-calendar-check', '#16a34a'],
        'cita_cancela'  => [t('Cancelaciones'), 'bi-calendar-x', '#dc2626'],
        'paciente'      => [t('Pacientes nuevos'), 'bi-person-plus', '#7c3aed'],
        'resena'        => [t('Reseñas'), 'bi-star', '#f59e0b'],
        'cuestionario'  => [t('Cuestionarios'), 'bi-ui-checks', '#0d9488'],
        'presupuesto'   => [t('Presupuestos'), 'bi-file-earmark-check', '#2563eb'],
        'pago'          => [t('Pagos y abonos'), 'bi-cash-coin', '#15803d'],
        'admision'      => [t('Solicitudes de admisión'), 'bi-door-open', '#ea580c'],
        'cita_cambio'   => [t('Reagendas'), 'bi-calendar2-week', '#6366f1'],
        'recordatorio'  => [t('Pendientes del día'), 'bi-alarm', '#d97706'],
        'cumple'        => [t('Cumpleaños'), 'bi-gift', '#db2777'],
        'portal'        => [t('Portal del paciente'), 'bi-person-badge', '#0891b2'],
        'consentimiento'=> [t('Consentimientos'), 'bi-pen', '#9333ea'],
        'estudios'      => [t('Estudios y resultados'), 'bi-clipboard2-data', '#0284c7'],
        'hosp'          => [t('Internamiento'), 'bi-hospital', '#be123c'],
        'inventario'    => [t('Inventario'), 'bi-box-seam', '#a16207'],
        'cuenta'        => [t('Tu cuenta y seguridad'), 'bi-shield-exclamation', '#475569'],
    ];
}

/**
 * Eventos recientes, del más nuevo al más viejo.
 * @return array<int, array{tipo:string, titulo:string, detalle:string, fecha:string, url:string}>
 */
function notif_eventos(int $limite = 40, ?string $tipo = null, ?string $desde = null, bool $campana = false): array
{
    $tid = tenant_id();
    $u = current_user() ?? [];
    $soloMed = ($u['rol'] ?? '') === 'medico' ? (int) $u['id'] : 0;
    $esAdmin = ($u['rol'] ?? '') === 'admin';
    $hoy0 = date('Y-m-d 00:00:00');   // los avisos del día cuentan como nuevos una vez al día
    $desde = $desde ?: date('Y-m-d H:i:s', strtotime('-' . NOTIF_DIAS . ' days'));
    $lim = max(1, min(200, $limite));
    $B = BASE_URL;
    $out = [];
    $pac = "TRIM(CONCAT(p.nombre, ' ', COALESCE(p.apellidos, '')))";
    $med = $soloMed ? ' AND c.medico_id = ' . $soloMed : '';
    $hora = fn ($r) => fmt_fecha($r['fecha_cita']) . ' ' . substr((string) $r['hora'], 0, 5);

    $fuentes = [
        'cita_online' => function () use ($tid, $desde, $lim, $pac, $med, $B, $hora) {
            $st = db()->prepare("SELECT c.id, c.creado_en AS f, c.fecha AS fecha_cita, c.hora, c.motivo, $pac AS paciente FROM citas c JOIN pacientes p ON p.id = c.paciente_id
                                 WHERE c.consultorio_id = ? AND c.origen = 'online' AND c.creado_en >= ? $med ORDER BY c.creado_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s reservó una cita en línea'), $r['paciente']), $hora($r) . ($r['motivo'] ? ' · ' . $r['motivo'] : ''), "$B/citas/edit?id={$r['id']}"], $st->fetchAll());
        },
        'cita_confirma' => function () use ($tid, $desde, $lim, $pac, $med, $B, $hora) {
            $st = db()->prepare("SELECT c.id, c.confirmada_en AS f, c.fecha AS fecha_cita, c.hora, $pac AS paciente FROM citas c JOIN pacientes p ON p.id = c.paciente_id
                                 WHERE c.consultorio_id = ? AND c.confirmada_en >= ? $med ORDER BY c.confirmada_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s confirmó su cita'), $r['paciente']), $hora($r), "$B/citas/edit?id={$r['id']}"], $st->fetchAll());
        },
        'cita_cancela' => function () use ($tid, $desde, $lim, $pac, $med, $B, $hora) {
            $st = db()->prepare("SELECT c.id, c.cancelada_en AS f, c.fecha AS fecha_cita, c.hora, $pac AS paciente FROM citas c JOIN pacientes p ON p.id = c.paciente_id
                                 WHERE c.consultorio_id = ? AND c.cancelada_por = 'paciente' AND c.cancelada_en >= ? $med ORDER BY c.cancelada_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s canceló su cita'), $r['paciente']), $hora($r) . ' · ' . t('el horario quedó libre'), "$B/citas/edit?id={$r['id']}"], $st->fetchAll());
        },
        'paciente' => function () use ($tid, $desde, $lim, $pac, $B, $soloMed) {
            if ($soloMed) return [];
            $st = db()->prepare("SELECT p.id, p.creado_en AS f, $pac AS paciente, p.telefono FROM pacientes p
                                 WHERE p.consultorio_id = ? AND p.creado_en >= ? ORDER BY p.creado_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('Paciente nuevo: %s'), $r['paciente']), $r['telefono'] ? t('Tel.') . ' ' . $r['telefono'] : t('Expediente creado'), "$B/pacientes/ver?id={$r['id']}"], $st->fetchAll());
        },
        'resena' => function () use ($tid, $desde, $lim, $pac, $B, $soloMed) {
            $st = db()->prepare("SELECT r.respondida_en AS f, r.estrellas, r.comentario, $pac AS paciente FROM resenas r JOIN pacientes p ON p.id = r.paciente_id
                                 WHERE r.consultorio_id = ? AND r.respondida_en >= ? " . ($soloMed ? "AND r.medico_id = $soloMed " : '') . "ORDER BY r.respondida_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            // Una reseña de 3 ★ o menos pide atención: se dice en el título.
            return array_map(fn ($r) => [$r['f'], ((int) $r['estrellas'] <= 3 ? '⚠ ' : '') . sprintf(t('%s dejó una reseña de %d ★'), $r['paciente'], (int) $r['estrellas']), mb_strimwidth((string) $r['comentario'], 0, 90, '…'), "$B/resenas/index"], $st->fetchAll());
        },
        'cuestionario' => function () use ($tid, $desde, $lim, $pac, $B, $soloMed) {
            $st = db()->prepare("SELECT q.id, q.respondido_en AS f, q.nombre, $pac AS paciente FROM cuestionario_respuestas q JOIN pacientes p ON p.id = q.paciente_id
                                 " . ($soloMed ? 'JOIN citas c ON c.id = q.cita_id AND c.medico_id = ' . $soloMed : '') . "
                                 WHERE q.consultorio_id = ? AND q.respondido_en >= ? ORDER BY q.respondido_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s respondió su cuestionario'), $r['paciente']), $r['nombre'], "$B/cuestionarios/ver?id={$r['id']}"], $st->fetchAll());
        },
        'presupuesto' => function () use ($tid, $desde, $lim, $pac, $B, $soloMed) {
            if ($soloMed) return [];
            $st = db()->prepare("SELECT x.id, x.aceptado_en AS f, x.folio, x.total, $pac AS paciente FROM presupuestos x JOIN pacientes p ON p.id = x.paciente_id
                                 WHERE x.consultorio_id = ? AND x.aceptado_en >= ? ORDER BY x.aceptado_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s aceptó su presupuesto'), $r['paciente']), $r['folio'] . ' · ' . fmt_money($r['total']), "$B/presupuestos/ver?id={$r['id']}"], $st->fetchAll());
        },
        'pago' => function () use ($tid, $desde, $lim, $pac, $B, $soloMed) {
            if ($soloMed) return [];
            $o = [];
            $st = db()->prepare("SELECT x.id, g.creado_en AS f, g.monto, g.metodo, x.folio, $pac AS paciente FROM presupuesto_pagos g JOIN presupuestos x ON x.id = g.presupuesto_id JOIN pacientes p ON p.id = x.paciente_id
                                 WHERE g.consultorio_id = ? AND g.creado_en >= ? ORDER BY g.creado_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            foreach ($st as $r) $o[] = [$r['f'], sprintf(t('Abono de %s'), $r['paciente']), fmt_money($r['monto']) . ($r['metodo'] ? ' · ' . $r['metodo'] : '') . ' · ' . $r['folio'], "$B/presupuestos/ver?id={$r['id']}"];
            try {
                $st = db()->prepare("SELECT k.pagado_en AS f, k.monto, k.concepto, p.id AS pid, $pac AS paciente FROM cobros k JOIN pacientes p ON p.id = k.paciente_id
                                     WHERE k.consultorio_id = ? AND k.estado = 'pagado' AND k.pagado_en >= ? ORDER BY k.pagado_en DESC LIMIT $lim");
                $st->execute([$tid, $desde]);
                foreach ($st as $r) $o[] = [$r['f'], sprintf(t('%s pagó en línea'), $r['paciente']), fmt_money($r['monto']) . ' · ' . $r['concepto'], "$B/pacientes/ver?id={$r['pid']}"];
            } catch (Throwable $e) {}
            return $o;
        },
        'admision' => function () use ($tid, $desde, $lim, $B, $soloMed) {
            if ($soloMed) return [];
            $st = db()->prepare("SELECT a.creado_en AS f, a.paciente_nombre FROM admisiones a
                                 WHERE a.consultorio_id = ? AND a.origen = 'web' AND a.creado_en >= ? ORDER BY a.creado_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], t('Nueva solicitud de admisión'), $r['paciente_nombre'], "$B/admisiones/index"], $st->fetchAll());
        },
        /* ---- de la bitácora (auditoria) ---- */
        'cita_cambio' => function () use ($desde, $lim, $B) {
            $o = [];
            foreach (notif_bitacora(['portal_reagenda', 'cita_liberada_sin_pago'], $desde, $lim) as $r) {
                $o[] = $r['accion'] === 'portal_reagenda'
                    ? [$r['creado_en'], sprintf(t('%s reagendó su cita desde el portal'), $r['usuario_nombre'] ?: t('Un paciente')), t('Nueva fecha') . ': ' . $r['detalle'], "$B/citas/edit?id={$r['entidad_id']}"]
                    : [$r['creado_en'], t('Cita liberada: no se pagó a tiempo'), t('El horario reservado en línea quedó libre'), "$B/citas/edit?id={$r['entidad_id']}"];
            }
            return $o;
        },
        'portal' => function () use ($desde, $lim, $B, $soloMed) {
            if ($soloMed) return [];
            return array_map(fn ($r) => [$r['creado_en'],
                $r['accion'] === 'portal_autoregistro' ? sprintf(t('%s activó su portal del paciente'), $r['usuario_nombre'] ?: t('Un paciente')) : sprintf(t('%s entró a su portal'), $r['usuario_nombre'] ?: t('Un paciente')),
                $r['accion'] === 'portal_autoregistro' ? t('Ya puede ver sus citas, recetas y estudios') : t('Revisó sus citas, recetas o estudios'),
                "$B/pacientes/ver?id={$r['entidad_id']}"], notif_bitacora(['portal_autoregistro', 'portal_login'], $desde, $lim));
        },
        'estudios' => function () use ($desde, $lim, $B) {
            return array_map(fn ($r) => [$r['creado_en'],
                $r['accion'] === 'lab_orden_resultados' ? t('Resultados de laboratorio capturados') : t('Informe de imagen listo'),
                trim(($r['usuario_nombre'] ? t('Por') . ' ' . $r['usuario_nombre'] : '') . ($r['detalle'] ? ' · ' . $r['detalle'] : ''), ' ·'),
                $r['accion'] === 'lab_orden_resultados' ? "$B/laboratorio/ver?id={$r['entidad_id']}" : "$B/imagenologia/ver?id={$r['entidad_id']}"],
                notif_bitacora(['lab_orden_resultados', 'img_estudio_informe'], $desde, $lim));
        },
        'hosp' => function () use ($desde, $lim, $B, $soloMed) {
            if ($soloMed) return [];
            return array_map(fn ($r) => [$r['creado_en'], $r['accion'] === 'hosp_ingreso' ? t('Ingreso a internamiento') : t('Alta de internamiento'),
                trim((string) $r['detalle']) ?: ($r['usuario_nombre'] ? t('Por') . ' ' . $r['usuario_nombre'] : ''), "$B/hospitalizacion/index"],
                notif_bitacora(['hosp_ingreso', 'hosp_alta'], $desde, $lim));
        },
        'consentimiento' => function () use ($tid, $desde, $lim, $pac, $B, $soloMed) {
            $st = db()->prepare("SELECT x.id, x.creado_en AS f, x.titulo, $pac AS paciente FROM consentimientos x JOIN pacientes p ON p.id = x.paciente_id
                                 WHERE x.consultorio_id = ? AND x.firma_paciente IS NOT NULL AND x.creado_en >= ? " . ($soloMed ? "AND x.medico_id = $soloMed " : '') . "ORDER BY x.creado_en DESC LIMIT $lim");
            $st->execute([$tid, $desde]);
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s firmó un consentimiento'), $r['paciente']), $r['titulo'], "$B/consentimientos/ver?id={$r['id']}"], $st->fetchAll());
        },

        /* ---- avisos del día (estado actual, no eventos) ---- */
        'recordatorio' => function () use ($tid, $hoy0, $B, $soloMed) {
            $o = [];
            $man = date('Y-m-d', strtotime('+1 day'));
            $st = db()->prepare("SELECT COUNT(*) FROM citas c WHERE c.consultorio_id = ? AND c.fecha = ? AND c.estado = 'programada'" . ($soloMed ? " AND c.medico_id = $soloMed" : ''));
            $st->execute([$tid, $man]);
            if ($n = (int) $st->fetchColumn())
                $o[] = [$hoy0, sprintf($n === 1 ? t('%d cita de mañana sin confirmar') : t('%d citas de mañana sin confirmar'), $n), t('Confírmalas o mándales recordatorio'), "$B/citas/index?desde=$man&hasta=$man&estado=programada"];
            try {
                $st = db()->prepare("SELECT COUNT(*) FROM seguimientos WHERE consultorio_id = ? AND estado = 'pendiente' AND fecha_objetivo IS NOT NULL AND fecha_objetivo <= CURDATE()");
                $st->execute([$tid]);
                if (!$soloMed && $n = (int) $st->fetchColumn())
                    $o[] = [$hoy0, sprintf($n === 1 ? t('%d seguimiento pendiente para hoy') : t('%d seguimientos pendientes para hoy'), $n), t('Llamadas, mensajes o revisiones que tocan hoy'), "$B/crm/index"];
            } catch (Throwable $e) {}
            try {
                $st = db()->prepare("SELECT COUNT(*) FROM optica_trabajos WHERE consultorio_id = ? AND estado IN ('pedido','en_laboratorio') AND fecha_promesa IS NOT NULL AND fecha_promesa <= CURDATE()");
                $st->execute([$tid]);
                if (!$soloMed && $n = (int) $st->fetchColumn())
                    $o[] = [$hoy0, sprintf(t('%d trabajos de óptica con fecha de entrega vencida'), $n), t('Revisa con el laboratorio'), "$B/optica/index"];
            } catch (Throwable $e) {}
            return $o;
        },
        'cumple' => function () use ($tid, $hoy0, $pac, $B, $soloMed) {
            if ($soloMed) return [];
            $st = db()->prepare("SELECT p.id, $pac AS paciente, p.fecha_nacimiento FROM pacientes p WHERE p.consultorio_id = ?
                                 AND MONTH(p.fecha_nacimiento) = MONTH(CURDATE()) AND DAY(p.fecha_nacimiento) = DAY(CURDATE()) ORDER BY p.nombre LIMIT 20");
            $st->execute([$tid]);
            return array_map(fn ($r) => [$hoy0, sprintf(t('Hoy cumple años %s'), $r['paciente']),
                sprintf(t('%d años · mándale una felicitación'), (int) date('Y') - (int) substr((string) $r['fecha_nacimiento'], 0, 4)), "$B/pacientes/ver?id={$r['id']}"], $st->fetchAll());
        },
        'inventario' => function () use ($tid, $hoy0, $B, $esAdmin) {
            if (!$esAdmin) return [];
            $o = [];
            $st = db()->prepare("SELECT COUNT(*) FROM (SELECT p.id FROM productos p LEFT JOIN inventario_lotes l ON l.producto_id = p.id AND l.consultorio_id = p.consultorio_id
                                 WHERE p.consultorio_id = ? AND p.activo = 1 AND p.stock_minimo > 0 GROUP BY p.id, p.stock_minimo HAVING COALESCE(SUM(l.cantidad),0) <= p.stock_minimo) x");
            $st->execute([$tid]);
            if ($n = (int) $st->fetchColumn()) $o[] = [$hoy0, sprintf($n === 1 ? t('%d producto con existencia baja') : t('%d productos con existencia baja'), $n), t('Llegaron a su mínimo o menos'), "$B/inventario/index"];
            $st = db()->prepare("SELECT COUNT(*) FROM inventario_lotes WHERE consultorio_id = ? AND cantidad > 0 AND caducidad IS NOT NULL AND caducidad <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
            $st->execute([$tid]);
            if ($n = (int) $st->fetchColumn()) $o[] = [$hoy0, sprintf($n === 1 ? t('%d lote caduca en 30 días o menos') : t('%d lotes caducan en 30 días o menos'), $n), t('Úsalos primero o retíralos'), "$B/inventario/index"];
            return $o;
        },
        'cuenta' => function () use ($tid, $desde, $lim, $hoy0, $B, $esAdmin) {
            if (!$esAdmin) return [];
            $o = [];
            foreach (notif_bitacora(['login_fallido', '2fa_fallido', 'respaldo_error', 'cobro_error', 'cobro_reembolsado', 'firmar_fallido'], $desde, $lim) as $r) {
                $tit = ['login_fallido' => t('Intento de acceso fallido'), '2fa_fallido' => t('Código de verificación incorrecto'), 'respaldo_error' => t('Falló el respaldo automático'),
                        'cobro_error' => t('Error al procesar un pago en línea'), 'cobro_reembolsado' => t('Se reembolsó un pago en línea'), 'firmar_fallido' => t('Falló una firma electrónica')][$r['accion']];
                $o[] = [$r['creado_en'], $tit, trim(($r['detalle'] ?? '') . ($r['ip'] ? ' · IP ' . $r['ip'] : ''), ' ·'), "$B/auditoria/index"];
            }
            if ((tenant()['estado'] ?? '') === 'trial' && ($d = trial_dias_restantes()) !== null && $d >= 0 && $d <= 3) {
                $o[] = [$hoy0, $d === 0 ? t('Tu prueba gratis termina hoy') : sprintf(t('Tu prueba gratis termina en %d días'), $d), t('Elige tu plan para no perder el acceso'), "$B/pagos/index"];
            }
            try {
                require_once __DIR__ . '/creditos.php';
                foreach (['whatsapp' => [t('mensajes de WhatsApp'), '/mensajes/index'], 'timbre' => [t('timbres de facturación'), '/timbres/index']] as $rec => [$nom, $url]) {
                    $sd = credito_saldo($tid, $rec);
                    if (($sd['incluidos_mes'] > 0 || $sd['comprados'] > 0 || $sd['total'] > 0) && $sd['total'] <= 10)
                        $o[] = [$hoy0, sprintf(t('Te quedan %d %s'), $sd['total'], $nom), t('Compra un paquete para no quedarte sin ellos'), $B . $url];
                }
            } catch (Throwable $e) {}
            return $o;
        },
    ];

    foreach ($fuentes as $k => $fn) {
        if ($tipo && $tipo !== $k) continue;
        if ($campana && in_array($k, NOTIF_SOLO_PAGINA, true)) continue;
        try {
            foreach ($fn() as [$f, $tit, $det, $url]) {
                if ($f && $f >= $desde && $f <= date('Y-m-d H:i:s')) $out[] = ['tipo' => $k, 'titulo' => $tit, 'detalle' => (string) $det, 'fecha' => (string) $f, 'url' => $url];
            }
        } catch (Throwable $e) { /* módulo no instalado en este consultorio */ }
    }
    usort($out, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));
    return array_slice($out, 0, $lim);
}

/** Filas de la bitácora del consultorio con esas acciones. */
function notif_bitacora(array $acciones, string $desde, int $lim): array
{
    $in = implode(',', array_fill(0, count($acciones), '?'));
    $st = db()->prepare("SELECT accion, entidad_id, detalle, usuario_nombre, ip, creado_en FROM auditoria
                         WHERE consultorio_id = ? AND accion IN ($in) AND creado_en >= ? ORDER BY creado_en DESC LIMIT " . max(1, min(200, $lim)));
    $st->execute(array_merge([tenant_id()], $acciones, [$desde]));
    return $st->fetchAll();
}

/** Desde cuándo el usuario no ha visto notificaciones (al primer uso: hace 7 días). */
function notif_visto_en(): string
{
    asegurar_notificaciones();
    $uid = (int) (current_user()['id'] ?? 0);
    try {
        $st = db()->prepare('SELECT visto_en FROM notificaciones_vistas WHERE usuario_id = ?');
        $st->execute([$uid]);
        if ($v = $st->fetchColumn()) return (string) $v;
    } catch (Throwable $e) {}
    return date('Y-m-d H:i:s', strtotime('-7 days'));
}

/** Cuántas no ha visto (máx. 99). Se guarda 60 s en la sesión para no consultar en cada página. */
function notif_no_leidas(bool $fresco = false): int
{
    $k = 'notif_n_' . tenant_id();
    $c = $_SESSION[$k] ?? null;
    if (!$fresco && $c && $c['t'] > time() - 60) return (int) $c['n'];
    $n = count(notif_eventos(99, null, notif_visto_en(), true));
    $_SESSION[$k] = ['n' => $n, 't' => time()];
    return $n;
}

function notif_marcar_vistas(): void
{
    asegurar_notificaciones();
    $u = current_user();
    if (!$u || empty($u['id'])) return;
    db()->prepare('INSERT INTO notificaciones_vistas (usuario_id, consultorio_id, visto_en) VALUES (?,?,NOW())
                   ON DUPLICATE KEY UPDATE visto_en = NOW(), consultorio_id = VALUES(consultorio_id)')
        ->execute([(int) $u['id'], tenant_id()]);
    $_SESSION['notif_n_' . tenant_id()] = ['n' => 0, 't' => time()];
}

/** "hace 5 min", "hace 3 h", "ayer", o la fecha. */
function notif_hace(string $f): string
{
    $s = time() - strtotime($f);
    if ($s < 60) return t('hace un momento');
    if ($s < 3600) return sprintf(t('hace %d min'), intdiv($s, 60));
    if ($s < 86400) return sprintf(t('hace %d h'), intdiv($s, 3600));
    if ($s < 172800) return t('ayer');
    return fmt_fecha(substr($f, 0, 10));
}
