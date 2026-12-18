<?php
/**
 * Notificaciones del consultorio: lo que pasó sin que nadie del equipo lo
 * hiciera desde el panel (o que conviene saber): citas reservadas en línea,
 * confirmadas o canceladas por el paciente, pacientes nuevos, reseñas,
 * cuestionarios previos respondidos, presupuestos aceptados, abonos, pagos en
 * línea y solicitudes de admisión.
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
    ];
}

/**
 * Eventos recientes, del más nuevo al más viejo.
 * @return array<int, array{tipo:string, titulo:string, detalle:string, fecha:string, url:string}>
 */
function notif_eventos(int $limite = 40, ?string $tipo = null, ?string $desde = null): array
{
    $tid = tenant_id();
    $u = current_user() ?? [];
    $soloMed = ($u['rol'] ?? '') === 'medico' ? (int) $u['id'] : 0;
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
            return array_map(fn ($r) => [$r['f'], sprintf(t('%s dejó una reseña de %d ★'), $r['paciente'], (int) $r['estrellas']), mb_strimwidth((string) $r['comentario'], 0, 90, '…'), "$B/resenas/index"], $st->fetchAll());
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
    ];

    foreach ($fuentes as $k => $fn) {
        if ($tipo && $tipo !== $k) continue;
        try {
            foreach ($fn() as [$f, $tit, $det, $url]) {
                if ($f) $out[] = ['tipo' => $k, 'titulo' => $tit, 'detalle' => (string) $det, 'fecha' => (string) $f, 'url' => $url];
            }
        } catch (Throwable $e) { /* módulo no instalado en este consultorio */ }
    }
    usort($out, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));
    return array_slice($out, 0, $lim);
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
    $n = count(notif_eventos(99, null, notif_visto_en()));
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
