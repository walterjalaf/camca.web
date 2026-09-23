<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * La cadena de auditoría, leída. Obj. 2, pasos F2.3 y F2.5.
 *
 * Hash::auditar() la escribe; esto la verifica y la deja consultar. Cada
 * eslabón es sha256(previo | contenido canónico), así que alterar una fila
 * vieja deja de dar su huella, y taparlo recalculando corta la cadena en la
 * fila siguiente.
 */
final class Auditoria
{
    /**
     * Recorre la cadena entera. Dice en qué eslabón está cada problema.
     *
     * @param string|null $hasta  hash anclado (F2.5): se verifica hasta ahí.
     */
    public static function verificarCadena(?string $hasta = null): array
    {
        $problemas = [];
        $previo = null;
        $n = 0;
        $llego = $hasta === null;

        // De a tandas: en un año son cientos de miles de filas y el plan
        // compartido no da memoria para todas juntas.
        $desde = 0;
        do {
            $filas = Db::todas(
                'SELECT id, entidad, entidad_id, accion, contenido, hash_prev, hash
                   FROM auditoria WHERE id > :d ORDER BY id LIMIT 2000',
                [':d' => $desde]
            );
            foreach ($filas as $f) {
                $n++;
                $desde = (int) $f['id'];
                $que = "eslabón de auditoría {$f['id']} ({$f['entidad']} {$f['entidad_id']}: {$f['accion']})";
                if ($f['hash_prev'] !== $previo) {
                    $problemas[] = ['remito' => null, 'eslabon' => (int) $f['id'], 'codigo' => 'auditoria_cortada',
                        'detalle' => "$que no apunta al anterior: falta o sobra un eslabón."];
                }
                $esperado = hash('sha256', ($f['hash_prev'] ?? str_repeat('0', 64)) . '|' . $f['contenido']);
                if (!hash_equals($esperado, (string) $f['hash'])) {
                    $problemas[] = ['remito' => null, 'eslabon' => (int) $f['id'], 'codigo' => 'auditoria_alterada',
                        'detalle' => "$que: su contenido no da la huella guardada. Alguien editó la auditoría."];
                }
                $previo = (string) $f['hash'];
                if ($hasta !== null && hash_equals($hasta, $previo)) { $llego = true; break 2; }
            }
        } while (count($filas) === 2000);

        if (!$llego) {
            $problemas[] = ['remito' => null, 'eslabon' => null, 'codigo' => 'ancla_ausente_auditoria',
                'detalle' => 'La huella anclada de la auditoría no aparece: la historia anclada ya no es la de la base.'];
        }
        if ($hasta === null) {
            $cabeza = Db::col("SELECT ultimo_hash FROM cadena WHERE nombre = 'auditoria'");
            if (($cabeza ?: null) !== $previo) {
                $problemas[] = ['remito' => null, 'eslabon' => null, 'codigo' => 'auditoria_cabeza',
                    'detalle' => 'La cabeza de la auditoría no es su último eslabón.'];
            }
        }

        return ['eslabones' => $n, 'problemas' => $problemas, 'cabeza' => $previo];
    }
}
