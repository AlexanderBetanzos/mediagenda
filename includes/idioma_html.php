<?php
/**
 * Traducción de páginas de marketing escritas directo en español (landing y
 * páginas por especialidad), sin envolver cada frase en t().
 *
 * Uso:  idioma_html_inicio($marca);  antes de imprimir la página.
 *
 * En español no hace nada. En inglés captura la salida y cambia SOLO los textos
 * que estén en lang/landing_en.php; lo que no esté se queda en español. No usar
 * en pantallas con datos de pacientes: podría traducir algo que escribió alguien.
 *
 * Claves del diccionario: el texto visible con espacios simples, "{marca}" en
 * lugar del nombre del producto y "#" en lugar de cada número.
 */

/** Empieza a traducir la salida si el idioma activo no es español. */
function idioma_html_inicio(string $marca): void
{
    if (idioma_actual() === 'es') return;
    ob_start(fn (string $html): string => idioma_html($html, $marca));
}

/** Traduce los textos y los atributos visibles de un HTML completo. */
function idioma_html(string $html, string $marca): string
{
    $f = __DIR__ . '/../lang/landing_' . idioma_actual() . '.php';
    $dic = is_file($f) ? (require $f) : [];
    if (!$dic) return $html;

    // Bloques que no se tocan (script/style/comentarios), etiquetas y texto.
    $partes = preg_split('~(<script\b.*?</script>|<style\b.*?</style>|<!--.*?-->|<[^>]+>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($partes === false) return $html;
    foreach ($partes as $i => $p) {
        if ($p === '') continue;
        if ($i % 2 === 0) {
            $partes[$i] = idioma_html_texto($p, $dic, $marca);
        } elseif (!preg_match('~^<(script|style|!--)~i', $p)) {
            $partes[$i] = preg_replace_callback(
                '~(\s(?:title|alt|aria-label|placeholder|content|data-bs-title)=")([^"]+)(")~i',
                fn ($m) => $m[1] . idioma_html_texto($m[2], $dic, $marca) . $m[3],
                $p
            ) ?? $p;
        }
    }
    return implode('', $partes);
}

/** Traduce un fragmento conservando los espacios de los extremos. */
function idioma_html_texto(string $txt, array $dic, string $marca): string
{
    if (!preg_match('/^(\s*)(.*?)(\s*)$/su', $txt, $m) || $m[2] === '') return $txt;
    $clave = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $clave = trim(preg_replace('/\s+/u', ' ', $clave));
    if ($marca !== '') $clave = str_replace($marca, '{marca}', $clave);
    preg_match_all('/\d+(?:[.,]\d+)*/', $clave, $nums);
    $clave = preg_replace('/\d+(?:[.,]\d+)*/', '#', $clave);
    if (!isset($dic[$clave])) return $txt;

    $n = 0;
    $res = preg_replace_callback('/#/', function () use (&$n, $nums) { return $nums[0][$n++] ?? '#'; }, $dic[$clave]);
    return $m[1] . e(str_replace('{marca}', $marca, $res)) . $m[3];
}
