#!/usr/bin/env node
// ============================================================
// Asserts sobre db/seed/dataset.json.
//
// Estas cifras salen de una auditoria hecha a mano sobre el dataset real del
// prototipo. Si alguna cambia sin que nadie lo haya decidido, es que la
// normalizacion se rompio: por ejemplo, agrupar los sitios por coordenada
// (en vez de por coordenada + nombre + direccion) fusiona "Olivos Lote 164"
// con "Lote 17" y hace DESAPARECER una parada del plan sin que nada falle.
//
// Corre en CI. No necesita base de datos.
// ============================================================
import { readFileSync } from 'node:fs';

const d = JSON.parse(readFileSync('db/seed/dataset.json', 'utf8'));
const fallas = [];
const chk = (nombre, valor, esperado) => {
  const ok = String(valor) === String(esperado);
  console.log((ok ? '  ok   ' : '  FALLA ') + nombre + ': ' + valor + (ok ? '' : ' (esperado ' + esperado + ')'));
  if (!ok) fallas.push(nombre);
};

const paradas = d.rutas.flatMap((r) => r.paradas);
const banios = paradas.reduce((a, p) => a + p.cantidad, 0);
const reparto = d.rutas.map((r) => r.paradas.length).join('/');
const km = +d.rutas.reduce((a, r) => a + r.km_estimado, 0).toFixed(1);

console.log('Invariantes del dataset real:');
chk('paradas totales', paradas.length, 65);
chk('reparto por dia (lun..sab)', reparto, '13/11/14/12/11/4');
chk('banios por semana', banios, 78);
chk('km por semana', km, 202.6);
chk('rutas', d.rutas.length, 6);
chk('sitios unicos', d.sitios.length, 60);
chk('clientes provisorios', d.clientes_provisorios.length, 49);
chk('sitios sospechosos', d.sitios.filter((s) => s.geo_calidad === 'sospechosa').length, 5);

// Clusters: son exactamente las ambiguedades que el GPS no puede resolver.
const clusters = new Set(d.sitios.filter((s) => s.cluster_id).map((s) => s.cluster_id));
chk('clusters', clusters.size, 3);

// Toda parada tiene que resolver a un sitio existente.
const codigos = new Set(d.sitios.map((s) => s.codigo));
const huerfanas = paradas.filter((p) => !codigos.has(p.sitio_codigo));
chk('paradas sin sitio', huerfanas.length, 0);

// Las tres ambiguedades del MISMO dia son las que obligan a desambiguar a mano.
const porCodigo = Object.fromEntries(d.sitios.map((s) => [s.codigo, s]));
let ambiguasMismoDia = 0;
for (const r of d.rutas) {
  const vistos = {};
  for (const p of r.paradas) {
    const c = porCodigo[p.sitio_codigo].cluster_id;
    if (c) (vistos[c] ||= []).push(p.orden);
  }
  ambiguasMismoDia += Object.values(vistos).filter((v) => v.length > 1).length;
}
chk('ambiguedades dentro del mismo dia', ambiguasMismoDia, 3);

// Ningun sitio puede quedar sin coordenada utilizable.
const sinCoord = d.sitios.filter((s) => !Number.isFinite(s.lat) || !Number.isFinite(s.lon));
chk('sitios sin coordenada', sinCoord.length, 0);

// El radio nunca puede ser menor que el error de la coordenada, o el
// auto-tildado no dispara jamas en ese sitio.
const decimales = (v) => (String(v).split('.')[1] || '').length;
const malRadio = d.sitios.filter((s) => {
  const err = { 0: 111000, 1: 11100, 2: 1110, 3: 111, 4: 11.1, 5: 1.11 }[Math.min(decimales(s.lat), decimales(s.lon))] ?? 0.2;
  return err > s.radio_m && s.geo_calidad !== 'sospechosa';
});
chk('sitios con radio menor que el error de coordenada y sin marcar', malRadio.length, 0);

if (fallas.length) {
  console.error('\nFallaron ' + fallas.length + ' invariantes. Si el cambio fue a proposito, actualiza este archivo explicando por que.');
  process.exit(1);
}
console.log('\nDataset OK.');
