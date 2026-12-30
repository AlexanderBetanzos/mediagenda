<?php
/**
 * País, moneda, zona horaria y teléfono de cada consultorio.
 *
 * El producto se usa en cualquier país: al registrarse se elige el país y de ahí
 * salen la moneda, la zona horaria y la lada, que se pueden cambiar una por una.
 * Los datos viven en paises_datos.php. Lo que cobra la plataforma (planes,
 * timbres, mensajes) es aparte y siempre va en MXN.
 */

function paises_datos(): array
{
    static $d = null;
    return $d ??= require __DIR__ . '/paises_datos.php';
}

/** Código => nombre en el idioma actual, en orden alfabético. $que: 'paises' | 'monedas'. */
function paises_nombres(string $que): array
{
    $i = idioma_actual() === 'en' ? 1 : 0;
    $o = array_map(fn ($r) => $r[$i], paises_datos()[$que]);
    if ($i === 1 && $que === 'paises') asort($o);
    return $o;
}

/** Datos de un país; México si el código no existe. */
function pais_info(string $iso): array
{
    $p = paises_datos()['paises'];
    $r = $p[$iso] ?? $p['MX'];
    return ['moneda' => $r[2], 'lada' => $r[3], 'zona' => $r[4]];
}

/** País del consultorio. Las cuentas anteriores a este ajuste lo deducen de su zona horaria. */
function pais_actual(): string
{
    $c = (string) cfg('pais', '');
    if (isset(paises_datos()['paises'][$c])) return $c;
    try {
        $c = (new DateTimeZone((string) cfg('zona_horaria', 'America/Mexico_City')))->getLocation()['country_code'] ?? '';
    } catch (Throwable $e) { $c = ''; }
    return isset(paises_datos()['paises'][$c]) ? $c : 'MX';
}

/** Zonas horarias de un país, la habitual primero. */
function zonas_de_pais(string $iso): array
{
    $def = pais_info($iso)['zona'];
    return array_values(array_unique(array_merge([$def], DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $iso) ?: [])));
}

function zona_valida(string $z): bool
{
    if ($z === '' || !preg_match('#^(UTC|[A-Za-z_]+(/[A-Za-z0-9_+\-]+)+)$#', $z)) return false;
    try { new DateTimeZone($z); return true; } catch (Throwable $e) { return false; }
}

/** Símbolo y decimales de una moneda (la del consultorio si no se indica). */
function moneda_info(?string $iso = null): array
{
    $iso = $iso ?: moneda();
    $r = paises_datos()['monedas'][$iso] ?? null;
    return ['simbolo' => $r[2] ?? $iso . ' ', 'dec' => $r[3] ?? 2];
}

/**
 * Limpia país, moneda y zona de un formulario. Lo que no sea válido cae a lo
 * habitual del país elegido.
 */
function regional_de_post(array $post, string $paisDef = 'MX'): array
{
    $txt  = fn ($k) => is_string($post[$k] ?? null) ? $post[$k] : '';
    $pais = isset(paises_datos()['paises'][$txt('pais')]) ? $txt('pais') : $paisDef;
    $info = pais_info($pais);
    return [
        'pais'         => $pais,
        'moneda'       => isset(paises_datos()['monedas'][$txt('moneda')]) ? $txt('moneda') : $info['moneda'],
        'zona_horaria' => zona_valida($txt('zona_horaria')) ? $txt('zona_horaria') : $info['zona'],
    ];
}

/** <option> de zonas: primero las del país, luego todas las demás. */
function zonas_opciones(string $pais, string $actual): string
{
    $delPais = zonas_de_pais($pais);
    $todas   = DateTimeZone::listIdentifiers();
    if (!in_array($actual, $delPais, true) && !in_array($actual, $todas, true)) $todas[] = $actual;
    $marcada = false;
    $op = function (string $z) use ($actual, &$marcada): string {
        $sel = !$marcada && $z === $actual;
        if ($sel) $marcada = true;
        return '<option value="' . e($z) . '"' . ($sel ? ' selected' : '') . '>' . e(str_replace('_', ' ', $z)) . '</option>';
    };
    return '<optgroup label="' . et('De tu país') . '" data-del-pais>' . implode('', array_map($op, $delPais)) . '</optgroup>'
         . '<optgroup label="' . et('Todas') . '">' . implode('', array_map($op, $todas)) . '</optgroup>';
}

/**
 * Los tres selectores (país, moneda y zona horaria) con su script: al cambiar de
 * país se proponen su moneda, su zona y su lada. Con $detectar se parte de la
 * zona horaria del navegador.
 */
function regional_campos(array $v, string $col, bool $detectar = false): string
{
    $opc = function (array $lista, string $actual, bool $conCodigo): string {
        $h = '';
        foreach ($lista as $k => $n) {
            $h .= '<option value="' . e($k) . '"' . ($k === $actual ? ' selected' : '') . '>' . e($conCodigo ? $k . ' · ' . $n : $n) . '</option>';
        }
        return $h;
    };
    $js = [];
    foreach (array_keys(paises_datos()['paises']) as $k) {
        $i = pais_info($k);
        $js[$k] = [$i['moneda'], $i['lada'], zonas_de_pais($k)];
    }
    ob_start(); ?>
    <div class="col-12">
        <label class="form-label" for="regPais"><?= et('País') ?></label>
        <select name="pais" id="regPais" class="form-select"><?= $opc(paises_nombres('paises'), $v['pais'], false) ?></select>
    </div>
    <div class="<?= e($col) ?>">
        <label class="form-label" for="regMoneda"><?= et('Moneda') ?></label>
        <select name="moneda" id="regMoneda" class="form-select"><?= $opc(paises_nombres('monedas'), $v['moneda'], true) ?></select>
    </div>
    <div class="<?= e($col) ?>">
        <label class="form-label" for="regZona"><?= et('Zona horaria') ?></label>
        <select name="zona_horaria" id="regZona" class="form-select"><?= zonas_opciones($v['pais'], $v['zona_horaria']) ?></select>
    </div>
    <script>
    (function () {
        var P = <?= json_encode($js, JSON_UNESCAPED_SLASHES) ?>;
        var pais = document.getElementById('regPais'), mon = document.getElementById('regMoneda'), zona = document.getElementById('regZona');
        function aplicar(tz) {
            var d = P[pais.value]; if (!d) return;
            mon.value = d[0];
            var g = zona.querySelector('[data-del-pais]');
            g.textContent = '';
            d[2].forEach(function (z) { var o = document.createElement('option'); o.value = z; o.textContent = z.replace(/_/g, ' '); g.appendChild(o); });
            zona.selectedIndex = Math.max(0, d[2].indexOf(tz));
            var lada = document.querySelector('input[name="pais_lada"]');
            if (lada) lada.value = d[1];
        }
        pais.addEventListener('change', function () { aplicar(''); });
        <?php if ($detectar): ?>
        try {
            // Algunos navegadores todavía usan los nombres viejos.
            var viejos = { 'America/Buenos_Aires': 'America/Argentina/Buenos_Aires', 'America/Indianapolis': 'America/Indiana/Indianapolis',
                           'Asia/Calcutta': 'Asia/Kolkata', 'Asia/Saigon': 'Asia/Ho_Chi_Minh', 'Asia/Katmandu': 'Asia/Kathmandu',
                           'Asia/Rangoon': 'Asia/Yangon', 'Europe/Kiev': 'Europe/Kyiv', 'America/Godthab': 'America/Nuuk' };
            var tz = Intl.DateTimeFormat().resolvedOptions().timeZone; tz = viejos[tz] || tz;
            // Primero el país donde es la zona habitual; si no, cualquiera que la tenga.
            var ks = Object.keys(P);
            var k = ks.find(function (x) { return P[x][2][0] === tz; }) || ks.find(function (x) { return P[x][2].indexOf(tz) >= 0; });
            if (k) { pais.value = k; aplicar(tz); }
        } catch (e) {}
        <?php endif; ?>
    })();
    </script>
    <?php
    return (string) ob_get_clean();
}

/* ------------------------------------------------------------------ *
 *  Hora
 * ------------------------------------------------------------------ */

/** Cambia el desfase de la sesión MySQL y devuelve el anterior. */
function db_hora(string $desfase): string
{
    static $actual = '-06:00';   // el que pone db() al conectar
    $previo = $actual;
    if ($desfase !== $actual) {
        try { db()->exec('SET time_zone = ' . db()->quote($desfase)); $actual = $desfase; }
        catch (Throwable $e) { /* sin permiso: se queda como estaba */ }
    }
    return $previo;
}

/**
 * Pone PHP y MySQL en la hora del consultorio activo, para que "hoy" y "ahora"
 * sean los suyos. Hay que llamarla cada vez que se cambia de consultorio.
 */
function aplicar_zona_horaria(): void
{
    $z = (string) cfg('zona_horaria', 'America/Mexico_City');
    date_default_timezone_set(zona_valida($z) ? $z : 'America/Mexico_City');
    db_hora(date('P'));
}

/** ¿Son horas de escribirle a un paciente (9:00 a 20:59) donde está el consultorio? */
function es_hora_de_avisar(): bool
{
    $h = (int) date('G');
    return $h >= 9 && $h < 21;
}

/* ------------------------------------------------------------------ *
 *  Teléfonos
 * ------------------------------------------------------------------ */

function lada_actual(): string
{
    return preg_replace('/\D/', '', (string) cfg('pais_lada', '52')) ?: '52';
}

/** Dígitos que puede tener como máximo un número local, según la lada. */
function tel_max_local(string $lada): int
{
    if (in_array($lada, ['45', '47', '53', '65'], true)) return 8;
    if (in_array($lada, ['297', '354', '501', '592', '597', '599', '670', '673', '679', '960'], true)) return 7;
    if (in_array($lada, ['43', '49', '55', '62', '86'], true)) return 11;
    return 10;
}

/** ¿Sirve este teléfono (solo dígitos)? En México son 10 exactos; fuera, de 6 a 15. */
function tel_valido(string $digitos): bool
{
    $n = strlen($digitos);
    return lada_actual() === '52' ? $n === 10 : ($n >= 6 && $n <= 15);
}

function tel_error(): string
{
    return lada_actual() === '52'
        ? t('El teléfono debe tener exactamente 10 dígitos (solo números).')
        : t('El teléfono no es válido.');
}

/** Atributos del <input> de teléfono, con la misma regla que tel_valido(). */
function tel_atributos(): string
{
    if (lada_actual() !== '52') return 'inputmode="tel" maxlength="24" minlength="6"';
    return 'inputmode="numeric" maxlength="10" minlength="10" pattern="[0-9]{10}"'
         . ' oninput="this.value=this.value.replace(/\D/g,\'\').slice(0,10)"'
         . ' title="' . e(t('Ingresa 10 dígitos, solo números')) . '"';
}
