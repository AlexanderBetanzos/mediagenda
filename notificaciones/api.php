<?php
/**
 * Notificaciones para el menú de la campana (JSON).
 *   GET  → {n, items:[{tipo, titulo, detalle, hace, url, nueva, icono, color}]}
 *   POST accion=vistas → marca todo como visto.
 */
require_once __DIR__ . '/../includes/notificaciones.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['accion'] ?? '') === 'vistas') notif_marcar_vistas();
    echo json_encode(['ok' => true]);
    exit;
}

$visto = notif_visto_en();
$tipos = notif_tipos();
$items = [];
foreach (notif_eventos(8, null, null, true) as $ev) {
    [, $ic, $col] = $tipos[$ev['tipo']];
    $items[] = ['tipo' => $ev['tipo'], 'titulo' => $ev['titulo'], 'detalle' => $ev['detalle'], 'hace' => notif_hace($ev['fecha']),
                'url' => $ev['url'], 'nueva' => $ev['fecha'] > $visto, 'icono' => $ic, 'color' => $col];
}
echo json_encode(['n' => notif_no_leidas(true), 'items' => $items], JSON_UNESCAPED_UNICODE);
