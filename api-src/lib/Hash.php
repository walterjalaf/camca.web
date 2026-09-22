<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Canonicalización y cadena de auditoría.
 *
 * canonical() produce la MISMA cadena de bytes para el mismo contenido
 * lógico, independientemente del orden en que llegaron las claves. Sin eso
 * la cadena de hashes no es verificable por un tercero, que es todo el punto.
 *
 * H2 — En Fase 0 la firma queda en 'ninguna' a propósito: hay cadena de
 * hashes y ancla diaria, pero NO firma asimétrica. Mientras firma_alg sea
 * 'ninguna', ni la documentación ni el presupuesto le llaman "certificado".
 * La firma verificable por terceros es Fase 1 / Objetivo 2.
 */
final class Hash
{
    /** JSON determinista: claves ordenadas en profundidad, sin escapes de barra. */
    public static function canonical(mixed $valor): string
    {
        return json_encode(
            self::ordenar($valor),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        ) ?: '';
    }

    private static function ordenar(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        $esLista = array_is_list($v);
        $salida = [];
        foreach ($v as $k => $item) $salida[$k] = self::ordenar($item);
        if (!$esLista) ksort($salida, SORT_STRING);
        return $salida;
    }

    public static function sha256(string $s): string { return hash('sha256', $s); }

    /** Eslabón: hash(hash_anterior || contenido_canónico). */
    public static function eslabon(?string $hashPrevio, mixed $contenido): string
    {
        return self::sha256(($hashPrevio ?? str_repeat('0', 64)) . '|' . self::canonical($contenido));
    }

    /**
     * Agrega una entrada a la cadena de auditoría y devuelve su hash.
     * El SELECT ... FOR UPDATE serializa a los escritores concurrentes: sin eso
     * dos peticiones simultáneas producen dos eslabones con el mismo previo y
     * la cadena deja de ser una cadena.
     */
    public static function auditar(string $entidad, ?int $entidadId, string $accion, array $datos): string
    {
        return Db::tx(static function () use ($entidad, $entidadId, $accion, $datos): string {
            $previo = Db::col('SELECT hash FROM auditoria ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $contenido = [
                'entidad'    => $entidad,
                'entidad_id' => $entidadId,
                'accion'     => $accion,
                'datos'      => $datos,
                'ts'         => gmdate('c'),
                'usuario'    => Policy::$usuario['id'] ?? null,
            ];
            $hash = self::eslabon($previo !== null ? (string) $previo : null, $contenido);
            Db::q(
                'INSERT INTO auditoria (entidad, entidad_id, accion, usuario_id, contenido, hash_prev, hash, firma_alg, creado_utc)
                 VALUES (:e, :ei, :a, :u, :c, :hp, :h, :fa, UTC_TIMESTAMP())',
                [
                    ':e'  => $entidad,
                    ':ei' => $entidadId,
                    ':a'  => $accion,
                    ':u'  => Policy::$usuario['id'] ?? null,
                    ':c'  => self::canonical($contenido),
                    ':hp' => $previo,
                    ':h'  => $hash,
                    ':fa' => 'ninguna',   // Fase 1 · Obj. 2 lo cambia a Ed25519
                ]
            );
            return $hash;
        });
    }
}
