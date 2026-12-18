<?php
/**
 * /demo-dental — Recorrido visual público de un consultorio dental, SIN
 * registrarse ni iniciar sesión. Diez escenas de "un día en tu consultorio"
 * con pantallas de ejemplo (HTML/CSS/SVG propios) y datos ficticios, los
 * mismos del consultorio demo dental (platform/_demo_dental.php).
 * Todo va marcado DEMO; nada es un testimonio ni una cifra real.
 * Avanza solo cada 9 s, con flechas del teclado o tocando cada paso.
 * /demo-dental#paso-N abre directo la escena N (en pausa).
 */
require_once __DIR__ . '/includes/functions.php';
tenant_override(1);                 // marca pública del producto
$marca = marca_nombre();
tenant_override(null, true);
track_pageview('publico');

$registro = BASE_URL . '/auth/registro?giro=dental';
$wa = 'https://wa.me/' . SOPORTE_WHATSAPP . '?text=' . rawurlencode('Hola, vi el recorrido dental y quiero más información.');
$dias = trial_dias_oferta();

/* ---------- Odontograma de ejemplo (Ana Torres Vega) ---------- */
// Estado por cara: c = caries, o = obturado, p = planeado, r = realizado. Diente completo: aus, imp-plan, corona.
$odo = [
    16 => ['O' => 'r'], 26 => ['O' => 'p', 'M' => 'p'], 36 => ['O' => 'o'], 25 => ['D' => 'c'],
    46 => 'imp', 18 => 'aus', 28 => 'aus', 38 => 'aus', 48 => 'aus', 11 => 'corona',
];
function demo_diente(int $n, $m): string
{
    $sup = $n < 30;
    $mesDer = in_array(intdiv($n, 10), [1, 4], true);
    $caras = ['top' => $sup ? 'V' : 'L', 'bot' => $sup ? 'L' : 'V', 'izq' => $mesDer ? 'D' : 'M', 'der' => $mesDer ? 'M' : 'D', 'cen' => 'O'];
    $pol = ['top' => '0,0 40,0 28,12 12,12', 'bot' => '0,40 40,40 28,28 12,28', 'izq' => '0,0 12,12 12,28 0,40', 'der' => '40,0 28,12 28,28 40,40'];
    $fill = fn ($s) => ['c' => '#ef4444', 'o' => '#3b82f6', 'p' => 'url(#hp)', 'r' => 'url(#hr)'][$s] ?? '#fff';
    $cara = is_array($m) ? $m : [];
    $svg = '<svg viewBox="-2 -2 44 44" class="dd-t">';
    foreach ($pol as $k => $pts) $svg .= '<polygon points="' . $pts . '" fill="' . $fill($cara[$caras[$k]] ?? '') . '"/>';
    $svg .= '<rect x="12" y="12" width="16" height="16" fill="' . $fill($cara['O'] ?? '') . '"/>';
    if ($m === 'aus') $svg .= '<path d="M2 2 38 38M38 2 2 38" stroke="#64748b" stroke-width="3"/>';
    if ($m === 'imp') $svg .= '<path d="M2 2 38 38M38 2 2 38" stroke="#94a3b8" stroke-width="2"/><circle cx="20" cy="20" r="17" fill="none" stroke="#ef4444" stroke-width="3" stroke-dasharray="5 3"/>';
    if ($m === 'corona') $svg .= '<circle cx="20" cy="20" r="18" fill="none" stroke="#f59e0b" stroke-width="3.5"/>';
    return $svg . '</svg><span>' . $n . '</span>';
}
$filaSup = [18, 17, 16, 15, 14, 13, 12, 11, 21, 22, 23, 24, 25, 26, 27, 28];
$filaInf = [48, 47, 46, 45, 44, 43, 42, 41, 31, 32, 33, 34, 35, 36, 37, 38];

/* ---------- Escenas ---------- */
$escenas = [
    ['agenda', 'bi-calendar-week', '8:45 a. m.', 'Tu agenda del día', 'Cada odontólogo con su agenda y sus horarios. De un vistazo sabes quién confirmó, quién ya llegó y qué sigue.',
        ['Colores por estado: programada, confirmada, en sala, atendida', 'Una agenda por odontólogo o por sillón', 'Arrastra una cita para reagendarla']],
    ['whatsapp', 'bi-whatsapp', 'Un día antes', 'Recordatorios que confirman solos', 'El paciente recibe su recordatorio por WhatsApp o correo con un enlace para confirmar. Su cita cambia a "Confirmada" sin que recepción llame.',
        ['Recordatorio un día y unas horas antes', 'Confirmar o pedir cambio con un clic', 'Menos sillones vacíos']],
    ['ficha', 'bi-person-vcard', '9:00 a. m.', 'Llega el paciente: su ficha completa', 'Antes de sentarlo en el sillón ves lo importante: alertas médicas, plan pendiente, saldo y su última visita.',
        ['Alerta roja "Antes de atender" (alergias, anticoagulantes, diabetes…)', 'Plan de tratamiento pendiente con su avance', 'Saldo del presupuesto a la vista']],
    ['historia', 'bi-clipboard2-pulse', '9:05 a. m.', 'Historia clínica odontológica', 'Antecedentes de riesgo, hábitos, higiene, ATM, tejidos blandos y oclusión, en un formulario hecho para dentistas.',
        ['Riesgos que cambian la conducta en el sillón', 'Clase de Angle, overjet y overbite', 'Índice de placa y riesgo de caries']],
    ['carta', 'bi-emoji-smile', '9:10 a. m.', 'Carta dental por caras', 'Marcas lo que el paciente ya trae, lo que hay que hacer y lo que ya hiciste, cara por cara. Cada guardado queda en el historial.',
        ['Existente, Planeado y Realizado en capas separadas', 'Caries, obturaciones, coronas, endodoncias, ausentes, implantes', 'Notas por diente e historial de cambios']],
    ['plan', 'bi-file-earmark-text', '9:20 a. m.', 'Del odontograma al presupuesto', 'Lo planeado se convierte en presupuesto con folio y los precios de tu catálogo. Lo imprimes o se lo mandas al paciente.',
        ['Un clic: "Presupuestar" desde la carta dental', 'Vigencia, descuento y estado (propuesto, aceptado…)', 'Cada tratamiento se marca realizado al hacerlo']],
    ['perio', 'bi-rulers', '10:00 a. m.', 'Periodontograma', 'Sondaje en 6 sitios por diente con avance automático. Calcula los índices solo y los compara con la revisión anterior.',
        ['Profundidad, margen, sangrado y placa por sitio', 'Movilidad y furca', 'Sangrado, placa y bolsas ≥ 4 mm al instante']],
    ['evolucion', 'bi-journal-medical', '11:30 a. m.', 'Nota de evolución', 'Registras el procedimiento con pieza, anestesia, cartuchos y materiales. Si estaba planeado, la carta dental se actualiza sola.',
        ['Catálogo de procedimientos dentales', 'Indicaciones y próxima cita', 'Receta con tu membrete y código QR']],
    ['cobro', 'bi-cash-coin', '11:45 a. m.', 'Cobro y abonos', 'El paciente abona a su plan de tratamiento. Siempre sabes cuánto lleva pagado y cuánto le falta.',
        ['Efectivo, tarjeta o transferencia', 'Abonos ligados al presupuesto', 'Corte de caja por persona al final del día']],
    ['web', 'bi-globe2', 'Todo el día', 'Tu página y citas en línea', 'Tu consultorio tiene su propia página donde los pacientes ven tus servicios y reservan solos, a cualquier hora.',
        ['Horarios reales de cada odontólogo', 'Reseñas de tus pacientes', 'Las citas llegan directo a tu agenda']],
];
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recorrido: un día en tu consultorio dental · <?= e($marca) ?></title>
    <meta name="description" content="Mira cómo funciona <?= e($marca) ?> en un consultorio dental, sin registrarte: agenda, carta dental, presupuestos, periodontograma y cobros con datos de ejemplo.">
    <link rel="canonical" href="<?= e(url_absoluta('/demo-dental')) ?>">
    <meta property="og:title" content="Un día en tu consultorio dental · <?= e($marca) ?>">
    <meta property="og:description" content="Recorrido visual sin registro: agenda, carta dental, presupuestos y cobros.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <?= function_exists('meta_pixel_head') ? meta_pixel_head() : '' ?>
<style>
:root{--b:#0f8dbf;--bd:#0b6e96;--bl:#e6f4fa;--ink:#0f1d2b;--mut:#5b6b7c;--line:#e6ecf2;--bg:#f6f9fc;--ok:#16a34a;--red:#dc2626;--amb:#f59e0b}
*{box-sizing:border-box}
body{margin:0;font-family:Inter,system-ui,sans-serif;color:var(--ink);background:var(--bg);font-size:15px;line-height:1.55}
a{color:var(--b)}
.top{position:sticky;top:0;z-index:10;background:rgba(255,255,255,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
.top .in{max-width:1240px;margin:0 auto;padding:10px 20px;display:flex;align-items:center;gap:14px}
.logo{font-weight:800;color:var(--b);text-decoration:none;font-size:1.1rem}
.logo small{color:var(--mut);font-weight:600}
.top .sp{flex:1}
.btn{display:inline-flex;align-items:center;gap:8px;border-radius:999px;padding:10px 18px;font-weight:650;text-decoration:none;border:1px solid transparent;cursor:pointer;font:inherit;font-weight:650}
.btn-f{background:var(--b);color:#fff}.btn-f:hover{background:var(--bd);color:#fff}
.btn-g{background:#fff;color:var(--ink);border-color:var(--line)}
.hero{max-width:1240px;margin:0 auto;padding:34px 20px 8px;text-align:center}
.eye{display:inline-flex;gap:6px;align-items:center;font-size:.75rem;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--b);background:var(--bl);padding:6px 12px;border-radius:999px}
h1{font-size:clamp(1.8rem,3.6vw,2.7rem);letter-spacing:-.035em;line-height:1.1;margin:14px 0 8px;font-weight:800}
h1 em{font-style:normal;color:var(--b)}
.hero p{color:var(--mut);max-width:680px;margin:0 auto}
.aviso{display:inline-flex;gap:6px;align-items:center;margin-top:12px;font-size:.82rem;color:var(--mut);background:#fff;border:1px dashed #cbd5e1;border-radius:999px;padding:4px 12px}
.tour{max-width:1240px;margin:20px auto 0;padding:0 20px 30px;display:grid;grid-template-columns:300px 1fr;gap:22px;align-items:start}
.pasos{background:#fff;border:1px solid var(--line);border-radius:18px;padding:10px;position:sticky;top:76px}
.paso{display:flex;gap:10px;align-items:center;width:100%;border:0;background:none;text-align:left;padding:9px 10px;border-radius:12px;cursor:pointer;font:inherit;color:var(--mut)}
.paso:hover{background:var(--bg)}
.paso .ic{flex:none;width:34px;height:34px;border-radius:10px;background:var(--bg);display:flex;align-items:center;justify-content:center;font-size:1rem;color:var(--mut)}
.paso b{display:block;color:var(--ink);font-size:.9rem;font-weight:600}
.paso small{font-size:.74rem}
.paso.on{background:var(--bl)}.paso.on .ic{background:var(--b);color:#fff}.paso.on b{color:var(--bd)}
.paso.vis .ic{color:var(--b)}
.stage{min-width:0}
.esc{display:none;animation:ent .5s cubic-bezier(.22,1,.36,1)}
.esc.on{display:block}
@keyframes ent{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}
.esc-h{display:flex;gap:14px;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;margin-bottom:12px}
.esc-h .hr{font-size:.78rem;font-weight:700;color:var(--b);letter-spacing:.08em;text-transform:uppercase}
.esc-h h2{margin:2px 0 4px;font-size:1.55rem;letter-spacing:-.03em}
.esc-h p{margin:0;color:var(--mut);max-width:640px}
.win{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:0 20px 50px rgba(15,30,60,.10);overflow:hidden}
.win-bar{display:flex;align-items:center;gap:6px;padding:9px 14px;border-bottom:1px solid var(--line);background:#fbfcfe}
.win-bar i{width:10px;height:10px;border-radius:50%;background:#e2e8f0;display:inline-block}
.win-bar .url{margin-left:10px;font-size:.75rem;color:var(--mut);background:var(--bg);border-radius:6px;padding:2px 10px}
.win-bar .demo{margin-left:auto;font-size:.68rem;font-weight:800;letter-spacing:.1em;color:var(--bd);background:var(--bl);border-radius:999px;padding:2px 9px}
.win-in{display:grid;grid-template-columns:170px 1fr;min-height:430px}
.side{background:#0f1d2b;color:#cbd5e1;padding:14px 10px;font-size:.8rem}
.side .m{display:flex;gap:8px;align-items:center;padding:7px 9px;border-radius:8px}
.side .m.on{background:rgba(15,141,191,.25);color:#fff}
.side .br{color:#fff;font-weight:700;padding:2px 9px 12px;font-size:.85rem}
.main{padding:16px 18px;min-width:0;background:#fff}
.bul{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
.bul span{display:inline-flex;gap:6px;align-items:center;background:#fff;border:1px solid var(--line);border-radius:999px;padding:5px 12px;font-size:.84rem}
.bul .bi{color:var(--ok)}
.nav{display:flex;align-items:center;gap:10px;margin-top:14px}
.prog{flex:1;height:4px;background:var(--line);border-radius:4px;overflow:hidden}
.prog span{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--b),#5eead4)}
.nav button{border:1px solid var(--line);background:#fff;border-radius:999px;width:38px;height:38px;cursor:pointer;font-size:1rem}
/* piezas de UI */
.h{font-weight:700;font-size:1rem;margin:0 0 10px;display:flex;align-items:center;gap:8px}
.chip{font-size:.7rem;font-weight:700;border-radius:999px;padding:2px 9px;white-space:nowrap}
.c-ok{background:#dcfce7;color:#166534}.c-b{background:#dbeafe;color:#1e40af}.c-g{background:#f1f5f9;color:#475569}.c-a{background:#fef3c7;color:#92400e}.c-r{background:#fee2e2;color:#991b1b}.c-t{background:#ccfbf1;color:#115e59}
.tbl{width:100%;border-collapse:collapse;font-size:.83rem}
.tbl th{text-align:left;font-size:.7rem;text-transform:uppercase;letter-spacing:.06em;color:var(--mut);padding:6px 8px;border-bottom:1px solid var(--line)}
.tbl td{padding:8px;border-bottom:1px solid #f1f5f9;vertical-align:middle}
.cols{display:grid;grid-template-columns:repeat(2,1fr);gap:12px}
.box{border:1px solid var(--line);border-radius:12px;padding:12px}
.box .k{font-size:.72rem;color:var(--mut);text-transform:uppercase;letter-spacing:.06em;font-weight:700}
.box .v{font-size:1.35rem;font-weight:800;letter-spacing:-.02em}
.alert{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:12px;padding:10px 12px;font-size:.84rem;display:flex;gap:10px}
.alert .bi{font-size:1.2rem}
.av{width:44px;height:44px;border-radius:50%;background:var(--bl);color:var(--bd);display:flex;align-items:center;justify-content:center;font-weight:800}
.bar{height:8px;background:var(--line);border-radius:8px;overflow:hidden}.bar span{display:block;height:100%;background:var(--ok)}
/* odontograma */
.odo{display:grid;grid-template-columns:repeat(16,1fr);gap:3px;margin:4px 0}
.odo div{text-align:center;font-size:.62rem;color:var(--mut)}
.dd-t{width:100%;display:block;stroke:#94a3b8;stroke-width:1}
.odo .sep{border-top:1px dashed var(--line);grid-column:1/-1;margin:4px 0}
.leg{display:flex;flex-wrap:wrap;gap:12px;font-size:.75rem;color:var(--mut);margin-top:8px}
.leg i{display:inline-block;width:12px;height:12px;border-radius:3px;margin-right:4px;vertical-align:-2px;border:1px solid #cbd5e1}
/* whatsapp */
.phone{width:270px;margin:0 auto;border:9px solid #0f172a;border-radius:34px;background:#e5ddd5;overflow:hidden}
.phone .wh{background:#075e54;color:#fff;padding:10px 12px;font-size:.82rem;display:flex;gap:8px;align-items:center}
.msg{background:#fff;border-radius:10px;margin:10px;padding:9px 11px;font-size:.8rem;box-shadow:0 1px 1px rgba(0,0,0,.1);max-width:85%}
.msg.me{background:#dcf8c6;margin-left:auto}
.msg .bt{display:block;text-align:center;color:#0ea5e9;border-top:1px solid #eee;margin-top:6px;padding-top:6px;font-weight:600}
/* perio */
.pg{display:grid;grid-template-columns:repeat(8,1fr);gap:6px;align-items:end;height:120px;border-bottom:1px solid var(--line);padding:0 4px}
.pg .t{display:flex;gap:2px;align-items:flex-end;height:100%}
.pg .t span{flex:1;border-radius:3px 3px 0 0;background:#93c5fd;position:relative}
.pg .t span.w{background:#f59e0b}.pg .t span.x{background:#dc2626}
.pg .t span.s:after{content:"";position:absolute;top:-6px;left:50%;width:5px;height:5px;margin-left:-2.5px;border-radius:50%;background:#dc2626}
.pgl{display:grid;grid-template-columns:repeat(8,1fr);gap:6px;text-align:center;font-size:.7rem;color:var(--mut);margin-top:3px}
/* web */
.web-h{background:linear-gradient(120deg,#0b6e96,#0ea5a4);color:#fff;border-radius:12px;padding:18px}
.web-h h3{margin:0 0 4px;font-size:1.25rem}
.slots{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
.slots span{border:1px solid var(--line);border-radius:8px;padding:5px 10px;font-size:.8rem}
.slots span.on{background:var(--b);color:#fff;border-color:var(--b)}
.fin{max-width:1240px;margin:10px auto 50px;padding:0 20px}
.fin .cta{background:linear-gradient(125deg,#070f5c,#0a1690 55%,#0f8dbf);color:#fff;border-radius:24px;padding:34px;display:grid;grid-template-columns:1fr auto;gap:20px;align-items:center}
.fin h2{margin:0 0 6px;font-size:1.7rem;letter-spacing:-.03em}
.fin p{margin:0;opacity:.85}
.fin .acts{display:flex;gap:10px;flex-wrap:wrap}
.fin .btn-g{background:rgba(255,255,255,.1);color:#fff;border-color:rgba(255,255,255,.3)}
.fin .btn-y{background:#ffd200;color:#070f5c}
@media (max-width:960px){.tour{grid-template-columns:1fr}.pasos{position:static;display:flex;overflow-x:auto;gap:4px}.paso{flex:none;width:auto}.paso small{display:none}.win-in{grid-template-columns:1fr}.side{display:none}.fin .cta{grid-template-columns:1fr}}
@media (max-width:640px){.cols{grid-template-columns:1fr}.odo{gap:1px}.odo div{font-size:.5rem}.tbl .hm{display:none}}
</style>
</head>
<body>
<div class="top"><div class="in">
    <a class="logo" href="<?= BASE_URL ?>/dentistas"><i class="bi bi-heart-pulse-fill"></i> <?= e($marca) ?> <small>· Recorrido dental</small></a>
    <span class="sp"></span>
    <a class="btn btn-g" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> <span>Preguntar</span></a>
    <a class="btn btn-f" href="<?= e($registro) ?>"><i class="bi bi-rocket-takeoff"></i> Prueba gratis</a>
</div></div>

<header class="hero">
    <span class="eye"><i class="bi bi-play-circle"></i> Recorrido sin registro</span>
    <h1>Un día en tu <em>consultorio dental</em></h1>
    <p>Mira, paso a paso, cómo se ve <?= e($marca) ?> desde que abres la agenda hasta que cobras el último abono. Avanza solo; también puedes tocar cada paso o usar las flechas.</p>
    <span class="aviso"><i class="bi bi-info-circle"></i> Pantallas de ejemplo con datos ficticios</span>
</header>

<div class="tour">
    <nav class="pasos" aria-label="Pasos del recorrido">
        <?php foreach ($escenas as $i => [$k, $ic, $hora, $tit]): ?>
        <button type="button" class="paso<?= $i ? '' : ' on' ?>" data-i="<?= $i ?>"><span class="ic"><i class="bi <?= $ic ?>"></i></span><span><b><?= e($tit) ?></b><small><?= e($hora) ?></small></span></button>
        <?php endforeach; ?>
    </nav>

    <div class="stage">
    <?php foreach ($escenas as $i => [$k, $ic, $hora, $tit, $desc, $bul]): ?>
    <section class="esc<?= $i ? '' : ' on' ?>" data-i="<?= $i ?>">
        <div class="esc-h"><div><div class="hr"><?= $i + 1 ?> de <?= count($escenas) ?> · <?= e($hora) ?></div><h2><?= e($tit) ?></h2><p><?= e($desc) ?></p></div></div>
        <div class="win">
            <div class="win-bar"><i></i><i></i><i></i><span class="url">Clínica Dental Demo</span><span class="demo">DEMO</span></div>
            <div class="win-in">
                <div class="side">
                    <div class="br"><i class="bi bi-emoji-smile"></i> Clínica Dental Demo</div>
                    <?php foreach ([['agenda', 'bi-calendar-week', 'Citas'], ['ficha', 'bi-people', 'Pacientes'], ['carta', 'bi-emoji-smile', 'Carta dental'], ['plan', 'bi-file-earmark-text', 'Presupuestos'], ['cobro', 'bi-receipt', 'Cobros'], ['web', 'bi-globe2', 'Mi página']] as [$mk, $mi, $mn]):
                        $on = $mk === $k || ($mk === 'ficha' && in_array($k, ['historia', 'perio', 'evolucion'], true)) || ($mk === 'agenda' && $k === 'whatsapp'); ?>
                    <div class="m<?= $on ? ' on' : '' ?>"><i class="bi <?= $mi ?>"></i> <?= $mn ?></div>
                    <?php endforeach; ?>
                </div>
                <div class="main">
                <?php if ($k === 'agenda'): ?>
                    <div class="h"><i class="bi bi-calendar-week"></i> Agenda de hoy <span class="chip c-g ms">10 citas</span></div>
                    <table class="tbl">
                        <tr><th>Hora</th><th>Paciente</th><th class="hm">Motivo</th><th class="hm">Odontólogo</th><th>Estado</th></tr>
                        <?php foreach ([['09:00', 'Ana Torres Vega', 'Resina en molar', 'Dra. Salinas', 'En consulta', 'c-t'], ['09:30', 'Juan Pérez Soto', 'Dolor de muela', 'Dra. Salinas', 'En sala', 'c-a'],
                                        ['10:00', 'María González Ruiz', 'Ajuste de brackets', 'Dr. Cortés', 'Confirmada', 'c-b'], ['10:30', 'Carlos Ramírez Luna', 'Raspado y alisado', 'Dra. Salinas', 'Confirmada', 'c-b'],
                                        ['11:00', 'Lucía Hernández Mora', 'Limpieza dental', 'Dra. Salinas', 'Programada', 'c-g'], ['12:00', 'Sofía Martínez Cruz', 'Selladores', 'Dr. Cortés', 'Programada', 'c-g'],
                                        ['13:00', 'Valeria Ortiz Silva', 'Blanqueamiento', 'Dra. Salinas', 'Programada', 'c-g']] as [$h, $p, $mo, $od, $es, $cl]): ?>
                        <tr><td><b><?= $h ?></b></td><td><?= $p ?></td><td class="hm"><?= $mo ?></td><td class="hm"><?= $od ?></td><td><span class="chip <?= $cl ?>"><?= $es ?></span></td></tr>
                        <?php endforeach; ?>
                    </table>
                <?php elseif ($k === 'whatsapp'): ?>
                    <div class="cols" style="align-items:center">
                        <div class="phone">
                            <div class="wh"><i class="bi bi-person-circle"></i> Clínica Dental Demo</div>
                            <div class="msg">Hola <b>María</b> 👋 Te recordamos tu cita de <b>Ajuste de brackets</b> mañana a las <b>10:00</b> con el Dr. Cortés.<span class="bt">✅ Confirmar asistencia</span><span class="bt">📅 Pedir cambio</span></div>
                            <div class="msg me">Confirmo, ahí estaré 🙌</div>
                            <div class="msg">¡Gracias! Tu cita quedó <b>confirmada</b>.</div>
                        </div>
                        <div>
                            <div class="h"><i class="bi bi-bell"></i> En tu agenda</div>
                            <div class="box" style="margin-bottom:10px"><div class="k">10:00 · María González Ruiz</div><div style="margin-top:6px"><span class="chip c-g">Programada</span> <i class="bi bi-arrow-right"></i> <span class="chip c-b">Confirmada</span></div></div>
                            <p style="color:var(--mut);font-size:.85rem;margin:0">Nadie tuvo que llamar: el paciente confirmó desde el enlace del recordatorio y la cita cambió sola.</p>
                        </div>
                    </div>
                <?php elseif ($k === 'ficha'): ?>
                    <div style="display:flex;gap:12px;align-items:center;margin-bottom:12px"><span class="av">AT</span><div><b>Ana Torres Vega</b><div style="font-size:.8rem;color:var(--mut)">38 años · Mujer · Paciente dental</div></div><span class="chip c-ok" style="margin-left:auto">Al corriente</span></div>
                    <div class="alert"><i class="bi bi-exclamation-octagon-fill"></i><div><b>Antes de atender</b><br>Alergia a <b>penicilina</b> · Apretamiento (usa guarda nocturna)</div></div>
                    <div class="cols" style="margin-top:12px">
                        <div class="box"><div class="k">Plan de tratamiento</div><div class="v">1 de 3</div><div class="bar"><span style="width:33%"></span></div><div style="font-size:.78rem;color:var(--mut);margin-top:5px">Siguiente: resina 26 (O, M)</div></div>
                        <div class="box"><div class="k">Saldo del plan</div><div class="v">$11,400</div><div style="font-size:.78rem;color:var(--mut)">Abonado $5,900 de $17,300</div></div>
                        <div class="box"><div class="k">Riesgo de caries</div><div class="v" style="color:var(--red)">Alto</div><div style="font-size:.78rem;color:var(--mut)">Placa 35 %</div></div>
                        <div class="box"><div class="k">Última visita</div><div class="v" style="font-size:1.05rem">Hace 7 días</div><div style="font-size:.78rem;color:var(--mut)">Resina 16 (O) · Dra. Salinas</div></div>
                    </div>
                <?php elseif ($k === 'historia'): ?>
                    <div class="h"><i class="bi bi-clipboard2-pulse"></i> Historia clínica · Carlos Ramírez Luna</div>
                    <div class="cols">
                        <div class="box"><div class="k">Antecedentes de riesgo</div><div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap"><span class="chip c-r">Diabetes</span><span class="chip c-r">Tabaquismo</span></div><div style="font-size:.8rem;color:var(--mut);margin-top:6px">Metformina 850 mg · HbA1c 7.4 %</div></div>
                        <div class="box"><div class="k">Hábitos e higiene</div><div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap"><span class="chip c-a">Bruxismo</span><span class="chip c-g">Cepillado 1 al día</span><span class="chip c-g">Hilo: nunca</span></div></div>
                        <div class="box"><div class="k">Oclusión</div><table class="tbl" style="margin-top:4px"><tr><td>Molar der / izq</td><td><b>II / II</b></td></tr><tr><td>Overjet / overbite</td><td><b>4 / 1 mm</b></td></tr></table></div>
                        <div class="box"><div class="k">ATM y tejidos</div><div style="font-size:.84rem;margin-top:6px">Chasquido en ATM derecha · apertura 40 mm<br>Encía inflamada generalizada</div><div style="margin-top:6px"><span class="chip c-r">Riesgo de caries: Alto</span></div></div>
                    </div>
                <?php elseif ($k === 'carta'): ?>
                    <div class="h"><i class="bi bi-emoji-smile"></i> Carta dental · Ana Torres Vega <span class="chip c-g">Ver: todas las capas</span></div>
                    <svg width="0" height="0" style="position:absolute"><defs>
                        <pattern id="hp" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect width="6" height="6" fill="#fee2e2"/><line x1="0" y1="0" x2="0" y2="6" stroke="#ef4444" stroke-width="3"/></pattern>
                        <pattern id="hr" width="6" height="6" patternUnits="userSpaceOnUse"><rect width="6" height="6" fill="#bfdbfe"/><circle cx="3" cy="3" r="1.4" fill="#1d4ed8"/></pattern>
                    </defs></svg>
                    <div class="odo">
                        <?php foreach ($filaSup as $n): ?><div><?= demo_diente($n, $odo[$n] ?? null) ?></div><?php endforeach; ?>
                        <div class="sep"></div>
                        <?php foreach ($filaInf as $n): ?><div><?= demo_diente($n, $odo[$n] ?? null) ?></div><?php endforeach; ?>
                    </div>
                    <div class="leg"><span><i style="background:#ef4444"></i>Caries</span><span><i style="background:#3b82f6"></i>Obturado</span><span><i style="background:repeating-linear-gradient(45deg,#ef4444 0 3px,#fee2e2 3px 6px)"></i>Planeado</span><span><i style="background:radial-gradient(#1d4ed8 30%,#bfdbfe 35%);background-size:6px 6px"></i>Realizado</span><span><i style="border:2px solid #f59e0b;border-radius:50%"></i>Corona</span><span>✕ Ausente</span><span><i style="border:2px dashed #ef4444;border-radius:50%"></i>Implante planeado</span></div>
                    <div class="box" style="margin-top:10px;font-size:.84rem"><b>Nota del 46:</b> extraído hace 2 años, hueso suficiente en la panorámica. &nbsp;·&nbsp; <b>26:</b> caries interproximal en aleta de mordida.</div>
                <?php elseif ($k === 'plan'): ?>
                    <div class="h"><i class="bi bi-file-earmark-text"></i> Presupuesto PRE-2026-0001 <span class="chip c-ok">Aceptado</span></div>
                    <table class="tbl">
                        <tr><th>Tratamiento</th><th>Pieza</th><th>Estado</th><th style="text-align:right">Importe</th></tr>
                        <tr><td>Obturación</td><td>16 (O)</td><td><span class="chip c-b">Realizado</span></td><td style="text-align:right">$900</td></tr>
                        <tr><td>Obturación</td><td>26 (O, M)</td><td><span class="chip c-g">Pendiente</span></td><td style="text-align:right">$900</td></tr>
                        <tr><td>Implante</td><td>46</td><td><span class="chip c-g">Pendiente</span></td><td style="text-align:right">$16,000</td></tr>
                        <tr><td colspan="3" style="text-align:right;color:var(--mut)">Subtotal<br>Descuento<br><b style="color:var(--ink)">Total</b></td><td style="text-align:right">$17,800<br>−$500<br><b>$17,300</b></td></tr>
                    </table>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px"><span class="chip c-g"><i class="bi bi-printer"></i> Imprimir</span><span class="chip c-g"><i class="bi bi-whatsapp"></i> Enviar al paciente</span><span class="chip c-g">Vigencia: 30 días</span></div>
                <?php elseif ($k === 'perio'): ?>
                    <div class="h"><i class="bi bi-rulers"></i> Periodontograma · Carlos Ramírez Luna <span class="chip c-r">Periodontitis estadio III, grado B</span></div>
                    <?php $ps = [[4, 5, 4, 3, 6, 4], [5, 4, 3, 3, 4, 5], [3, 3, 2, 3, 3, 3], [3, 2, 3, 2, 3, 3], [2, 3, 2, 3, 2, 2], [3, 2, 2, 3, 2, 3], [2, 2, 3, 2, 2, 2], [3, 2, 2, 2, 3, 2]]; ?>
                    <div class="pg">
                        <?php foreach ($ps as $t => $s): ?><div class="t"><?php foreach ($s as $j => $v): ?><span class="<?= $v >= 6 ? 'x' : ($v >= 4 ? 'w' : '') ?><?= ($t + $j) % 2 === 0 && $v >= 3 ? ' s' : '' ?>" style="height:<?= $v * 15 ?>%"></span><?php endforeach; ?></div><?php endforeach; ?>
                    </div>
                    <div class="pgl"><?php foreach ([17, 16, 15, 14, 13, 12, 11, 21] as $d): ?><span><?= $d ?></span><?php endforeach; ?></div>
                    <div class="cols" style="grid-template-columns:repeat(4,1fr);margin-top:12px">
                        <div class="box"><div class="k">Sangrado</div><div class="v">48 %</div><div style="font-size:.74rem;color:var(--ok)">▼ 12 vs. anterior</div></div>
                        <div class="box"><div class="k">Placa</div><div class="v">55 %</div></div>
                        <div class="box"><div class="k">PS media</div><div class="v">3.4 mm</div></div>
                        <div class="box"><div class="k">Sitios ≥ 4 mm</div><div class="v">38</div></div>
                    </div>
                <?php elseif ($k === 'evolucion'): ?>
                    <div class="h"><i class="bi bi-journal-medical"></i> Nueva nota de evolución · Ana Torres Vega</div>
                    <table class="tbl">
                        <tr><td style="width:150px;color:var(--mut)">Procedimiento</td><td><b>Obturación con resina</b></td></tr>
                        <tr><td style="color:var(--mut)">Pieza y caras</td><td>16 · O</td></tr>
                        <tr><td style="color:var(--mut)">Anestesia</td><td>Lidocaína 2 % con epinefrina · 1 cartucho</td></tr>
                        <tr><td style="color:var(--mut)">Materiales</td><td>Resina A2, adhesivo universal, aislamiento absoluto</td></tr>
                        <tr><td style="color:var(--mut)">Indicaciones</td><td>Evitar alimentos duros 24 h</td></tr>
                        <tr><td style="color:var(--mut)">Próxima cita</td><td>Resina del 26 (O, M)</td></tr>
                    </table>
                    <div class="box" style="margin-top:10px;background:#f0fdf4;border-color:#bbf7d0;font-size:.85rem"><i class="bi bi-check2-circle" style="color:var(--ok)"></i> Al guardar, la <b>carta dental</b> marca el 16 como <b>realizado</b> y el presupuesto avanza a 1 de 3.</div>
                <?php elseif ($k === 'cobro'): ?>
                    <div class="h"><i class="bi bi-cash-coin"></i> Abonos · PRE-2026-0001 · Ana Torres Vega</div>
                    <div class="cols" style="grid-template-columns:repeat(3,1fr);margin-bottom:12px">
                        <div class="box"><div class="k">Total</div><div class="v">$17,300</div></div>
                        <div class="box"><div class="k">Abonado</div><div class="v" style="color:var(--ok)">$5,900</div></div>
                        <div class="box"><div class="k">Saldo</div><div class="v" style="color:var(--red)">$11,400</div></div>
                    </div>
                    <div class="bar" style="height:10px;margin-bottom:12px"><span style="width:34%"></span></div>
                    <table class="tbl">
                        <tr><th>Fecha</th><th>Método</th><th style="text-align:right">Monto</th></tr>
                        <tr><td>Hace 12 días</td><td>Transferencia</td><td style="text-align:right">$5,000</td></tr>
                        <tr><td>Hace 7 días</td><td>Tarjeta</td><td style="text-align:right">$900</td></tr>
                    </table>
                <?php elseif ($k === 'web'): ?>
                    <div class="web-h"><h3>Clínica Dental Demo</h3><div style="opacity:.9;font-size:.9rem">Sonríe con confianza · Odontología integral</div></div>
                    <div class="cols" style="margin-top:12px">
                        <div class="box"><div class="k">Agenda tu cita</div><div style="font-size:.85rem;margin-top:6px">Limpieza dental · Dra. Andrea Salinas</div><div class="slots"><span>09:00</span><span class="on">10:30</span><span>12:00</span><span>16:00</span><span>17:30</span></div><div style="margin-top:10px"><span class="chip c-b">Reservar cita</span></div></div>
                        <div class="box"><div class="k">Opiniones</div><div style="color:var(--amb);font-size:1rem;margin-top:4px">★★★★★</div><div style="font-size:.82rem;color:var(--mut)">"Me explicaron el plan diente por diente con el odontograma."</div><div style="font-size:.72rem;color:var(--mut);margin-top:4px">Reseña de ejemplo</div></div>
                    </div>
                <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="bul"><?php foreach ($bul as $b): ?><span><i class="bi bi-check2-circle"></i><?= e($b) ?></span><?php endforeach; ?></div>
    </section>
    <?php endforeach; ?>
        <div class="nav">
            <button type="button" id="prev" aria-label="Anterior"><i class="bi bi-chevron-left"></i></button>
            <button type="button" id="play" aria-label="Pausar"><i class="bi bi-pause-fill"></i></button>
            <div class="prog"><span id="bar"></span></div>
            <button type="button" id="next" aria-label="Siguiente"><i class="bi bi-chevron-right"></i></button>
        </div>
    </div>
</div>

<section class="fin">
    <div class="cta">
        <div>
            <h2>¿Te imaginas tu consultorio así?</h2>
            <p>Pruébalo <?= $dias ?> días gratis con tus propios pacientes. Sin tarjeta y sin instalar nada. Si quieres, te lo mostramos en una videollamada.</p>
        </div>
        <div class="acts">
            <a class="btn btn-y" href="<?= e($registro) ?>"><i class="bi bi-rocket-takeoff"></i> Crear mi cuenta gratis</a>
            <a class="btn btn-g" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> Agendar demostración</a>
            <a class="btn btn-g" href="<?= BASE_URL ?>/ayuda/prueba-gratis-dental"><i class="bi bi-book"></i> Guía paso a paso</a>
        </div>
    </div>
</section>

<script>
(function () {
    var esc = document.querySelectorAll('.esc'), pas = document.querySelectorAll('.paso'), bar = document.getElementById('bar'), play = document.getElementById('play');
    var n = esc.length, i = 0, T = 9000, t0 = 0, on = !(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches), raf;
    function ir(k, user) {
        i = (k + n) % n;
        esc.forEach(function (e, j) { e.classList.toggle('on', j === i); });
        pas.forEach(function (p, j) { p.classList.toggle('on', j === i); if (j < i) p.classList.add('vis'); });
        t0 = performance.now();
        if (user && pas[i].scrollIntoView && window.innerWidth < 960) pas[i].scrollIntoView({block: 'nearest', inline: 'center', behavior: 'smooth'});
    }
    function tick(now) {
        if (on) { var p = Math.min(1, (now - t0) / T); bar.style.width = (p * 100) + '%'; if (p >= 1) ir(i + 1); }
        raf = requestAnimationFrame(tick);
    }
    function pausa(v) { on = v; play.innerHTML = on ? '<i class="bi bi-pause-fill"></i>' : '<i class="bi bi-play-fill"></i>'; t0 = performance.now(); if (!on) bar.style.width = '0'; }
    pas.forEach(function (p) { p.addEventListener('click', function () { ir(+p.dataset.i, true); pausa(false); }); });
    document.getElementById('next').onclick = function () { ir(i + 1, true); pausa(false); };
    document.getElementById('prev').onclick = function () { ir(i - 1, true); pausa(false); };
    play.onclick = function () { pausa(!on); };
    document.addEventListener('keydown', function (e) { if (e.key === 'ArrowRight') { ir(i + 1, true); pausa(false); } if (e.key === 'ArrowLeft') { ir(i - 1, true); pausa(false); } });
    var m = /^#paso-(\d+)$/.exec(location.hash);   // enlace directo a una escena: /demo-dental#paso-5
    if (m) { ir(+m[1] - 1); on = false; }
    pausa(on); raf = requestAnimationFrame(tick);
})();
</script>
</body>
</html>
