<?php
/**
 * Cáscara de las páginas PÚBLICAS que ve el paciente (agendar cita, confirmar).
 *
 * Reutiliza el look de la landing (clases `lp`, tema claro/oscuro) pero con la
 * marca del CONSULTORIO, no la de MediOS: el paciente está entrando al sitio
 * de su médico, no al de un proveedor de software que no conoce. El white-label
 * es justo lo que se vende.
 *
 * Definir antes de incluir:
 *   $titulo (string)          -> título de la pestaña
 *   $volver (string|null)     -> URL opcional del botón "volver"
 */
require_once __DIR__ . '/functions.php';

$titulo = $titulo ?? marca_nombre();
$marca  = marca_nombre();
$acento = color_acento();

/* Las páginas públicas del paciente (micrositio, agendar, confirmar) van SIEMPRE
   en claro: son la cara de marketing del consultorio y el modo oscuro se ve mal.
   No se lee la cookie ni se ofrece el interruptor. */
?>
<!doctype html>
<html lang="<?= e(idioma_actual()) ?>"><head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo) ?> · <?= e($marca) ?></title>
    <?php /* El micrositio del consultorio SÍ debe salir en Google (es su cara);
             las páginas de agendar/confirmar no. El micrositio pone $indexable. */ ?>
    <meta name="robots" content="<?= (isset($indexable) && $indexable) ? 'index,follow' : 'noindex' ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= asset('assets/css/style.css') ?>" rel="stylesheet">
    <link href="<?= asset('assets/css/material.css') ?>" rel="stylesheet">
    <?php if (!empty($motion)): /* El micrositio pide movimiento: mismo sistema que la landing. */ ?>
    <link href="<?= asset('assets/css/landing-motion.css') ?>" rel="stylesheet">
    <script>
    (function (d) {
        if (!('IntersectionObserver' in window) || (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches)) return;
        d.classList.add('motion');
        window.__lpMotionSafe = setTimeout(function () { d.classList.remove('motion'); }, 4000);
    })(document.documentElement);
    </script>
    <?php endif; ?>
    <style>
        /* El acento es el del consultorio (white-label), también en los botones:
           antes el "Agendar cita" salía azul MediOS sobre una marca roja. */
        :root { --brand: <?= $acento ?>; --brand-dark: color-mix(in srgb, <?= $acento ?> 78%, #000);
                --on-brand: <?= color_texto_sobre($acento) ?>; }
        body.lp .btn-primary { --bs-btn-bg: var(--brand); --bs-btn-border-color: var(--brand);
            --bs-btn-color: var(--on-brand); --bs-btn-hover-color: var(--on-brand);
            --bs-btn-hover-bg: var(--brand-dark); --bs-btn-hover-border-color: var(--brand-dark);
            --bs-btn-active-bg: var(--brand-dark); --bs-btn-active-border-color: var(--brand-dark);
            --bs-btn-active-color: var(--on-brand); border-radius: 980px; font-weight: 590; }
        .pub-wrap { max-width: 640px; margin: 0 auto; padding: 2.5rem 1rem 3rem; }
        .pub-card { border: 0; border-radius: 18px; box-shadow: 0 10px 34px rgba(15,39,71,.10); }
        html.lp-dark .pub-card { box-shadow: 0 10px 34px rgba(0,0,0,.35); }
        .pub-dato { background: color-mix(in srgb, var(--brand) 7%, transparent);
                    border-radius: 14px; padding: 1rem 1.25rem; }
        /* Ticket de cita: compartido por la pantalla de "listo" y la de confirmar. */
        .ag-ticket { border: 1px solid rgba(127,127,127,.18); border-radius: 16px; overflow: hidden;
                     background: color-mix(in srgb, var(--brand) 4%, transparent); }
        .ag-ticket-top { display: flex; align-items: center; justify-content: space-between; gap: 12px;
                         padding: 14px 18px; border-bottom: 1px solid rgba(127,127,127,.14); }
        .ag-ticket-row { display: flex; }
        .ag-ticket-col { flex: 1; padding: 14px 18px; }
        .ag-ticket-col + .ag-ticket-col { border-left: 1px solid rgba(127,127,127,.14); }
        .ag-ticket-med { padding: 14px 18px; border-top: 1px solid rgba(127,127,127,.14); }
        .ag-ticket-lbl { font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: #94a3b8; }
        .ag-ticket-val { font-size: 1.05rem; font-weight: 800; color: inherit; margin-top: 3px; }
        .ag-ticket-folio { font-family: ui-monospace, Menlo, Consolas, monospace; font-weight: 800; font-size: 1rem; margin-top: 2px; }
        .ag-badge { display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; font-size: .78rem;
                    font-weight: 700; padding: 5px 12px; border-radius: 999px; }
        .ag-badge-ok { background: #e7f7ee; color: #1a7f47; }
        .ag-badge-off { background: rgba(127,127,127,.14); color: #64748b; }
        /* Pasos de la reserva y médicos como tarjetas. */
        .ag-pasos { display: flex; justify-content: center; gap: 6px; list-style: none; padding: 0; margin: 0 0 1.25rem; flex-wrap: wrap; }
        .ag-pasos li { display: flex; align-items: center; gap: 7px; font-size: .82rem; font-weight: 600; color: #94a3b8; }
        .ag-pasos li + li::before { content: ""; width: 22px; height: 2px; background: rgba(127,127,127,.25); border-radius: 2px; margin-right: 2px; }
        .ag-pasos span { width: 26px; height: 26px; border-radius: 50%; display: grid; place-items: center; font-size: .78rem;
                         border: 2px solid rgba(127,127,127,.3); }
        .ag-pasos li.ahora { color: inherit; }
        .ag-pasos li.ahora span { border-color: var(--brand); color: var(--brand); }
        .ag-pasos li.hecho span { background: var(--brand); border-color: var(--brand); color: var(--on-brand); }
        .ag-meds { display: grid; gap: 8px; }
        .ag-med { display: flex; align-items: center; gap: 12px; width: 100%; text-align: left; padding: 12px 14px; border-radius: 14px;
                  border: 1px solid rgba(127,127,127,.25); background: transparent; color: inherit; transition: border-color .15s, background .15s; }
        .ag-med:hover { border-color: var(--brand); }
        .ag-med.sel { border-color: var(--brand); background: color-mix(in srgb, var(--brand) 7%, transparent); }
        .ag-med .ini { width: 42px; height: 42px; flex: 0 0 42px; border-radius: 50%; display: grid; place-items: center; font-weight: 700;
                       background: color-mix(in srgb, var(--brand) 14%, transparent); color: var(--brand); }
        .ag-med .txt { flex: 1; min-width: 0; display: flex; flex-direction: column; }
        .ag-med .txt small { color: #94a3b8; }
        .ag-med > i { color: var(--brand); }
        /* Huecos de horario: botones grandes, pensados para el pulgar. */
        .hueco input { position: absolute; opacity: 0; }
        .hueco span { display: block; text-align: center; padding: .6rem 1rem; border: 1px solid rgba(127,127,127,.35);
                      border-radius: 12px; cursor: pointer; font-weight: 600; min-width: 88px; }
        .hueco input:checked + span { background: var(--brand); color: #fff; border-color: var(--brand); }
        .hueco input:focus-visible + span { outline: 2px solid var(--brand); outline-offset: 2px; }
    </style>
</head>
<body class="lp">

<?php
/* La marca es el botón de "inicio": lleva al micrositio del consultorio. Y se
   arma el header estilo GymOS: navegación + Portal del paciente + Agendar. */
$slugPub    = tenant()['slug'] ?? '';
$inicioUrl  = BASE_URL . '/c/' . $slugPub;
$reservarH  = agenda_online_activa();
$agendarUrl = BASE_URL . '/agenda/reservar?c=' . rawurlencode($slugPub);
?>
<nav class="navbar navbar-expand-lg landing-nav sticky-top">
    <div class="container">
        <a href="<?= e($inicioUrl) ?>" class="navbar-brand fw-bold text-brand d-flex align-items-center gap-2 text-decoration-none">
            <?php if (cfg('marca_logo')): ?>
                <img src="<?= e(cfg('marca_logo')) ?>" alt="" style="max-height:32px;max-width:140px;width:auto;object-fit:contain">
            <?php else: ?>
                <i class="bi bi-heart-pulse-fill"></i>
            <?php endif; ?>
            <?= e($marca) ?>
        </a>
        <?= idioma_selector('ms-auto me-2 d-lg-none') ?>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#pubnav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="pubnav">
            <?php /* Enlaces de sección (los define el micrositio en $navLinks). */ ?>
            <ul class="navbar-nav mx-auto align-items-lg-center gap-lg-1">
                <li class="nav-item"><a class="nav-link" href="<?= e($inicioUrl) ?>"><?= et('Inicio') ?></a></li>
                <?php foreach ($navLinks ?? [] as [$lbl, $href]): ?>
                    <li class="nav-item"><a class="nav-link" href="<?= e($href) ?>"><?= e($lbl) ?></a></li>
                <?php endforeach; ?>
            </ul>
            <ul class="navbar-nav align-items-lg-center gap-lg-2">
                <li class="nav-item d-none d-lg-block"><?= idioma_selector() ?></li>
                <?php if (cfg('telefono')): ?>
                <li class="nav-item d-none d-lg-block">
                    <a class="nav-link" href="tel:<?= e(preg_replace('/\s+/', '', cfg('telefono'))) ?>"><i class="bi bi-telephone"></i> <?= e(cfg('telefono')) ?></a>
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link" href="<?= BASE_URL ?>/portal/login?c=<?= rawurlencode($slugPub) ?>"><i class="bi bi-person-heart"></i> <?= et('Portal del paciente') ?></a>
                </li>
                <?php if ($reservarH): ?>
                <li class="nav-item"><a class="btn btn-primary px-3" href="<?= e($agendarUrl) ?>"><i class="bi bi-calendar-plus"></i> <?= et('Agendar cita') ?></a></li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>

<div class="pub-wrap">
