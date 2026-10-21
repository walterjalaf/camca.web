<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Generador de PDF mínimo, sin dependencias. Obj. 1, paso F1.7 (supuesto S5).
 *
 * POR QUÉ ESTO Y NO UNA LIBRERÍA:
 *
 * Hostinger compartido no tiene Composer ni binarios como wkhtmltopdf, y el
 * preflight todavía no confirmó qué permite `disable_functions`. Vendorizar una
 * librería completa para armar un formulario de dos páginas con texto y líneas
 * trae un problema de licencia, uno de actualización y ~300 kB en el FTP de
 * cada deploy.
 *
 * QUÉ HACE Y QUÉ NO:
 *
 * Hace texto en Helvetica, negrita, líneas y tablas de dos columnas con salto
 * de página automático. NO hace colores de fondo ni tipografías propias. Es
 * deliberado: un R28 es un formulario, no un folleto, y lo que tiene que hacer
 * es imprimirse igual en cualquier lado y ser legible dentro de diez años.
 *
 * Imágenes, SÓLO JPEG (Fase 5, FJ.10): el informe del turno de Los Azules
 * lleva las dos fotos de cada baño, que es lo que el cliente recibe hoy. Un
 * JPEG entra tal cual al PDF (DCTDecode), sin decodificarlo ni depender de
 * nada del hosting. Lo que no es JPEG (las fotos WebP de las paradas) se
 * convierte con GD si está; si no se puede, va un recuadro que lo dice y el
 * PDF sale igual.
 *
 * El HTML sigue siendo la fuente única de la presentación (S5). Esto arma el
 * PDF desde los MISMOS datos, no desde otra plantilla: dos plantillas para el
 * mismo documento divergen, y la que diverge es siempre la que nadie mira.
 *
 * Las fuentes base de PDF usan WinAnsi (CP1252), así que el texto se convierte.
 * Lo que no entra en CP1252 —que en castellano es casi nada— se translitera en
 * vez de salir como un cuadradito.
 */
final class Pdf
{
    // A4 en puntos: 72 pt = 1 pulgada.
    private const ANCHO = 595.28;
    private const ALTO  = 841.89;
    private const MARGEN_X = 45.0;
    private const MARGEN_SUP = 50.0;
    private const MARGEN_INF = 55.0;

    private array $paginas = [];
    private string $actual = '';
    private float $y;
    /** @var list<array{datos: string, ancho: int, alto: int, espacio: string}> */
    private array $imagenes = [];

    public function __construct()
    {
        $this->nuevaPagina();
    }

    public function nuevaPagina(): void
    {
        if ($this->actual !== '') $this->paginas[] = $this->actual;
        $this->actual = '';
        $this->y = self::ALTO - self::MARGEN_SUP;
    }

    /** Espacio restante antes del pie. */
    public function restante(): float
    {
        return $this->y - self::MARGEN_INF;
    }

    private function asegurar(float $alto): void
    {
        if ($this->restante() < $alto) $this->nuevaPagina();
    }

    /**
     * Pasa a otra página si lo que sigue no entra entero. Para que el título
     * de un baño no quede solo al pie y sus fotos en la página siguiente.
     */
    public function reservar(float $alto): void
    {
        $this->asegurar($alto);
    }

    public function texto(string $s, float $tam = 10.0, bool $negrita = false, ?float $x = null, float $interlineado = 1.35): void
    {
        $this->asegurar($tam * $interlineado);
        $x ??= self::MARGEN_X;
        $this->y -= $tam * $interlineado;
        $this->actual .= sprintf(
            "BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n",
            $negrita ? 'F2' : 'F1', $tam, $x, $this->y, self::escapar($s)
        );
    }

    /** Texto que se parte en renglones a lo ancho de la hoja (FJ.12: las observaciones). */
    public function parrafo(string $s, float $tam = 10.0, bool $negrita = false): void
    {
        foreach (self::partir($s, self::anchoUtil(), $tam, $negrita) as $l) $this->texto($l, $tam, $negrita);
    }

    /** Texto alineado a la derecha del ancho útil. */
    public function textoDerecha(string $s, float $tam = 10.0, bool $negrita = false): void
    {
        $ancho = self::anchoTexto($s, $tam, $negrita);
        $this->texto($s, $tam, $negrita, self::ANCHO - self::MARGEN_X - $ancho);
    }

    /**
     * Fila de etiqueta y valor. El valor se parte solo si no entra, y la
     * etiqueta también: una larga pisaba el valor (FJ.11).
     *
     * Es el 90 % de un formulario: sin esto habría que calcular posiciones a
     * mano en cada campo, que es justo donde un documento sale con el texto
     * pisado y nadie lo nota hasta que lo imprime el cliente.
     */
    public function fila(string $etiqueta, string $valor, float $tam = 10.0): void
    {
        $xEtiqueta = self::MARGEN_X;
        $xValor = self::MARGEN_X + 175.0;
        $anchoValor = self::ANCHO - self::MARGEN_X - $xValor;

        $lineas = self::partir($valor, $anchoValor, $tam, false);
        $lineasEtiqueta = self::partir($etiqueta, $xValor - $xEtiqueta - 8.0, $tam, false);
        $this->asegurar($tam * 1.35 * max(1, count($lineas), count($lineasEtiqueta)));

        $yInicio = $this->y;
        foreach ($lineasEtiqueta as $l) {
            $this->y -= $tam * 1.35;
            $this->actual .= sprintf(
                "BT /F1 %.2f Tf %.2f %.2f Td (%s) Tj ET\n",
                $tam, $xEtiqueta, $this->y, self::escapar($l)
            );
        }
        $yEtiqueta = $this->y;

        $this->y = $yInicio;
        foreach ($lineas as $l) {
            $this->y -= $tam * 1.35;
            $this->actual .= sprintf(
                "BT /F2 %.2f Tf %.2f %.2f Td (%s) Tj ET\n",
                $tam, $xValor, $this->y, self::escapar($l)
            );
        }
        $this->y = min($this->y, $yEtiqueta);
    }

    /** @param string|null $rgb color del trazo como "r g b" de 0 a 1; negro si no se dice */
    public function linea(float $grosor = 0.6, ?string $rgb = null): void
    {
        $this->asegurar(6);
        $this->y -= 4;
        $this->actual .= ($rgb !== null ? $rgb . " RG\n" : '') . sprintf(
            "%.2f w %.2f %.2f m %.2f %.2f l S\n",
            $grosor, self::MARGEN_X, $this->y, self::ANCHO - self::MARGEN_X, $this->y
        ) . ($rgb !== null ? "0 G\n" : '');
        $this->y -= 4;
    }

    public function espacio(float $pt = 8.0): void
    {
        $this->y -= $pt;
    }

    /**
     * Un bloque gráfico: operadores de PDF en coordenadas LOCALES del bloque
     * (origen abajo a la izquierda, en puntos), ubicado en el flujo del texto.
     *
     * Es lo mínimo para dibujar la firma del receptor (trazos) y el QR de
     * verificación (cuadrados) sin meter imágenes en el PDF, que es lo que
     * esta clase se prometió no hacer.
     *
     * @param float|null $x  borde izquierdo; por defecto el margen
     */
    public function grafico(float $ancho, float $alto, string $ops, ?float $x = null): void
    {
        $this->asegurar($alto + 4);
        $this->y -= $alto;
        $x ??= self::MARGEN_X;
        $this->actual .= sprintf("q 1 0 0 1 %.2f %.2f cm\n%s\nQ\n", $x, $this->y, $ops);
    }

    /**
     * Fotos en fila (dos por fila en el informe del turno), cada una en su
     * caja de `$alto` puntos, con su pie abajo. La foto se achica para entrar
     * sin deformarse. Si una no se puede insertar (no hay archivo, está dañado
     * o es un formato que no se pudo convertir) va un recuadro con el pie y
     * el motivo: el PDF sale igual.
     *
     * @param list<array{jpeg: ?string, pie: string, falta?: string}> $fotos
     */
    public function fotos(array $fotos, float $alto = 190.0): void
    {
        $n = max(1, count($fotos));
        $hueco = 14.0;
        $ancho = (self::anchoUtil() - $hueco * ($n - 1)) / $n;
        $pie = 9.0;
        $this->asegurar(self::altoFotos($alto));
        // Aire arriba: la línea anterior baja de su renglón (la «g», la «p»)
        // y la foto la pisaría.
        $this->y -= 6;
        $yBase = $this->y - $alto;
        foreach (array_values($fotos) as $i => $f) {
            $x = self::MARGEN_X + $i * ($ancho + $hueco);
            $info = $f['jpeg'] !== null ? self::infoJpeg($f['jpeg']) : null;
            if ($info !== null) {
                $escala = min($ancho / $info['ancho'], $alto / $info['alto']);
                $w = $info['ancho'] * $escala;
                $h = $info['alto'] * $escala;
                $this->imagenes[] = ['datos' => $f['jpeg'], 'ancho' => $info['ancho'], 'alto' => $info['alto'], 'espacio' => $info['espacio']];
                $nombre = 'Im' . count($this->imagenes);
                $this->actual .= sprintf("q %.2f 0 0 %.2f %.2f %.2f cm /%s Do Q\n", $w, $h, $x + ($ancho - $w) / 2, $yBase + ($alto - $h), $nombre);
            } else {
                // El recuadro dice por qué falta, en vez de dejar un hueco.
                $this->actual .= sprintf("0.6 G 0.8 w [3 3] 0 d %.2f %.2f %.2f %.2f re S [] 0 d 0 G\n", $x, $yBase, $ancho, $alto);
                $texto = $f['falta'] ?? 'Foto no disponible';
                $this->actual .= sprintf("BT /F1 9.00 Tf %.2f %.2f Td (%s) Tj ET\n",
                    $x + ($ancho - self::anchoTexto($texto, 9, false)) / 2, $yBase + $alto / 2, self::escapar($texto));
            }
            $this->actual .= sprintf("BT /F1 %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $pie, $x, $yBase - $pie - 3, self::escapar($f['pie']));
        }
        $this->y = $yBase - $pie * 2 - 6;
    }

    /** Lo que ocupa una fila de fotos(): el aire de arriba, la foto y su pie. */
    public static function altoFotos(float $alto = 190.0): float
    {
        return 6 + $alto + 9.0 * 2 + 6;
    }

    /**
     * Tabla de varias columnas (FJ.12: el resumen y el detalle de la
     * certificación mensual). Cada celda se parte en renglones si no entra;
     * una fila no se corta entre dos páginas, y el encabezado se repite arriba
     * de cada página nueva.
     *
     * @param list<array{titulo: string, ancho: float, derecha?: bool}> $columnas
     *        el ancho es una fracción del ancho útil; las fracciones suman 1
     * @param list<array{celdas: list<string>, negrita?: bool}> $filas
     */
    public function tabla(array $columnas, array $filas, float $tam = 8.5): void
    {
        $util = self::anchoUtil();
        $hueco = 5.0;
        $xs = [];
        $anchos = [];
        $x = self::MARGEN_X;
        foreach ($columnas as $c) {
            $xs[] = $x;
            $anchos[] = $c['ancho'] * $util;
            $x += $c['ancho'] * $util;
        }
        $renglon = $tam * 1.3;

        // Una fila no puede pasar de una página: lo que sobra se dice en vez de
        // dibujarse fuera de la hoja (revisión de la Fase 5).
        $maxRenglones = max(3, (int) floor((self::ALTO - self::MARGEN_SUP - self::MARGEN_INF - 4 * $renglon) / $renglon) - 2);
        $recortar = static function (array $lineas) use ($maxRenglones): array {
            if (count($lineas) <= $maxRenglones) return $lineas;
            $sobran = count($lineas) - $maxRenglones + 1;
            return [...array_slice($lineas, 0, $maxRenglones - 1), '(sigue: ' . $sobran . ' renglones más)'];
        };
        $dibujar = function (array $celdas, bool $negrita, bool $encabezado) use ($columnas, $xs, $anchos, $hueco, $tam, $renglon, $recortar): void {
            $partes = [];
            foreach ($columnas as $k => $c) {
                $partes[$k] = $recortar(self::partir((string) ($celdas[$k] ?? ''), $anchos[$k] - $hueco, $tam, $negrita));
            }
            $alto = $renglon * max(array_map('count', $partes)) + 4;
            $yTop = $this->y;
            foreach ($partes as $k => $lineas) {
                $y = $yTop;
                foreach ($lineas as $l) {
                    $y -= $renglon;
                    $xl = !empty($columnas[$k]['derecha'])
                        ? $xs[$k] + $anchos[$k] - $hueco - self::anchoTexto($l, $tam, $negrita)
                        : $xs[$k];
                    $this->actual .= sprintf("BT /%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n",
                        $negrita ? 'F2' : 'F1', $tam, $xl, $y, self::escapar($l));
                }
            }
            $this->y = $yTop - $alto;
            // Debajo del encabezado una línea llena; entre filas, una gris.
            $this->actual .= sprintf("%s %.2f w %.2f %.2f m %.2f %.2f l S 0 G\n",
                $encabezado ? '0 G' : '0.82 G', $encabezado ? 0.6 : 0.3,
                self::MARGEN_X, $this->y + 1.5, self::MARGEN_X + self::anchoUtil(), $this->y + 1.5);
        };
        $altoDe = function (array $celdas, bool $negrita) use ($columnas, $anchos, $hueco, $tam, $renglon, $recortar): float {
            $n = 1;
            foreach ($columnas as $k => $c) {
                $n = max($n, count($recortar(self::partir((string) ($celdas[$k] ?? ''), $anchos[$k] - $hueco, $tam, $negrita))));
            }
            return $renglon * $n + 4;
        };

        $titulos = array_map(static fn($c) => $c['titulo'], $columnas);
        $altoTitulos = $altoDe($titulos, true);
        // El encabezado no queda solo al pie: con él tiene que entrar la primera fila.
        $this->asegurar($altoTitulos + ($filas === [] ? 0 : $altoDe($filas[0]['celdas'], !empty($filas[0]['negrita']))));
        $dibujar($titulos, true, true);
        foreach ($filas as $f) {
            $negrita = !empty($f['negrita']);
            if ($this->restante() < $altoDe($f['celdas'], $negrita)) {
                $this->nuevaPagina();
                $dibujar($titulos, true, true);
            }
            $dibujar($f['celdas'], $negrita, false);
        }
    }

    /**
     * Las firmas de las partes, una al lado de la otra: el título y los
     * renglones de firma, aclaración y fecha para completar a mano (FJ.12).
     *
     * @param list<string> $partes  «Por CAMCA», «Por Los Azules»
     */
    public function firmas(array $partes, float $tam = 9.0): void
    {
        $n = max(1, count($partes));
        $hueco = 30.0;
        $ancho = (self::anchoUtil() - $hueco * ($n - 1)) / $n;
        $renglones = ['Firma', 'Aclaración', 'Fecha'];
        $paso = 30.0;
        $this->asegurar($tam * 1.6 + $paso * count($renglones) + 6);
        $yTitulo = $this->y - $tam * 1.6;
        foreach (array_values($partes) as $i => $p) {
            $x = self::MARGEN_X + $i * ($ancho + $hueco);
            $this->actual .= sprintf("BT /F2 %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $tam, $x, $yTitulo, self::escapar($p));
            foreach ($renglones as $k => $r) {
                $y = $yTitulo - $paso * ($k + 1);
                $this->actual .= sprintf("BT /F1 %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $tam - 1, $x, $y, self::escapar($r));
                $this->actual .= sprintf("0.5 w %.2f %.2f m %.2f %.2f l S\n", $x + 58, $y - 1, $x + $ancho, $y - 1);
            }
        }
        $this->y = $yTitulo - $paso * count($renglones) - 6;
    }

    /**
     * Ancho, alto y espacio de color de un JPEG, o null si no es un JPEG que
     * un lector de PDF pueda mostrar. Se lee el marcador SOF del archivo: no
     * hace falta GD para esto.
     *
     * @return array{ancho: int, alto: int, espacio: string}|null
     */
    public static function infoJpeg(string $b): ?array
    {
        if (strlen($b) < 4 || substr($b, 0, 3) !== "\xFF\xD8\xFF") return null;
        $i = 2;
        $n = strlen($b);
        while ($i + 9 < $n) {
            if ($b[$i] !== "\xFF") return null;
            $m = ord($b[$i + 1]);
            if ($m === 0xD8 || ($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) { $i += 2; continue; }
            $largo = (ord($b[$i + 2]) << 8) | ord($b[$i + 3]);
            // SOF0..SOF15, salvo DHT (C4), JPG (C8) y DAC (CC).
            if ($m >= 0xC0 && $m <= 0xCF && !in_array($m, [0xC4, 0xC8, 0xCC], true)) {
                $alto = (ord($b[$i + 5]) << 8) | ord($b[$i + 6]);
                $ancho = (ord($b[$i + 7]) << 8) | ord($b[$i + 8]);
                $comp = ord($b[$i + 9]);
                if ($ancho < 1 || $alto < 1) return null;
                $espacio = match ($comp) { 1 => 'DeviceGray', 3 => 'DeviceRGB', 4 => 'DeviceCMYK', default => '' };
                return $espacio === '' ? null : ['ancho' => $ancho, 'alto' => $alto, 'espacio' => $espacio];
            }
            if ($largo < 2) return null;
            $i += 2 + $largo;
        }
        return null;
    }

    /**
     * La foto como JPEG para el PDF, o null si no se puede. Un JPEG pasa
     * tal cual; un WebP o un PNG se convierten con GD, si el PHP lo tiene
     * (H22), y la conversión se guarda por su huella para no repetirla.
     */
    public static function comoJpeg(string $bytes, ?string $cache = null): ?string
    {
        if (self::infoJpeg($bytes) !== null) return $bytes;
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
        $archivo = $cache !== null ? rtrim($cache, '/') . '/' . hash('sha256', $bytes) . '.jpg' : null;
        if ($archivo !== null && is_file($archivo)) {
            $hecho = (string) file_get_contents($archivo);
            // Entero: un archivo cortado (disco lleno, proceso cortado) tiene
            // bien el encabezado pero no el final (revisión de la Fase 5).
            if (self::infoJpeg($hecho) !== null && str_ends_with(rtrim($hecho, "\0"), "\xFF\xD9")) return $hecho;
        }
        // Una imagen chica en bytes puede ser enorme en píxeles: GD la abre
        // entera en memoria y el informe moría con un error fatal.
        $dim = @getimagesizefromstring($bytes);
        if ($dim === false || $dim[0] * $dim[1] > 25_000_000) return null;
        $img = @imagecreatefromstring($bytes);
        if ($img === false) return null;
        // Un PNG con transparencia sale negro en JPEG si no se le pone fondo.
        $fondo = imagecreatetruecolor(imagesx($img), imagesy($img));
        imagefill($fondo, 0, 0, imagecolorallocate($fondo, 255, 255, 255));
        imagecopy($fondo, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
        ob_start();
        imagejpeg($fondo, null, 82);
        $jpeg = (string) ob_get_clean();
        if (self::infoJpeg($jpeg) === null) return null;
        if ($archivo !== null) {
            if (!is_dir(dirname($archivo))) @mkdir(dirname($archivo), 0700, true);
            // A un temporal y después renombrado: nunca queda uno a medias.
            $tmp = $archivo . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, $jpeg) === strlen($jpeg)) @rename($tmp, $archivo); else @unlink($tmp);
        }
        return $jpeg;
    }

    /** Ancho útil de la página, para ubicar gráficos a la derecha. */
    public static function anchoUtil(): float
    {
        return self::ANCHO - 2 * self::MARGEN_X;
    }

    public static function margen(): float
    {
        return self::MARGEN_X;
    }

    /** Devuelve el archivo PDF completo. */
    public function salida(): string
    {
        if ($this->actual !== '') { $this->paginas[] = $this->actual; $this->actual = ''; }
        if ($this->paginas === []) $this->paginas[] = '';

        $n = count($this->paginas);
        $objetos = [];

        // 1 catálogo, 2 páginas, 3..(2+n) páginas, luego contenidos, luego fuentes.
        $idsPagina = [];
        for ($i = 0; $i < $n; $i++) $idsPagina[] = 3 + $i;
        $idsContenido = [];
        for ($i = 0; $i < $n; $i++) $idsContenido[] = 3 + $n + $i;
        $idF1 = 3 + 2 * $n;
        $idF2 = $idF1 + 1;
        // Las imágenes, después de las fuentes. Todas las páginas las tienen
        // en sus recursos: así no hace falta seguir en qué página cayó cada una.
        $idsImagen = [];
        foreach ($this->imagenes as $k => $_) $idsImagen[$k] = $idF2 + 1 + $k;
        $xobjects = $idsImagen === [] ? '' : ' /XObject << ' .
            implode(' ', array_map(static fn($k, $id) => '/Im' . ($k + 1) . " $id 0 R", array_keys($idsImagen), $idsImagen)) . ' >>';

        $objetos[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objetos[2] = "<< /Type /Pages /Kids [" .
            implode(' ', array_map(static fn($id) => "$id 0 R", $idsPagina)) .
            "] /Count $n >>";

        for ($i = 0; $i < $n; $i++) {
            $objetos[$idsPagina[$i]] = sprintf(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] " .
                "/Resources << /Font << /F1 %d 0 R /F2 %d 0 R >>%s >> /Contents %d 0 R >>",
                self::ANCHO, self::ALTO, $idF1, $idF2, $xobjects, $idsContenido[$i]
            );
            $flujo = $this->paginas[$i];
            $objetos[$idsContenido[$i]] = "<< /Length " . strlen($flujo) . " >>\nstream\n" . $flujo . "endstream";
        }

        $objetos[$idF1] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objetos[$idF2] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
        foreach ($this->imagenes as $k => $im) {
            // Los JPEG CMYK de Adobe guardan los valores invertidos.
            $decode = $im['espacio'] === 'DeviceCMYK' ? ' /Decode [1 0 1 0 1 0 1 0]' : '';
            $objetos[$idsImagen[$k]] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8%s /Filter /DCTDecode /Length %d >>\nstream\n",
                $im['ancho'], $im['alto'], $im['espacio'], $decode, strlen($im['datos'])
            ) . $im['datos'] . "\nendstream";
        }

        ksort($objetos);

        $pdf = "%PDF-1.4\n";
        // El comentario binario le dice a los transportes que el archivo NO es
        // texto. Sin esto, un FTP en modo ASCII lo corrompe en silencio.
        $pdf .= "%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objetos as $id => $cuerpo) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$cuerpo\nendobj\n";
        }

        $inicioXref = strlen($pdf);
        $total = count($objetos) + 1;
        $pdf .= "xref\n0 $total\n0000000000 65535 f \n";
        for ($id = 1; $id < $total; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }
        $pdf .= "trailer\n<< /Size $total /Root 1 0 R >>\nstartxref\n$inicioXref\n%%EOF\n";

        return $pdf;
    }

    // ------------------------------------------------------------------

    /** UTF-8 a WinAnsi, y después los tres caracteres que PDF reserva. */
    private static function escapar(string $s): string
    {
        $s = self::aWinAnsi($s);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    private static function aWinAnsi(string $s): string
    {
        $r = @iconv('UTF-8', 'CP1252//TRANSLIT', $s);
        if ($r === false) {
            // Sin iconv utilizable: se translitera a mano lo que aparece en
            // castellano y el resto se descarta, que es preferible a emitir
            // bytes inválidos adentro del PDF.
            $r = strtr($s, [
                'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u',
                'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', 'Ü' => 'U',
                '·' => '-', '—' => '-', '–' => '-', '«' => '"', '»' => '"', '’' => "'", '…' => '...',
            ]);
            $r = preg_replace('/[^\x20-\x7E]/', '', $r) ?? '';
        }
        return $r;
    }

    /**
     * Ancho aproximado de Helvetica, en puntos.
     *
     * Son las métricas reales de las clases de ancho de Helvetica, agrupadas.
     * No es exacto al punto, pero alcanza para decidir dónde cortar una línea,
     * que es lo único para lo que se usa.
     */
    public static function anchoTexto(string $s, float $tam, bool $negrita): float
    {
        $s = self::aWinAnsi($s);
        $u = 0.0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === ' ') { $u += 278; continue; }
            if (strpos('ijltfI.,:;|!\'', $c) !== false) { $u += 250; continue; }
            if (strpos('MW%@', $c) !== false) { $u += 889; continue; }
            if (ctype_upper($c)) { $u += 667; continue; }
            $u += 556;
        }
        if ($negrita) $u *= 1.06;
        return $u * $tam / 1000.0;
    }

    /** Parte en líneas que entren en $ancho, cortando por palabras. */
    private static function partir(string $s, float $ancho, float $tam, bool $negrita): array
    {
        $palabras = preg_split('/\s+/', trim($s)) ?: [];
        if ($palabras === [] || $palabras === ['']) return [''];

        $lineas = [];
        $linea = '';
        foreach ($palabras as $p) {
            $prueba = $linea === '' ? $p : $linea . ' ' . $p;
            if (self::anchoTexto($prueba, $tam, $negrita) <= $ancho || $linea === '') {
                $linea = $prueba;
            } else {
                $lineas[] = $linea;
                $linea = $p;
            }
        }
        if ($linea !== '') $lineas[] = $linea;
        return $lineas;
    }
}
