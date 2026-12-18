<?php
/**
 * Datos del consultorio DEMO DENTAL (lo incluye platform/demo.php).
 * Todo es ficticio: correos @example.com, teléfonos 55 0000 00xx, sin CURP.
 * Corre dentro de demo_en_tenant(), con la sesión del administrador demo
 * (las marcas del odontograma y su historial guardan quién las hizo).
 */
require_once __DIR__ . '/../includes/dental.php';

const DEMO_DENTAL_SLUG = 'demo-dental';

/** Motivos de cita para la agenda dental: 10 de hoy/mañana + el de días pasados. */
function demo_dental_motivos(): array
{
    return ['Limpieza dental', 'Ajuste de brackets', 'Dolor de muela', 'Valoración primera vez', 'Resina en molar', 'Blanqueamiento',
            'Endodoncia (2.ª cita)', 'Revisión de ortodoncia', 'Control postextracción', 'Selladores (niña)', 'Profilaxis'];
}

/** Siembra el consultorio dental. Regresa la lista de lo creado. */
function demo_dental_sembrar(int $cid, string $email, string $pass): array
{
    $pdo = db();
    $ok = [];
    asegurar_esquema_medicos();
    $pdo->prepare("INSERT INTO usuarios (consultorio_id, nombre, email, password_hash, rol, telefono, activo) VALUES (?,?,?,?, 'admin', ?, 1)")
        ->execute([$cid, 'Administración Demo Dental', $email, password_hash($pass, PASSWORD_DEFAULT), '5500000000']);
    $_SESSION['usuario']['id'] = $adminId = (int) $pdo->lastInsertId();   // autor de marcas e historial

    guardar_cfg(['marca_nombre' => 'Clínica Dental Demo MediAgenda', 'marca_lema' => 'Odontología integral · datos de demostración', 'tema_default' => 'light',
        'color_acento' => '#0ea5a4', 'moneda' => 'MXN', 'zona_horaria' => 'America/Mexico_City', 'formato_fecha' => 'd/m/Y', 'giro' => 'dental',
        'direccion' => 'Av. Ejemplo 456, Col. Centro, Oaxaca, Oax.', 'telefono' => '951 000 0001', 'email' => 'contacto-dental@example.com',
        'agenda_online' => '1', 'agenda_online_precio' => '400', 'recordatorio_auto' => '0', 'encuesta_auto' => '0', 'wa_incluido_auto' => '0',
        'web_titular' => 'Sonríe con confianza', 'web_acerca' => 'Clínica dental de demostración de MediAgenda. Todos los datos son ficticios.']);

    // Odontólogos con horario
    $meds = [];
    foreach ([['Dra. Andrea Salinas Moreno', 'Odontología general y endodoncia'], ['Dr. Javier Cortés Ibarra', 'Ortodoncia']] as $i => [$n, $esp]) {
        $pdo->prepare("INSERT INTO usuarios (consultorio_id, nombre, email, password_hash, rol, especialidad, telefono, activo) VALUES (?,?,NULL,NULL,'medico',?,?,1)")
            ->execute([$cid, $n, $esp, '550000001' . ($i + 1)]);
        $meds[] = $mid = (int) $pdo->lastInsertId();
        try { $pdo->prepare('UPDATE usuarios SET cedula = ? WHERE id = ?')->execute(['DEMO-D0' . ($i + 1), $mid]); } catch (Throwable $e) {}
        $h = $pdo->prepare('INSERT INTO medico_horarios (consultorio_id, medico_id, dia_semana, hora_inicio, hora_fin) VALUES (?,?,?,?,?)');
        for ($d = 1; $d <= 6; $d++) { $h->execute([$cid, $mid, $d, '09:00', '14:00']); if ($d < 6) $h->execute([$cid, $mid, $d, '16:00', '20:00']); }
    }
    $ok[] = '2 odontólogos con horario';

    // Servicios (los nombres "Obturación", "Endodoncia", "Corona", "Implante", "Sellante"
    // coinciden con el odontograma: "Presupuestar" copia su precio solo).
    $srv = [];
    try {
        $s = $pdo->prepare('INSERT INTO servicios (consultorio_id, nombre, categoria, precio, duracion_min) VALUES (?,?,?,?,?)');
        foreach ([['Valoración', 'Diagnóstico', 400, 30], ['Profilaxis', 'Prevención', 700, 45], ['Sellante', 'Prevención', 400, 20],
                  ['Obturación', 'Operatoria', 900, 45], ['Endodoncia', 'Endodoncia', 3500, 90], ['Corona', 'Prótesis', 5500, 60],
                  ['Extracción', 'Cirugía', 900, 40], ['Implante', 'Cirugía', 16000, 90], ['Blanqueamiento', 'Estética', 4000, 60],
                  ['Ajuste de ortodoncia', 'Ortodoncia', 800, 30]] as $r) {
            $s->execute(array_merge([$cid], $r));
            $srv[$r[0]] = ['id' => (int) $pdo->lastInsertId(), 'precio' => (float) $r[2]];
        }
        $ok[] = count($srv) . ' servicios dentales';
    } catch (Throwable $e) { $ok[] = 'servicios: ' . $e->getMessage(); }

    // Pacientes (tipo dental)
    asegurar_identificacion();
    $pacs = [];
    $lista = [['Ana', 'Torres', 'Vega', 'F', '1988-04-12', 'Penicilina', '', 'O+'], ['Juan', 'Pérez', 'Soto', 'M', '1975-09-30', '', 'Hipertensión arterial', 'A+'],
        ['María', 'González', 'Ruiz', 'F', '2006-01-22', '', '', 'O+'], ['Carlos', 'Ramírez', 'Luna', 'M', '1969-06-05', '', 'Diabetes tipo 2', 'B+'],
        ['Lucía', 'Hernández', 'Mora', 'F', '2001-11-14', '', '', 'O-'], ['Pedro', 'Castillo', 'Díaz', 'M', '1983-03-18', 'AINEs', '', 'A-'],
        ['Sofía', 'Martínez', 'Cruz', 'F', '2016-07-09', '', '', 'O+'], ['Diego', 'Flores', 'Reyes', 'M', '1958-12-01', '', 'Diabetes tipo 2', 'AB+'],
        ['Valeria', 'Ortiz', 'Silva', 'F', '1996-05-27', '', '', 'B-'], ['Miguel Ángel', 'Rojas', 'Peña', 'M', '1979-08-16', 'Látex', '', 'O+']];
    foreach ($lista as $i => [$n, $a1, $a2, $sx, $fn, $al, $cr, $ts]) {
        $pdo->prepare("INSERT INTO pacientes (consultorio_id, nombre, apellidos, fecha_nacimiento, sexo, telefono, email, direccion, tipo, tipo_sangre, alergias, enf_cronicas)
                       VALUES (?,?,?,?,?,?,?,?, 'dental', ?,?,?)")
            ->execute([$cid, $n, "$a1 $a2", $fn, $sx, '55000001' . str_pad((string) ($i + 10), 2, '0', STR_PAD_LEFT), 'dental' . ($i + 1) . '@example.com',
                       'Calle Ficticia ' . (40 + $i) . ', Oaxaca', $ts, $al ?: null, $cr ?: null]);
        $pacs[] = $pid = (int) $pdo->lastInsertId();
        try { $pdo->prepare("UPDATE pacientes SET primer_apellido=?, segundo_apellido=?, entidad_nacimiento='20', nacionalidad='MEX', curp_motivo='no_la_tiene', res_entidad='20', consent_datos_en=NOW(), consent_compartir=1 WHERE id=?")->execute([$a1, $a2, $pid]); } catch (Throwable $e) {}
    }
    $ok[] = count($pacs) . ' pacientes';

    demo_citas($cid, $meds, $pacs, demo_dental_motivos());
    $ok[] = 'citas de hoy, mañana y la semana pasada';

    ensure_dental_tables();

    // Odontogramas: hallazgos, plan (requerido) y lo ya hecho (realizado)
    $ausentes = fn (array $d) => array_fill_keys($d, ['C' => ['existente' => 'ausente']]);
    $odos = [
        // Ana: plan restaurador e implante; la resina del 16 ya se hizo
        0 => [$ausentes([18, 28, 38, 48]) + [
                16 => ['O' => ['existente' => 'obturado', 'realizado' => 'obturacion']],
                26 => ['O' => ['existente' => 'caries', 'requerido' => 'obturacion'], 'M' => ['existente' => 'caries', 'requerido' => 'obturacion']],
                36 => ['O' => ['existente' => 'obturado']],
                46 => ['C' => ['existente' => 'ausente', 'requerido' => 'implante']],
             ], [46 => 'Extraído hace 2 años. Hueso suficiente en la panorámica.', 26 => 'Caries interproximal visible en aleta de mordida.']],
        // Juan: lesión apical en 36 → endodoncia y corona
        1 => [$ausentes([38, 48]) + [
                36 => ['C' => ['existente' => 'apical', 'requerido' => 'endodoncia']],
                37 => ['O' => ['existente' => 'obturado']],
                14 => ['C' => ['existente' => 'corona']],
                21 => ['M' => ['existente' => 'fractura']],
             ], [36 => 'Dolor a la percusión, frío negativo. Radiolucidez periapical.']],
        // María: ortodoncia, sin caries
        2 => [[17 => ['O' => ['existente' => 'sellante']], 27 => ['O' => ['existente' => 'sellante']]], []],
        // Carlos: periodontal, 47 extraído en este tratamiento
        3 => [$ausentes([18, 28, 38]) + [
                47 => ['C' => ['existente' => 'ausente', 'realizado' => 'extraccion']],
                16 => ['C' => ['existente' => 'corona']],
                24 => ['O' => ['existente' => 'obturado'], 'D' => ['existente' => 'caries', 'requerido' => 'obturacion']],
             ], [47 => 'Movilidad grado 3, extraído.']],
        // Sofía (niña): selladores en primeros molares
        6 => [[16 => ['O' => ['requerido' => 'sellante']], 26 => ['O' => ['requerido' => 'sellante']],
               36 => ['O' => ['requerido' => 'sellante']], 46 => ['O' => ['requerido' => 'sellante']]], []],
        // Diego: prótesis
        7 => [$ausentes([18, 17, 28, 38, 48]) + [
                35 => ['C' => ['existente' => 'ausente', 'requerido' => 'protesis']], 36 => ['C' => ['existente' => 'ausente', 'requerido' => 'protesis']],
                34 => ['C' => ['existente' => 'corona']], 37 => ['C' => ['existente' => 'corona']],
             ], [36 => 'Puente 34-37 propuesto.']],
    ];
    foreach ($odos as $p => [$marcas, $notas]) odo_guardar($pacs[$p], $marcas, $notas, 'Valoración inicial (demo)');
    $ok[] = count($odos) . ' odontogramas';

    // Historias clínicas odontológicas
    $hi = $pdo->prepare('INSERT INTO dental_historias (consultorio_id, paciente_id, motivo, riesgos, alergias, medicamentos, antecedentes, habitos,
                          cepillado, hilo, enjuague, ultima_visita, atm, apertura, tejidos, molar_der, molar_izq, canina_der, canina_izq,
                          overjet, overbite, placa_pct, riesgo_caries, observaciones, actualizado_por)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ([
        [0, 'Quiere rehabilitar el espacio del 46 y revisar molestia al frío.', 'Alergia a penicilina', 'Penicilina', 'Ninguno', 'Sin antecedentes relevantes', 'Apretamiento|Consumo frecuente de azúcar', '2', 'A veces', 'No', 'Hace 2 años', 'Sin ruidos ni dolor', '45', 'Sin alteraciones', 'I', 'I', 'I', 'I', '2', '2', 35, 'Alto', 'Usa guarda nocturna desde 2024.'],
        [1, 'Dolor en molar inferior izquierdo al masticar.', 'Hipertensión', '', 'Losartán 50 mg', 'Hipertensión controlada', '', '2', 'Nunca', 'No', 'Hace 3 años', 'Sin alteraciones', '48', 'Sin alteraciones', 'I', 'II', 'I', 'I', '3', '2', 40, 'Moderado', 'Tomar presión antes de anestesia.'],
        [3, 'Sangrado de encías y movilidad.', 'Diabetes|Tabaquismo', '', 'Metformina 850 mg', 'Diabetes tipo 2 (HbA1c 7.4 %)', 'Bruxismo', '1', 'Nunca', 'No', 'Más de 5 años', 'Chasquido en ATM derecha', '40', 'Encía inflamada generalizada', 'II', 'II', 'II', 'I', '4', '1', 70, 'Alto', 'Control glucémico antes de cirugía. Fumador 10 cig/día.'],
        [9, 'Revisión general y limpieza.', 'Alergia al látex', 'Látex', 'Ninguno', 'Sin antecedentes relevantes', 'Onicofagia', '3 o más', 'Diario', 'Sí', 'Hace 1 año', 'Sin alteraciones', '50', 'Sin alteraciones', 'I', 'I', 'I', 'I', '2', '2', 15, 'Bajo', 'Usar guantes de nitrilo y dique sin látex.'],
    ] as $r) {
        [$p] = $r; $r[0] = $pacs[$p];
        $hi->execute(array_merge([$cid], $r, [$adminId]));
    }
    $ok[] = '4 historias odontológicas';

    // Periodontograma de Carlos
    $perio = [];
    foreach (dientes_fdi() as $k => $d) {
        if (in_array($d, [18, 28, 38, 47], true)) { $perio[$d] = ['ps' => array_fill(0, 6, ''), 'mg' => array_fill(0, 6, ''), 'bop' => array_fill(0, 6, 0), 'pl' => array_fill(0, 6, 0), 'mov' => '', 'furca' => '', 'aus' => 1]; continue; }
        $molar = $d % 10 >= 6;
        $ps = []; $mg = []; $bop = []; $pl = [];
        for ($i = 0; $i < 6; $i++) {
            $base = $molar ? 4 : 3;
            $ps[] = (string) ($base + (($k + $i) % 3 === 0 ? ($molar && $i % 2 ? 2 : 1) : 0) - (($k + $i) % 4 === 0 ? 1 : 0));
            $mg[] = (string) ($molar ? 1 : 0);
            $bop[] = ($k + $i) % 2 === 0 ? 1 : 0;
            $pl[] = ($k * 3 + $i) % 5 < 3 ? 1 : 0;
        }
        $perio[$d] = ['ps' => $ps, 'mg' => $mg, 'bop' => $bop, 'pl' => $pl, 'mov' => $molar ? '1' : '0', 'furca' => in_array($d, [16, 26, 36, 46], true) ? '1' : '', 'aus' => 0];
    }
    $ix = perio_indices($perio);
    $pdo->prepare('INSERT INTO dental_perio (consultorio_id, paciente_id, creado_por, fecha, datos, bop_pct, placa_pct, ps_media, sitios4, sitios6, diagnostico, notas) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$cid, $pacs[3], $adminId, date('Y-m-d', strtotime('-20 days')), json_encode($perio), $ix['bop'], $ix['placa'], $ix['ps'], $ix['s4'], $ix['s6'],
                   'Periodontitis estadio III, grado B (diabetes, tabaquismo)', 'Plan: raspado y alisado por cuadrantes; reevaluar en 6 semanas.']);
    $ok[] = 'periodontograma';

    // Notas de evolución
    $ev = $pdo->prepare('INSERT INTO dental_evolucion (consultorio_id, paciente_id, fecha, dientes, caras, procedimiento, anestesia, cartuchos, materiales, notas, indicaciones, proxima, creado_por)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ([
        [0, 7, '16', 'O', 'Obturación con resina', 'Lidocaína 2 % con epinefrina', '1', 'Resina A2, adhesivo universal, aislamiento absoluto', 'Caries oclusal moderada, sin compromiso pulpar.', 'Evitar alimentos duros 24 h.', 'Resina del 26 (O, M)'],
        [3, 20, '47', '', 'Extracción simple', 'Mepivacaína 3 %', '2', 'Gasa, sutura 4-0', 'Extracción sin complicaciones. Glucosa capilar 132 mg/dL antes del procedimiento.', 'Hielo 20 min cada hora, dieta blanda, no escupir ni fumar 72 h.', 'Retiro de puntos en 7 días'],
        [3, 13, '47', '', 'Retiro de puntos', '', '', '', 'Cicatrización adecuada.', 'Continuar higiene suave.', 'Raspado y alisado por cuadrantes'],
        [2, 10, '', '', 'Ajuste de ortodoncia', '', '', 'Arco NiTi 0.016', 'Cambio de arco superior e inferior. Buena higiene.', 'Cera en brackets si lastiman.', 'Ajuste en 4 semanas'],
        [1, 3, '36', '', 'Valoración / diagnóstico', '', '', 'Radiografía periapical', 'Prueba de frío negativa, percusión positiva. Lesión periapical.', 'Ibuprofeno 400 mg cada 8 h si hay dolor.', 'Endodoncia del 36'],
    ] as [$p, $dias, $dts, $car, $proc, $an, $cart, $mat, $nt, $ind, $prox]) {
        $ev->execute([$cid, $pacs[$p], date('Y-m-d', strtotime("-$dias days")), $dts ?: null, $car ?: null, $proc, $an ?: null, $cart ?: null, $mat ?: null, $nt, $ind, $prox, $adminId]);
    }
    $ok[] = '5 notas de evolución';

    // Planes de tratamiento (presupuestos) ligados al odontograma
    try {
        $pre = $pdo->prepare('INSERT INTO presupuestos (consultorio_id, folio, paciente_id, medico_id, fecha, vigencia, estado, subtotal, descuento, total, notas, aceptado_en, creado_por)
                              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $it = $pdo->prepare('INSERT INTO presupuesto_items (presupuesto_id, servicio_id, descripcion, diente, caras, cantidad, precio, importe, estado, realizado_en, realizado_por, tratamiento, orden)
                             VALUES (?,?,?,?,?,1,?,?,?,?,?,?,?)');
        $planes = [
            [0, 0, 'aceptado', 15, 'Plan restaurador e implante. Pagos en abonos.', 500, [
                ['Obturación', '16', 'O', 'realizado', 'obturacion'], ['Obturación', '26', 'O,M', 'pendiente', 'obturacion'], ['Implante', '46', null, 'pendiente', 'implante']], [[12, 5000, 'Transferencia'], [7, 900, 'Tarjeta']]],
            [1, 0, 'propuesto', 3, 'Endodoncia y corona del 36.', 0, [
                ['Endodoncia', '36', null, 'pendiente', 'endodoncia'], ['Corona', '36', null, 'pendiente', 'corona']], []],
            [6, 0, 'borrador', 0, 'Selladores en primeros molares permanentes.', 0, [
                ['Sellante', '16', 'O', 'pendiente', 'sellante'], ['Sellante', '26', 'O', 'pendiente', 'sellante'], ['Sellante', '36', 'O', 'pendiente', 'sellante'], ['Sellante', '46', 'O', 'pendiente', 'sellante']], []],
            [7, 0, 'propuesto', 5, 'Puente fijo 34-37 en zirconia.', 1000, [
                ['Corona', '34', null, 'pendiente', 'corona'], ['Corona', '37', null, 'pendiente', 'corona'], ['Puente (pónticos 35-36)', '35-36', null, 'pendiente', 'protesis']], []],
        ];
        foreach ($planes as [$p, $m, $est, $dias, $nota, $desc, $items, $abonos]) {
            $sub = 0.0;
            foreach ($items as $x) $sub += $srv[$x[0]]['precio'] ?? 9000;
            $fecha = date('Y-m-d', strtotime("-$dias days"));
            $pre->execute([$cid, presupuesto_siguiente_folio(), $pacs[$p], $meds[$m], $fecha, date('Y-m-d', strtotime("$fecha +30 days")), $est,
                           $sub, $desc, $sub - $desc, $nota, $est === 'aceptado' ? "$fecha 12:00:00" : null, $adminId]);
            $preId = (int) $pdo->lastInsertId();
            foreach ($items as $o => [$srvN, $dte, $caras, $iest, $trat]) {
                $precio = $srv[$srvN]['precio'] ?? 9000;
                $it->execute([$preId, $srv[$srvN]['id'] ?? null, $srvN . ' · diente ' . $dte . ($caras ? " ($caras)" : ''), $dte, $caras, $precio, $precio,
                              $iest, $iest === 'realizado' ? date('Y-m-d H:i:s', strtotime('-7 days 11:00')) : null, $iest === 'realizado' ? $meds[$m] : null, $trat, $o]);
                if (ctype_digit($dte)) {
                    $pdo->prepare("UPDATE odontograma_marcas SET presupuesto_id = ? WHERE consultorio_id = ? AND paciente_id = ? AND diente = ? AND estado = ? AND condicion IN ('requerido','realizado')")
                        ->execute([$preId, $cid, $pacs[$p], $dte, $trat]);
                }
            }
            foreach ($abonos as [$d, $monto, $met]) {
                $pdo->prepare('INSERT INTO presupuesto_pagos (consultorio_id, presupuesto_id, fecha, monto, metodo, notas, usuario_id) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$cid, $preId, date('Y-m-d', strtotime("-$d days")), $monto, $met, 'Abono (demo)', $adminId]);
            }
        }
        $ok[] = count($planes) . ' planes de tratamiento';
    } catch (Throwable $e) { $ok[] = 'presupuestos: ' . $e->getMessage(); }

    // Receta postextracción
    try {
        asegurar_recetas();
        $pdo->prepare('INSERT INTO recetas (consultorio_id, paciente_id, medico_id, diagnostico, indicaciones) VALUES (?,?,?,?,?)')
            ->execute([$cid, $pacs[3], $meds[0], 'K05.3 Periodontitis crónica · extracción del 47', 'Hielo local las primeras 24 h. Dieta blanda. No fumar.']);
        $rid = (int) $pdo->lastInsertId();
        $ri = $pdo->prepare('INSERT INTO receta_items (receta_id, medicamento, dosis, via, frecuencia, duracion) VALUES (?,?,?,?,?,?)');
        foreach ([['Amoxicilina 500 mg', '1 cápsula', 'Oral', 'cada 8 horas', '7 días'], ['Ibuprofeno 400 mg', '1 tableta', 'Oral', 'cada 8 horas con alimentos', '3 días'],
                  ['Clorhexidina 0.12 %', '15 ml', 'Enjuague', 'cada 12 horas', '10 días']] as $x) $ri->execute(array_merge([$rid], $x));
        receta_token($rid, $cid);
        $ok[] = '1 receta';
    } catch (Throwable $e) { $ok[] = 'receta: ' . $e->getMessage(); }

    // Cobros
    try {
        $f = $pdo->prepare('INSERT INTO facturas (consultorio_id, folio, paciente_id, medico_id, fecha, subtotal, descuento, total, estado, metodo_pago) VALUES (?,?,?,?,?,?,0,?,?,?)');
        $fi = $pdo->prepare('INSERT INTO factura_items (factura_id, descripcion, cantidad, precio, importe) VALUES (?,?,1,?,?)');
        foreach ([[4, 'Profilaxis', 700, 'pagada', 'Tarjeta'], [3, 'Extracción del 47', 900, 'pagada', 'Efectivo'], [2, 'Ajuste de ortodoncia', 800, 'pagada', 'Transferencia'],
                  [1, 'Valoración', 400, 'pagada', 'Efectivo'], [8, 'Blanqueamiento', 4000, 'pendiente', null], [9, 'Profilaxis', 700, 'pagada', 'Tarjeta']] as $k => [$p, $con, $tot, $est, $met]) {
            $f->execute([$cid, 'DEMO-D' . str_pad((string) ($k + 1), 4, '0', STR_PAD_LEFT) . '-' . $cid, $pacs[$p], $meds[$p === 2 ? 1 : 0], date('Y-m-d', strtotime('-' . ($k * 2) . ' days')), $tot, $tot, $est, $met]);
            $fi->execute([(int) $pdo->lastInsertId(), $con, $tot, $tot]);
        }
        $ok[] = '6 cobros';
    } catch (Throwable $e) { $ok[] = 'cobros: ' . $e->getMessage(); }

    // Reseñas
    try {
        asegurar_encuestas();
        $at = $pdo->prepare("SELECT id, paciente_id, medico_id FROM citas WHERE consultorio_id = ? AND estado = 'atendida' ORDER BY fecha DESC LIMIT 6");
        $at->execute([$cid]);
        $com = ['No me dolió nada la resina, muy cuidadosa la doctora.', 'Me explicaron el plan diente por diente con el odontograma.', 'Muy puntuales con la ortodoncia.',
                'Clínica muy limpia y me dieron mi presupuesto por escrito.', 'Buen trato, aunque esperé un poco.', 'Tardaron en recibirme.'];
        foreach ($at->fetchAll() as $k => $c) {
            $est = [5, 5, 5, 4, 4, 3][$k] ?? 5;
            $pdo->prepare("INSERT INTO resenas (consultorio_id, cita_id, paciente_id, medico_id, token, estrellas, comentario, estado, invitada_en, respondida_en, puntualidad, trato, explicacion, instalaciones, nps, enviada_en, enviada_por)
                           VALUES (?,?,?,?,?,?,?, 'publicada', NOW(), NOW(), ?,?,?,?,?, NOW(), 'correo')")
                ->execute([$cid, $c['id'], $c['paciente_id'], $c['medico_id'], bin2hex(random_bytes(16)), $est, $com[$k], max(2, $est - ($k === 5 ? 2 : 0)), $est, $est, 5, [10, 10, 9, 9, 8, 5][$k]]);
        }
        $ok[] = 'reseñas con encuesta';
    } catch (Throwable $e) { $ok[] = 'reseñas: ' . $e->getMessage(); }

    return $ok;
}
