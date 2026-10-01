<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El mapa de calles del panel de oficina: teselas pedidas A DEMANDA y
 * guardadas en el servidor.
 *
 * POR QUÉ PASAN POR ACÁ Y NO VAN DEL NAVEGADOR AL PROVEEDOR.
 *
 *  - La CSP del panel no deja al navegador hablar con nadie más que con su
 *    propio origen, y eso no se toca: es lo que impide que algo salga del
 *    panel hacia afuera. Con las teselas servidas desde /api/, sigue igual.
 *  - Lo que alguien mira en el mapa es dónde trabaja la flota. Pedido desde
 *    el navegador, el proveedor del mapa lo sabría por cada oficinista; pedido
 *    desde acá, ve un solo servidor y nada más.
 *  - Cada tesela se baja UNA vez y sirve para todos. Es además lo que pide la
 *    política de uso de OpenStreetMap: guardar lo bajado, identificarse, y no
 *    abrir más de dos conexiones a la vez.
 *
 * LO QUE SIGUE PROHIBIDO (regla dura R8): bajar teselas en bloque. Acá no hay
 * ninguna función que recorra una zona: sólo se baja la tesela que una persona
 * con sesión está mirando. El mapa sin señal del chofer es otro problema y
 * sigue sin teselas (ver public/app/js/mapa.js y el supuesto S7).
 *
 * El proveedor es una clave de configuración (mapa.teselas_url). Vacía, el
 * panel dibuja la flota sobre fondo liso, como antes.
 */
final class Teselas
{
    public const URL_POR_DEFECTO = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

    private const ZOOM_MAX = 18;

    /** Por debajo de este zoom se sirve el mundo entero: son pocas teselas. */
    private const ZOOM_SIN_LIMITES = 7;

    /** Argentina y su vecindad: sur, oeste, norte, este. Fuera de acá no se baja nada. */
    private const LIMITES = [-56.0, -76.0, -20.0, -52.0];

    /** Una tesela guardada vale este tiempo. OSM pide siete días como mínimo. */
    private const FRESCA_SEG = 30 * 86400;

    private const MAX_BYTES = 1048576;

    /** Tras un fallo del proveedor no se le insiste por este tiempo. */
    private const PAUSA_SEG = 120;

    private const CACHE_MAX_MB = 200;
    private const CACHE_DIAS = 180;

    public static function url(): string
    {
        return trim((string) Config::get('mapa.teselas_url', self::URL_POR_DEFECTO));
    }

    public static function zoomMax(): int
    {
        return max(3, min(19, (int) Config::get('mapa.zoom_max', self::ZOOM_MAX)));
    }

    /** Lo que la pantalla necesita saber para dibujar el mapa y decir de quién es. */
    public static function config(): array
    {
        return [
            'activo'         => self::url() !== '',
            'zoom_max'       => self::zoomMax(),
            'atribucion'     => (string) Config::get('mapa.atribucion', '© OpenStreetMap'),
            'atribucion_url' => (string) Config::get('mapa.atribucion_url', 'https://www.openstreetmap.org/copyright'),
        ];
    }

    public static function dir(): string
    {
        return rtrim((string) Config::get('rutas.teselas', Config::priv() . '/teselas'), '/');
    }

    /** ¿Esta tesela existe y cae dentro de la zona que se sirve? */
    public static function permitida(int $z, int $x, int $y): bool
    {
        if ($z < 0 || $z > self::zoomMax()) return false;
        $n = 1 << $z;
        if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) return false;
        if ($z < self::ZOOM_SIN_LIMITES) return true;

        $lim = Config::get('mapa.limites', self::LIMITES);
        if (!is_array($lim) || count($lim) !== 4) $lim = self::LIMITES;
        [$sur, $oeste, $norte, $este] = array_map('floatval', array_values($lim));

        $lonO = $x / $n * 360 - 180;
        $lonE = ($x + 1) / $n * 360 - 180;
        $latN = rad2deg(atan(sinh(M_PI * (1 - 2 * $y / $n))));
        $latS = rad2deg(atan(sinh(M_PI * (1 - 2 * ($y + 1) / $n))));
        return $lonE >= $oeste && $lonO <= $este && $latN >= $sur && $latS <= $norte;
    }

    /**
     * La tesela, desde lo guardado o recién bajada.
     *
     * @return array{ruta: string, mime: string}|null null = no hay tesela (y la pantalla sigue sin fondo ahí)
     */
    public static function obtener(int $z, int $x, int $y): ?array
    {
        $url = self::url();
        if ($url === '' || !self::permitida($z, $x, $y)) return null;

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            Log::error('teselas_sin_carpeta', ['dir' => basename($dir)]);
            return null;
        }
        $archivo = "$dir/$z/$x/$y";
        $hay = is_file($archivo);
        if ($hay && filemtime($archivo) > time() - self::FRESCA_SEG) return self::lista($archivo);

        if (self::bajar($url, $z, $x, $y, $dir, $archivo)) return self::lista($archivo);

        // El proveedor no contestó. Una tesela vieja es mejor que un hueco.
        return $hay ? self::lista($archivo) : null;
    }

    /** El tipo sale de los primeros bytes, no de lo que haya dicho el proveedor. */
    private static function mime(string $cabeza): ?string
    {
        if (str_starts_with($cabeza, "\x89PNG")) return 'image/png';
        if (str_starts_with($cabeza, "\xFF\xD8\xFF")) return 'image/jpeg';
        if (str_starts_with($cabeza, 'RIFF') && substr($cabeza, 8, 4) === 'WEBP') return 'image/webp';
        return null;
    }

    private static function lista(string $archivo): ?array
    {
        $mime = self::mime((string) @file_get_contents($archivo, false, null, 0, 12));
        if ($mime === null) { @unlink($archivo); return null; }
        return ['ruta' => $archivo, 'mime' => $mime];
    }

    private static function bajar(string $url, int $z, int $x, int $y, string $dir, string $archivo): bool
    {
        // Si el proveedor acaba de fallar no se le insiste: con el mapa
        // abierto son veinte pedidos por pantalla, y veinte procesos de PHP
        // esperando un timeout son la receta del error 508 del hosting.
        $pausa = $dir . '/.pausa';
        if (is_file($pausa) && filemtime($pausa) > time() - self::PAUSA_SEG) return false;

        $turno = self::turno($dir);
        if ($turno === null) return false;
        try {
            // Mientras se esperaba el turno, otro pedido pudo haberla bajado.
            clearstatcache(true, $archivo);
            if (is_file($archivo) && filemtime($archivo) > time() - self::FRESCA_SEG) return true;

            $ch = curl_init(strtr($url, ['{z}' => (string) $z, '{x}' => (string) $x, '{y}' => (string) $y]));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_MAXFILESIZE    => self::MAX_BYTES,
                // El proveedor tiene que poder saber quién le pide: es su
                // condición de uso, y es lo que permite que avise antes de cortar.
                CURLOPT_USERAGENT      => 'CAMCA-Plataforma/1.0 (+' . (string) Config::get('sitio.url_publica', 'https://camcasoluciones.com.ar') . ')',
                CURLOPT_REFERER        => (string) Config::get('sitio.url_publica', 'https://camcasoluciones.com.ar') . '/',
                CURLOPT_HTTPHEADER     => ['Accept: image/png,image/webp,image/jpeg'],
            ]);
            $cuerpo = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            if (!is_string($cuerpo) || $http !== 200 || strlen($cuerpo) > self::MAX_BYTES || self::mime(substr($cuerpo, 0, 12)) === null) {
                // Un 404 dice que ESA tesela no existe, no que el proveedor esté caído.
                if ($http !== 404) @touch($pausa);
                Log::aviso('tesela_fallo', ['http' => $http, 'z' => $z]);
                return false;
            }

            if (!is_dir(dirname($archivo))) @mkdir(dirname($archivo), 0700, true);
            // Temporal y rename: quien la lea en el medio ve la vieja o la
            // nueva entera, nunca una a medio escribir.
            $tmp = $archivo . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $cuerpo) === false) return false;
            if (!@rename($tmp, $archivo)) {
                @unlink($archivo);
                if (!@rename($tmp, $archivo)) { @unlink($tmp); return false; }
            }
            self::podarSiToca($dir);
            return true;
        } finally {
            flock($turno, LOCK_UN);
            fclose($turno);
        }
    }

    /**
     * Dos pedidos al proveedor a la vez como mucho, sumando a todos los que
     * estén mirando el mapa. Los demás esperan su turno.
     *
     * @return resource|null
     */
    private static function turno(string $dir)
    {
        $a = @fopen($dir . '/.turno-a', 'c');
        $b = @fopen($dir . '/.turno-b', 'c');
        if ($a === false || $b === false) {
            if ($a !== false) fclose($a);
            if ($b !== false) fclose($b);
            return null;
        }
        if (flock($a, LOCK_EX | LOCK_NB)) { fclose($b); return $a; }
        if (flock($b, LOCK_EX | LOCK_NB)) { fclose($a); return $b; }
        fclose($b);
        return flock($a, LOCK_EX) ? $a : null;
    }

    /**
     * Una vez por día: saca lo que nadie pidió en meses y, si lo guardado
     * pasa el tope, lo más viejo primero. El hosting compartido cobra en
     * inodos antes que en megas, así que el tope no es un detalle.
     */
    private static function podarSiToca(string $dir): void
    {
        $marca = $dir . '/.poda';
        if (is_file($marca) && filemtime($marca) > time() - 86400) return;
        @touch($marca);

        $tope = max(10, (int) Config::get('mapa.cache_max_mb', self::CACHE_MAX_MB)) * 1048576;
        $vencida = time() - self::CACHE_DIAS * 86400;
        $quedan = [];
        $total = 0;
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || str_starts_with($f->getFilename(), '.')) continue;
                $huerfana = str_ends_with($f->getFilename(), '.tmp') && $f->getMTime() < time() - 3600;
                if ($huerfana || $f->getMTime() < $vencida) { @unlink($f->getPathname()); continue; }
                $quedan[] = [$f->getMTime(), $f->getSize(), $f->getPathname()];
                $total += $f->getSize();
            }
        } catch (Throwable $e) {
            Log::aviso('teselas_poda', ['detalle' => $e->getMessage()]);
            return;
        }
        if ($total <= $tope) return;
        sort($quedan);
        foreach ($quedan as [, $bytes, $ruta]) {
            if ($total <= $tope * 0.8) break;
            if (@unlink($ruta)) $total -= $bytes;
        }
    }
}
