<?php
/*
 * Artículo: guía para el dentista que prueba MediAgenda (registro, login,
 * contraseña y recorrido dental). Las capturas viven en assets/img/ayuda/ y
 * solo se muestran si el archivo existe (las de adentro del sistema se toman
 * del consultorio demo dental: /platform/demo).
 */
$sitio = 'https://mediagenda.com.mx';
$cap = function (string $archivo, string $pie): string {
    if (!is_file(__DIR__ . '/../../assets/img/ayuda/' . $archivo)) return '';
    return '<figure class="ca-fig"><img src="' . BASE_URL . '/assets/img/ayuda/' . rawurlencode($archivo) . '" alt="' . e($pie) . '" loading="lazy" data-zoom><figcaption>' . e($pie) . '</figcaption></figure>';
};
$wa = 'https://wa.me/' . SOPORTE_WHATSAPP . '?text=' . rawurlencode('Hola, tengo un consultorio dental y quiero ver el demo de MediAgenda.');
$dias = trial_dias_oferta();
?>
<p class="ca-lead">Esta guía te lleva de la mano, clic por clic: ver el recorrido sin registrarte, crear tu cuenta gratis, entrar, recuperar tu contraseña y qué probar primero. Toma unos <b>3 minutos</b> crear la cuenta.</p>

<div class="ca-nota"><div class="ca-nota-t"><i class="bi bi-gift"></i> La prueba en corto</div>
<ul class="mb-0">
    <li><b><?= $dias ?> días gratis</b> con acceso completo. <b>No pedimos tarjeta.</b></li>
    <li>Necesitas solo un <b>correo</b>, un <b>teléfono</b> y una <b>contraseña</b>. No hay que instalar nada: funciona en el navegador de tu computadora, tablet o celular.</li>
    <li>Al terminar la prueba eliges tu plan y pagas; <b>todo lo que capturaste se queda</b>.</li>
</ul></div>

<h2 id="dos-formas">Dos formas de conocerlo</h2>
<div class="paso"><span class="n">A</span><div><b>Ver el recorrido, sin registrarte.</b> Abre <a href="<?= $sitio ?>/demo-dental" target="_blank" rel="noopener"><?= $sitio ?>/demo-dental</a>: en 10 pasos ves un día en un consultorio dental (agenda, recordatorios, ficha, historia clínica, carta dental, presupuesto, periodontograma, evolución, abonos y tu página). Avanza solo; también puedes tocar cada paso o usar las flechas. No pide correo ni contraseña.</div></div>
<div class="paso"><span class="n">B</span><div><b>Probarlo con tus pacientes.</b> Crea tu cuenta gratis siguiendo los pasos de abajo y úsalo <?= $dias ?> días con acceso completo.</div></div>
<?= $cap('recorrido-dental.webp', 'El recorrido visual: un día en un consultorio dental, con pantallas de ejemplo y sin registro.') ?>

<h2 id="enlaces">Enlaces que vas a usar</h2>
<table class="table">
    <tr><td><b>Recorrido visual (sin registro)</b></td><td><a href="<?= $sitio ?>/demo-dental" target="_blank" rel="noopener"><?= $sitio ?>/demo-dental</a></td></tr>
    <tr><td><b>Página para dentistas</b></td><td><a href="<?= $sitio ?>/dentistas" target="_blank" rel="noopener"><?= $sitio ?>/dentistas</a></td></tr>
    <tr><td><b>Crear cuenta (ya con interfaz dental)</b></td><td><a href="<?= $sitio ?>/auth/registro?giro=dental" target="_blank" rel="noopener"><?= $sitio ?>/auth/registro?giro=dental</a></td></tr>
    <tr><td><b>Iniciar sesión</b></td><td><a href="<?= $sitio ?>/auth/login" target="_blank" rel="noopener"><?= $sitio ?>/auth/login</a></td></tr>
    <tr><td><b>Olvidé mi contraseña</b></td><td><a href="<?= $sitio ?>/auth/recuperar" target="_blank" rel="noopener"><?= $sitio ?>/auth/recuperar</a></td></tr>
    <tr><td><b>Planes y precios</b></td><td><a href="<?= BASE_URL ?>/ayuda/planes"><?= $sitio ?>/ayuda/planes</a></td></tr>
    <tr><td><b>Ayuda por WhatsApp</b></td><td><a href="<?= e($wa) ?>" target="_blank" rel="noopener">Escríbenos por WhatsApp</a></td></tr>
</table>

<h2 id="paso-1">Paso 1. Abre la página para dentistas</h2>
<div class="paso"><span class="n">1</span><div>Entra a <a href="<?= $sitio ?>/dentistas" target="_blank" rel="noopener"><?= $sitio ?>/dentistas</a>. Ahí ves lo que hace el sistema en un consultorio dental: carta dental, periodontograma, presupuestos y agenda.</div></div>
<div class="paso"><span class="n">2</span><div>Da clic en el botón <span class="ui">Prueba gratis</span>. Te lleva al registro con la interfaz <b>Odontología</b> ya elegida.</div></div>
<?= $cap('dentistas.webp', 'La página para dentistas: el botón "Prueba gratis" abre el registro con Odontología ya elegida.') ?>

<h2 id="paso-2">Paso 2. Crea tu cuenta</h2>
<p>En <a href="<?= $sitio ?>/auth/registro?giro=dental" target="_blank" rel="noopener"><?= $sitio ?>/auth/registro?giro=dental</a> llena el formulario, campo por campo:</p>
<div class="paso"><span class="n">1</span><div><b>¿Qué tipo de práctica tienes?</b> Revisa que esté marcada <span class="ui">Odontología</span> (se ve con borde de color). Esto pone el panel en "idioma dental": odontólogos en vez de médicos, carta dental, periodontograma y un catálogo de servicios dentales listo. Lo puedes cambiar después en <span class="ui">Configuración</span>.</div></div>
<div class="paso"><span class="n">2</span><div><b>Nombre del consultorio</b>: como quieres que salga en tus recetas, presupuestos y en tu página. Ejemplo: <i>Clínica Dental Sonrisa</i>. Máximo 60 caracteres.</div></div>
<div class="paso"><span class="n">3</span><div><b>Tu nombre</b>: el de quien administra la cuenta (tú). Ejemplo: <i>Dra. Andrea Salinas</i>.</div></div>
<div class="paso"><span class="n">4</span><div><b>Correo electrónico</b>: con este correo vas a entrar siempre y aquí te llegan los avisos. Usa uno que revises. Si sale <i>"Ese correo ya está registrado"</i>, ya tienes cuenta: ve al <a href="#paso-4">Paso 4</a>.</div></div>
<div class="paso"><span class="n">5</span><div><b>Teléfono</b>: a 10 dígitos, de preferencia tu celular con WhatsApp.</div></div>
<div class="paso"><span class="n">6</span><div><b>Contraseña</b> y <b>Confirmar</b>: mínimo <b>10 caracteres</b>, con <b>letras y números</b>, y las dos iguales. El ojito <i class="bi bi-eye"></i> te deja ver lo que escribiste. Ejemplo de buena contraseña: <i>Molar2026sonrisa</i> (no uses esa, inventa la tuya).</div></div>
<div class="paso"><span class="n">7</span><div>Da clic en <span class="ui">Empezar mi prueba de <?= $dias ?> días</span>. Al crear tu cuenta aceptas el <a href="<?= BASE_URL ?>/privacidad" target="_blank">Aviso de privacidad</a>.</div></div>
<?= $cap('registro-dental.webp', 'El registro con Odontología marcada: nombre del consultorio, tu nombre, correo, teléfono y contraseña.') ?>
<div class="ca-nota"><div class="ca-nota-t"><i class="bi bi-exclamation-circle"></i> Si sale un mensaje en rojo</div>
<ul class="mb-0">
    <li><i>Completa todos los campos</i>: falta alguno; todos son obligatorios.</li>
    <li><i>El correo no es válido</i>: revisa que tenga @ y que no haya espacios.</li>
    <li><i>El teléfono no es válido</i>: escribe solo números, a 10 dígitos.</li>
    <li><i>Las contraseñas no coinciden</i>: escribe la misma en los dos campos (usa el ojito para comprobar).</li>
    <li>Si la contraseña no cumple, el mensaje te dice qué le falta (largo, letras o números).</li>
</ul></div>

<h2 id="paso-3">Paso 3. Tu primer ingreso</h2>
<div class="paso"><span class="n">1</span><div>Al crear la cuenta <b>entras directo</b> a tu panel (no hay que confirmar correo). Arriba ves el aviso <i>"¡Tu consultorio fue creado! Tienes <?= $dias ?> días de prueba gratis."</i> y te llega un correo de bienvenida.</div></div>
<div class="paso"><span class="n">2</span><div>En el panel aparece la lista <b>Primeros pasos</b>: cada punto se marca solo cuando lo completas. Síguela en orden (te explicamos cada uno en <a href="<?= BASE_URL ?>/ayuda/primeros-pasos">Primeros pasos</a>).</div></div>
<div class="paso"><span class="n">3</span><div>Tu catálogo ya trae los <b>servicios dentales</b> más comunes (valoración, profilaxis, resina, endodoncia, extracción, corona, blanqueamiento, ortodoncia…) <b>sin precio</b>. Ponle tus precios en <span class="ui">Catálogo de servicios</span>: de ahí salen solos los precios de tus presupuestos.</div></div>
<?= $cap('dashboard-dental.webp', 'El panel de una clínica dental: citas de hoy, pacientes y la lista "Primeros pasos".') ?>

<h2 id="paso-4">Paso 4. Entra las siguientes veces</h2>
<div class="paso"><span class="n">1</span><div>Abre <a href="<?= $sitio ?>/auth/login" target="_blank" rel="noopener"><?= $sitio ?>/auth/login</a> (o el enlace <span class="ui">Iniciar sesión</span> arriba a la derecha de la página principal). Desde esa misma pantalla, el botón <span class="ui">Crear consultorio — <?= $dias ?> días gratis</span> también lleva al registro.</div></div>
<div class="paso"><span class="n">2</span><div>Escribe tu <b>correo</b> y tu <b>contraseña</b> y da clic en <span class="ui">Entrar</span>.</div></div>
<div class="paso"><span class="n">3</span><div>Si activaste la verificación en dos pasos, te pide además el <b>código de 6 dígitos</b> de tu app autenticadora (Google Authenticator, Microsoft Authenticator…). Tienes 5 minutos para escribirlo.</div></div>
<div class="paso"><span class="n">4</span><div><b>Tip:</b> en el celular, abre el sistema y elige <span class="ui">Agregar a pantalla de inicio</span> en el menú del navegador. Queda como una app más.</div></div>
<?= $cap('login.webp', 'Iniciar sesión: correo, contraseña y el enlace "¿La olvidaste?".') ?>

<h2 id="contrasena">¿Olvidaste tu contraseña?</h2>
<div class="paso"><span class="n">1</span><div>En la pantalla de inicio de sesión da clic en <span class="ui">¿La olvidaste?</span>, o abre directo <a href="<?= $sitio ?>/auth/recuperar" target="_blank" rel="noopener"><?= $sitio ?>/auth/recuperar</a>.</div></div>
<div class="paso"><span class="n">2</span><div>Escribe el correo con el que entras y da clic en <span class="ui">Enviar enlace</span>.</div></div>
<div class="paso"><span class="n">3</span><div>Revisa tu correo (y la carpeta de <b>spam</b>). El enlace sirve <b>una sola vez</b> y vence en <b>1 hora</b>. Ábrelo y elige tu nueva contraseña.</div></div>
<div class="paso"><span class="n">4</span><div>Si no llega en unos minutos, puedes pedir otro (máximo 3 por hora) o <a href="<?= e($wa) ?>" target="_blank" rel="noopener">escríbenos por WhatsApp</a>.</div></div>
<?= $cap('recuperar.webp', 'Recuperar la contraseña: escribe tu correo y te llega un enlace de un solo uso.') ?>

<h2 id="recorrido">Qué probar en tu consultorio dental</h2>
<p>Este recorrido te enseña lo más importante en unos 15 minutos. Hazlo con un paciente de prueba (por ejemplo, tú mismo):</p>
<div class="paso"><span class="n">1</span><div><b>Da de alta a tu equipo.</b> En <span class="ui">Odontólogos</span> registra a cada dentista con cédula y especialidad, y en <span class="ui">Horarios</span> sus días y horas de atención.</div></div>
<div class="paso"><span class="n">2</span><div><b>Registra un paciente</b> en <span class="ui">Pacientes</span> → <span class="ui">Nuevo paciente</span>.</div></div>
<div class="paso"><span class="n">3</span><div><b>Llena su historia clínica dental.</b> En la ficha del paciente abre <span class="ui">Expediente dental</span> → <span class="ui">Historia clínica</span>: antecedentes de riesgo (anticoagulantes, alergias, diabetes…), hábitos, higiene, ATM y oclusión. Lo de riesgo sale como alerta roja <i>"Antes de atender"</i>.</div></div>
<div class="paso"><span class="n">4</span><div><b>Marca la carta dental.</b> En <span class="ui">Carta dental</span> elige el modo arriba: <b>Existente</b> (lo que ya trae: caries, coronas, ausentes), <b>Planeado</b> (lo que hay que hacer) o <b>Realizado</b>. Elige un procedimiento y toca la cara del diente. Da clic en <span class="ui">Guardar</span>.</div></div>
<?= $cap('carta-dental.webp', 'La carta dental: hallazgos existentes, tratamientos planeados (rayado rojo) y realizados (punteado azul).') ?>
<div class="paso"><span class="n">5</span><div><b>Saca el presupuesto.</b> Abajo de la carta se arma el plan de tratamiento con los precios de tu catálogo. Con <span class="ui">Presupuestar</span> se crea el presupuesto con folio; revísalo, márcalo como propuesto e imprímelo o mándalo al paciente. Cuando lo acepte, registra sus <b>abonos</b>.</div></div>
<?= $cap('presupuesto-dental.webp', 'Un plan de tratamiento aceptado, con piezas, precios, lo ya realizado y los abonos del paciente.') ?>
<div class="paso"><span class="n">6</span><div><b>Captura un periodontograma</b> en <span class="ui">Periodontograma</span>: 6 sitios por diente con avance automático; calcula sangrado, placa y bolsas ≥ 4 mm y lo compara con el anterior.</div></div>
<?= $cap('periodontograma.webp', 'El periodontograma con sus índices: sangrado, placa, profundidad media y sitios de 4 y 6 mm.') ?>
<div class="paso"><span class="n">7</span><div><b>Registra una nota de evolución</b> en <span class="ui">Evolución</span>: pieza, procedimiento, anestesia y cartuchos, materiales e indicaciones. Si el tratamiento estaba planeado en la carta, <b>se marca realizado solo</b>.</div></div>
<div class="paso"><span class="n">8</span><div><b>Sube fotos clínicas</b> desde el celular en <span class="ui">Fotos</span> (intraorales, extraorales, radiografías) y compara el antes y después con el deslizador.</div></div>
<div class="paso"><span class="n">9</span><div><b>Agenda una cita y cóbrala.</b> En <span class="ui">Citas</span> crea una cita; al atenderla, cóbrala en <span class="ui">Cobros</span> y entrega el comprobante. Activa la agenda en línea para que tus pacientes reserven solos desde tu página.</div></div>
<?= $cap('agenda-dental.webp', 'La agenda del día con limpiezas, ajustes de ortodoncia y valoraciones.') ?>

<h2 id="demo">¿Quieres verlo con datos de ejemplo primero?</h2>
<p>Abre el <b>recorrido visual</b> en <a href="<?= $sitio ?>/demo-dental" target="_blank" rel="noopener"><?= $sitio ?>/demo-dental</a>: no pide registro ni contraseña y te muestra, con pantallas de ejemplo y datos ficticios, todo lo que hace el sistema en un consultorio dental.</p>
<p>Si quieres que te la mostremos por dentro en una videollamada de 20 minutos, <a href="<?= e($wa) ?>" target="_blank" rel="noopener">escríbenos por WhatsApp</a> y te damos un horario.</p>

<h2 id="despues">Cuando termina la prueba</h2>
<div class="paso"><span class="n">1</span><div>Arriba de tu panel siempre ves cuántos días de prueba te quedan. Cuando quieras (antes o al terminar), entra a <span class="ui">Mi suscripción</span>, da clic en <span class="ui">Suscribirme</span> en el plan que elijas y paga con Mercado Pago.</div></div>
<div class="paso"><span class="n">2</span><div>Tus pacientes, cartas dentales, presupuestos y citas se quedan tal cual. Los precios están en <a href="<?= BASE_URL ?>/ayuda/planes">Planes y prueba gratis</a>.</div></div>

<h2 id="preguntas">Preguntas frecuentes</h2>
<h3>¿Me van a cobrar algo al registrarme?</h3>
<p>No. La prueba no pide tarjeta, así que no hay cargos automáticos. Solo pagas si al final eliges un plan.</p>
<h3>¿Puedo invitar a mi asistente o a otros dentistas?</h3>
<p>Sí. En <span class="ui">Personal</span> das de alta a recepción con su propio usuario y en <span class="ui">Odontólogos</span> a cada dentista. Ver <a href="<?= BASE_URL ?>/ayuda/personal-y-roles">Personal y roles</a>.</p>
<h3>Ya uso otro sistema o Excel, ¿pierdo mis pacientes?</h3>
<p>No. Te ayudamos a traerlos: sigue la guía de <a href="<?= BASE_URL ?>/ayuda/migrar">migración</a> o <a href="<?= BASE_URL ?>/ayuda/importar-pacientes">importa tu Excel</a>.</p>
<h3>¿Está protegida la información de mis pacientes?</h3>
<p>Sí. Contraseñas cifradas, verificación en dos pasos y bitácora de quién vio qué. Detalles en <a href="<?= BASE_URL ?>/seguridad" target="_blank">Seguridad</a> y en <a href="<?= BASE_URL ?>/ayuda/seguridad-de-la-cuenta">Seguridad de la cuenta</a>.</p>
<div class="ca-nota"><i class="bi bi-headset"></i> ¿Te atoraste en algún paso? <a href="<?= e($wa) ?>" target="_blank" rel="noopener">Escríbenos por WhatsApp</a> y te ayudamos a dejarlo listo.</div>
