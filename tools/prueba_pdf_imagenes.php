<?php
declare(strict_types=1);

/**
 * Fotos adentro de los PDF. Paso FJ.10.
 *
 * El motor de PDF propio (Hostinger no tiene Composer, S5) no insertaba
 * imágenes: por eso ningún PDF de la plataforma llevaba fotos. El informe del
 * turno de Los Azules (FJ.11) lleva las dos fotos de cada baño. Un JPEG entra
 * tal cual (DCTDecode); un WebP o un PNG se convierte con GD si está; lo que
 * no se puede insertar va como un recuadro que dice por qué, y el PDF sale
 * igual.
 *
 * No necesita base ni servidor: es el motor solo. El PDF que arma queda en
 * node_modules/.camca-pdf-imagenes/ para mirarlo.
 *
 * Uso:
 *   npm run build
 *   php tools/prueba_pdf_imagenes.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
define('CAMCA_BOOT', true);
$raiz = dirname(__DIR__);
if (!is_file($raiz . '/dist/api/lib/Pdf.php')) { fwrite(STDERR, "Falta dist/api. Corré primero:  npm run build\n"); exit(1); }
require $raiz . '/dist/api/lib/Pdf.php';

$fallas = 0;
$ok = static function (bool $c, string $t, string $x = '') use (&$fallas): void {
    echo ($c ? '  ok   ' : '  FALLA') . '  ' . $t . ($x !== '' ? '   ' . $x : '') . PHP_EOL;
    if (!$c) $fallas++;
};
$titulo = static fn(string $t) => print(PHP_EOL . $t . PHP_EOL);
$salida = $raiz . '/node_modules/.camca-pdf-imagenes';
@mkdir($salida, 0777, true);
foreach (glob($salida . '/cache/*') ?: [] as $f) @unlink($f);

// ===========================================================================
$titulo('1. Las fotos de prueba');
$foto = static function (int $w, int $h, array $rgb, string $formato): string {
    $i = imagecreatetruecolor($w, $h);
    imagefill($i, 0, 0, imagecolorallocate($i, ...$rgb));
    imagefilledrectangle($i, (int) ($w * .3), (int) ($h * .2), (int) ($w * .7), (int) ($h * .9), imagecolorallocate($i, 255, 255, 255));
    ob_start();
    match ($formato) { 'jpg' => imagejpeg($i, null, 75), 'png' => imagepng($i), 'webp' => imagewebp($i, null, 75) };
    return (string) ob_get_clean();
};
$exterior = $foto(750, 1000, [40, 150, 70], 'jpg');     // vertical, como las de la app
$interior = $foto(750, 1000, [70, 70, 70], 'jpg');
$apaisada = $foto(1000, 600, [30, 90, 160], 'jpg');
$webp = $foto(1000, 750, [200, 120, 40], 'webp');
$png = $foto(400, 300, [160, 40, 120], 'png');
$basura = 'esto no es una foto ' . random_bytes(300);
$ok(true, 'JPEG verticales y apaisada, un WebP, un PNG y un archivo dañado');

$titulo('2. Leer un JPEG sin GD');
$i = Pdf::infoJpeg($exterior);
$ok($i === ['ancho' => 750, 'alto' => 1000, 'espacio' => 'DeviceRGB'], 'el tamaño y el color salen del encabezado del JPEG', json_encode($i));
$ok(Pdf::infoJpeg($webp) === null && Pdf::infoJpeg($png) === null && Pdf::infoJpeg($basura) === null, 'WebP, PNG y basura no son JPEG');
$ok(Pdf::infoJpeg(substr($exterior, 0, 40)) === null, 'un JPEG cortado antes del tamaño, tampoco');

$titulo('3. Convertir lo que no es JPEG');
$conv = Pdf::comoJpeg($webp, $salida . '/cache');
$ok($conv !== null && Pdf::infoJpeg($conv) !== null && Pdf::infoJpeg($conv)['ancho'] === 1000, 'el WebP pasa a JPEG con GD, del mismo tamaño');
$cacheado = $salida . '/cache/' . hash('sha256', $webp) . '.jpg';
$ok(is_file($cacheado), 'y la conversión queda guardada por su huella');
$ok(Pdf::comoJpeg($webp, $salida . '/cache') === file_get_contents($cacheado), 'la segunda vez sale de lo guardado');
$ok(Pdf::comoJpeg($exterior) === $exterior, 'un JPEG pasa tal cual, sin recomprimir');
$ok(Pdf::comoJpeg($basura) === null, 'la basura no se convierte en nada');

// ===========================================================================
$titulo('4. Un PDF con fotos, recuadros y varias páginas');
$pdf = new Pdf();
$pdf->texto('INFORME DE TURNO — PRUEBA DE FOTOS', 14, true);
$pdf->texto('Baño 13 · 07:27 · Tamberías', 11, true);
$pdf->fotos([['jpeg' => $exterior, 'pie' => 'Por fuera'], ['jpeg' => $interior, 'pie' => 'Por dentro']]);
$pdf->texto('Parada con una foto WebP y una que no se pudo leer', 11, true);
$pdf->fotos([['jpeg' => Pdf::comoJpeg($webp), 'pie' => 'Foto de la parada (WebP convertida)'],
             ['jpeg' => Pdf::comoJpeg($basura), 'pie' => 'Otra foto', 'falta' => 'Foto dañada: no se pudo leer']]);
$pdf->fotos([['jpeg' => null, 'pie' => 'Por fuera', 'falta' => 'Pendiente: todavía no subió'], ['jpeg' => $apaisada, 'pie' => 'Por dentro']]);
for ($k = 1; $k <= 6; $k++) {
    $pdf->reservar(11 * 1.35 + Pdf::altoFotos());
    $pdf->texto("Baño $k", 11, true);
    $pdf->fotos([['jpeg' => $exterior, 'pie' => 'Por fuera'], ['jpeg' => $interior, 'pie' => 'Por dentro']]);
}
$b = $pdf->salida();
file_put_contents($salida . '/fotos.pdf', $b);

$ok(str_starts_with($b, '%PDF-1.4') && str_ends_with($b, "%%EOF\n"), 'empieza y termina como un PDF');
// La tabla xref tiene que apuntar exactamente al comienzo de cada objeto.
preg_match('/startxref\n(\d+)\n/', $b, $m);
$xref = (int) $m[1];
preg_match('/^xref\n0 (\d+)\n/', substr($b, $xref), $mx);
$total = (int) $mx[1];
$malos = 0;
$entradas = explode("\n", substr($b, $xref + strlen("xref\n0 $total\n")));
for ($id = 1; $id < $total; $id++) {
    $off = (int) substr($entradas[$id], 0, 10);
    if (!str_starts_with(substr($b, $off, 20), "$id 0 obj")) $malos++;
}
$ok($malos === 0, 'cada entrada de la tabla xref apunta a su objeto', ($total - 1) . ' objetos');
preg_match_all('/<< \/Type \/XObject \/Subtype \/Image \/Width (\d+) \/Height (\d+) .*?\/Length (\d+) >>\nstream\n/s', $b, $ims, PREG_OFFSET_CAPTURE);
$ok(count($ims[0]) === 16, 'dieciséis fotos insertadas: 2 + 1 convertida + 1 + 6×2 (las dos que faltan van como recuadro)', (string) count($ims[0]));
$largosBien = 0;
foreach ($ims[0] as $k => $im) {
    $ini = $im[1] + strlen($im[0]);
    $largo = (int) $ims[3][$k][0];
    if (substr($b, $ini + $largo, 10) === "\nendstream") $largosBien++;
}
$ok($largosBien === 16, 'el largo declarado de cada imagen es exactamente el de sus bytes');
$ok(substr_count($b, '/Filter /DCTDecode') === 16, 'todas como JPEG (DCTDecode)');
preg_match_all('/\/Type \/Page \/Parent/', $b, $pags);
$ok(count($pags[0]) >= 3, 'el contenido pasa a otras páginas solo', count($pags[0]) . ' páginas');
preg_match_all('/\/XObject << (.*?) >>/', $b, $xo);
$ok(count($xo[0]) === count($pags[0]), 'cada página tiene las imágenes en sus recursos');
$ok(str_contains($b, '(Foto da') && str_contains($b, '(Pendiente: todav'), 'lo que falta dice por qué, en vez de un hueco');
// Ningún título queda solo al pie: después del último «Baño N» de cada
// página tiene que venir una foto o un recuadro en esa misma página.
$solos = 0;
foreach (preg_split('/\d+ 0 obj\n<< \/Length \d+ >>\nstream\n/', $b) as $k => $flujo) {
    if ($k === 0) continue;
    $flujo = explode('endstream', $flujo)[0];
    $ultimo = strrpos($flujo, '(Ba');
    if ($ultimo !== false && !preg_match('/ Do Q| re S/', substr($flujo, $ultimo))) $solos++;
}
$ok($solos === 0, 'ningún título de baño queda solo al pie de una página');
// Y ninguna foto pisa el título de arriba: entre el renglón del título y el
// borde de arriba de la foto que sigue hay aire.
preg_match_all('/\/F2 [\d.]+ Tf [\d.]+ ([\d.]+) Td \([^)]*\) Tj ET\nq [\d.]+ 0 0 ([\d.]+) [\d.]+ ([\d.]+) cm/', $b, $pegadas, PREG_SET_ORDER);
$pisa = count(array_filter($pegadas, static fn($p) => (float) $p[3] + (float) $p[2] > (float) $p[1] - 3));
$ok($pisa === 0, 'ninguna foto pisa el renglón de arriba', count($pegadas) . ' fotos justo debajo de un título');

// ===========================================================================
$titulo('5. Una etiqueta larga no pisa el valor');
$f = new Pdf();
$f->fila('Limpieza y mantenimiento de baño químico con un nombre largo', '3 baños · Baños N.º 13, 04, 99');
$f->texto('Lo que sigue', 10);
$bf = $f->salida();
preg_match_all('/BT \/F1 [\d.]+ Tf ([\d.]+) ([\d.]+) Td \(([^)]*)\) Tj ET/', $bf, $et, PREG_SET_ORDER);
$renglones = array_values(array_filter($et, static fn($m) => (float) $m[1] === 45.0 && $m[3] !== 'Lo que sigue'));
$anchoMax = max(array_map(static fn($m) => Pdf::anchoTexto(mb_convert_encoding($m[3], 'UTF-8', 'Windows-1252'), 10, false), $renglones));
$ok(count($renglones) >= 2 && $anchoMax <= 175 - 8, 'la etiqueta se parte en renglones que no llegan al valor', count($renglones) . ' renglones, el más ancho ' . round($anchoMax) . ' pt');
$sigue = array_values(array_filter($et, static fn($m) => $m[3] === 'Lo que sigue'))[0] ?? null;
$ok($sigue !== null && (float) $sigue[2] < (float) end($renglones)[2], 'y lo que sigue va debajo del último renglón de la etiqueta');

echo PHP_EOL . 'El PDF: ' . $salida . '/fotos.pdf' . PHP_EOL;
echo PHP_EOL . ($fallas === 0 ? 'FOTOS EN LOS PDF (FJ.10): TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
