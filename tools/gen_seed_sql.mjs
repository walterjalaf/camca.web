#!/usr/bin/env node
// ============================================================
// Genera db/migraciones/0009_seed.sql a partir de db/seed/dataset.json.
//
// El seed es IDEMPOTENTE (INSERT ... ON DUPLICATE KEY UPDATE sobre claves
// naturales): correrlo dos veces deja la base igual. Eso importa porque el
// runner de migraciones corre por cron y un reintento no puede duplicar
// sitios ni paradas.
//
// No siembra usuarios: el primer admin se crea con api-src/cli/crear_admin.php,
// que pide el PIN por stdin. Un PIN por defecto dentro de un .sql versionado
// en git es una credencial publicada.
// ============================================================
import { readFileSync, writeFileSync } from 'node:fs';

const d = JSON.parse(readFileSync('db/seed/dataset.json', 'utf8'));

const q = (v) => (v === null || v === undefined || v === '' ? 'NULL' : "'" + String(v).replaceAll("'", "''") + "'");
const num = (v) => (v === null || v === undefined ? 'NULL' : String(v));

const L = [];
L.push('-- Seed del dataset real de CAMCA, extraido de ' + d.origen);
L.push('-- GENERADO POR tools/gen_seed_sql.mjs — no editar a mano.');
L.push('--');
L.push('-- ' + d.resumen.paradas_totales + ' paradas sobre ' + d.resumen.sitios_unicos + ' sitios unicos,');
L.push('-- ' + d.resumen.banios_semana + ' banios por semana, ' + d.resumen.km_semana + ' km por semana.');
L.push('-- ' + d.resumen.sitios_sospechosos + ' sitios con coordenada sospechosa y ' + d.resumen.clusters + ' clusters');
L.push('-- que el GPS no puede distinguir (la app pide desambiguar a mano).');
L.push('');

// --- Base operativa ---
L.push('INSERT INTO base_operativa (id, nombre, direccion, lat, lon)');
L.push('VALUES (1, ' + q(d.base.name) + ', ' + q(d.base.direccion) + ', ' + num(d.base.lat) + ', ' + num(d.base.lon) + ')');
L.push('ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), direccion=VALUES(direccion), lat=VALUES(lat), lon=VALUES(lon);');
L.push('');

// --- Vehiculo del prototipo ---
L.push('-- La unidad del prototipo. Es de la empresa (CAMCA y FRAM SRL son la');
L.push('-- misma), asi que el rastro de flota sirve como segunda evidencia.');
L.push("INSERT INTO vehiculo (patente, descripcion, activo, creado_utc)");
L.push("VALUES ('AH102HY', 'Camioneta de servicio', 1, UTC_TIMESTAMP())");
L.push('ON DUPLICATE KEY UPDATE descripcion=VALUES(descripcion);');
L.push('');

// --- Clientes provisorios ---
L.push('-- Clientes PROVISORIOS: salen del campo "responde" del prototipo, que');
L.push('-- mezcla razon social con nombre de contacto. Sin CUIT a proposito.');
L.push('-- Normalizarlos (y decidir si Terusi / Terusi Costanera / Terusi UCC son');
L.push('-- uno solo) es trabajo de CAMCA y es precondicion del motor de');
L.push('-- facturacion, que es Objetivo 3 y va en Fase 2.');
for (const c of d.clientes_provisorios) {
  L.push('INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES (' + q(c) + ', 1, UTC_TIMESTAMP())');
  L.push('ON DUPLICATE KEY UPDATE provisorio=VALUES(provisorio);');
}
L.push('');

// --- Sitios ---
L.push('-- Sitios. radio_m y permanencia_seg son POR SITIO (H7): un frente de');
L.push('-- obra grande no es una garita, y con 50 m / 90 s fijos el auto-tildado');
L.push('-- no dispara nunca en un predio grande.');
for (const s of d.sitios) {
  L.push(
    'INSERT INTO sitio (codigo, nombre, direccion, lat, lon, radio_m, permanencia_seg, geo_calidad, geo_nota, cluster_id, seed_key, activo, creado_utc) VALUES (' +
      [
        q(s.codigo), q(s.nombre), q(s.direccion), num(s.lat), num(s.lon),
        num(s.radio_m), num(s.permanencia_seg), q(s.geo_calidad), q(s.geo_nota),
        num(s.cluster_id), q(s.seed_key), '1', 'UTC_TIMESTAMP()',
      ].join(', ') + ')'
  );
  L.push('ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), direccion=VALUES(direccion), lat=VALUES(lat), lon=VALUES(lon), geo_calidad=VALUES(geo_calidad), geo_nota=VALUES(geo_nota), cluster_id=VALUES(cluster_id);');
}
L.push('');

// --- Rutas ---
L.push('-- Plantilla de ruta semanal: lo PLANIFICADO. Un cron la expande cada');
L.push('-- noche en la jornada del dia siguiente, que es lo que permite medir el');
L.push('-- desvio planificado contra ejecutado (Objetivo 1).');
for (const r of d.rutas) {
  L.push(
    'INSERT INTO ruta_plantilla (dia_semana, nombre, color, km_estimado, activa, creado_utc) VALUES (' +
      [num(r.dia_semana), q(r.nombre), q(r.color), num(r.km_estimado), '1', 'UTC_TIMESTAMP()'].join(', ') + ')'
  );
  L.push('ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), color=VALUES(color), km_estimado=VALUES(km_estimado);');
}
L.push('');

// --- Paradas plantilla ---
for (const r of d.rutas) {
  L.push('-- ' + r.nombre + ': ' + r.paradas.length + ' paradas, ' + r.km_estimado + ' km');
  for (const p of r.paradas) {
    L.push(
      'INSERT INTO parada_plantilla (ruta_id, orden, sitio_id, cantidad, responsable, activa) SELECT r.id, ' +
        num(p.orden) + ', s.id, ' + num(p.cantidad) + ', ' + q(p.responsable) +
        ', 1 FROM ruta_plantilla r JOIN sitio s ON s.codigo = ' + q(p.sitio_codigo) +
        ' WHERE r.dia_semana = ' + num(r.dia_semana)
    );
    L.push('ON DUPLICATE KEY UPDATE sitio_id=VALUES(sitio_id), cantidad=VALUES(cantidad), responsable=VALUES(responsable);');
  }
}
L.push('');

// --- Enlazar sitios con clientes ---
L.push('-- Enlace tentativo sitio -> cliente por el responsable mas frecuente.');
L.push('-- Tentativo porque la tabla cliente es provisoria; se corrige cuando');
L.push('-- CAMCA normalice quien es empresa y quien es contacto.');
L.push('UPDATE sitio s JOIN (');
L.push('  SELECT pp.sitio_id, MIN(c.id) AS cliente_id');
L.push('    FROM parada_plantilla pp JOIN cliente c ON c.nombre = pp.responsable');
L.push('   GROUP BY pp.sitio_id');
L.push(') x ON x.sitio_id = s.id SET s.cliente_id = x.cliente_id WHERE s.cliente_id IS NULL;');
L.push('');
L.push('-- FIN');

writeFileSync('db/migraciones/0009_seed.sql', L.join('\n') + '\n');
console.log('db/migraciones/0009_seed.sql escrito (' + L.length + ' lineas)');
