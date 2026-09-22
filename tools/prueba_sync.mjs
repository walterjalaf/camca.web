#!/usr/bin/env node
// ============================================================
// Prueba de integracion del carril de adjuntos.
//
// Cubre el escenario real: el chofer baja del cerro, agarra senial 20
// segundos, se corta, y vuelve a agarrar mas abajo. La subida tiene que
// REANUDAR desde donde iba, no empezar de cero, y el archivo final tiene que
// ser byte a byte identico al original.
//
// Uso: node tools/prueba_sync.mjs <urlApi> <tokenChofer> <rutaEvidencias>
// ============================================================
import { readFileSync, existsSync } from 'node:fs';
import { createHash, randomUUID } from 'node:crypto';
import { join } from 'node:path';

const [API, TOKEN, EVIDENCIAS] = process.argv.slice(2);
if (!API || !TOKEN || !EVIDENCIAS) {
  console.error('Uso: node tools/prueba_sync.mjs <urlApi> <token> <rutaEvidencias>');
  process.exit(1);
}

let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA ') + texto + (extra ? '  ' + extra : ''));
  if (!cond) fallas++;
};

// Foto simulada de 200 kB, reproducible.
const foto = Buffer.alloc(200 * 1024);
for (let i = 0; i < foto.length; i++) foto[i] = (i * 7 + 13) % 256;
const sha = createHash('sha256').update(foto).digest('hex');
const uuid = randomUUID();
const TROZO = 64 * 1024;

async function subir(offset, largo) {
  const trozo = foto.subarray(offset, offset + largo);
  const res = await fetch(API + '/sync/adjunto', {
    method: 'POST',
    headers: {
      'Authorization': 'Bearer ' + TOKEN,
      'Content-Type': 'application/octet-stream',
      'X-Camca-Adjunto': JSON.stringify({
        uuid, tipo: 'foto', bytes: foto.length, offset, sha256: sha,
        jornada_id: 1, parada_orden: 1,
      }),
    },
    body: trozo,
  });
  const cuerpo = await res.json();
  if (!cuerpo.ok) throw new Error(JSON.stringify(cuerpo.error));
  return cuerpo.datos;
}

console.log('Subida por trozos de 64 kB con corte en el medio:');

let r = await subir(0, TROZO);
ok(r.offset === TROZO && !r.completa, 'trozo 1 (0-64k)', 'offset=' + r.offset);

r = await subir(TROZO, TROZO);
ok(r.offset === TROZO * 2 && !r.completa, 'trozo 2 (64k-128k)', 'offset=' + r.offset);

console.log('  --- se corta la senial; el chofer sigue andando ---');

// El servidor tiene que recordar exactamente donde iba.
const estado = await (await fetch(API + '/sync/estado', {
  headers: { 'Authorization': 'Bearer ' + TOKEN },
})).json();
const incompleto = estado.datos.adjuntos_incompletos.find((a) => a.uuid === uuid);
ok(incompleto && incompleto.offset === TROZO * 2,
  'el servidor recuerda el avance tras el corte',
  incompleto ? incompleto.offset + ' de ' + incompleto.bytes + ' bytes' : 'no lo encontro');

console.log('  --- vuelve la senial ---');

r = await subir(TROZO * 2, TROZO);
ok(r.offset === TROZO * 3 && !r.completa, 'trozo 3 (128k-192k)', 'offset=' + r.offset);

r = await subir(TROZO * 3, foto.length - TROZO * 3);
ok(r.offset === foto.length && r.completa === true, 'trozo 4 (192k-fin), queda completa');

console.log('\nProtecciones:');

// Offset equivocado: el servidor no escribe, manda reubicar. Sin esto, un
// reintento a mitad de trozo duplica bytes y el sha256 final no cierra.
r = await subir(0, 1024);
ok(r.duplicado === true || r.reubicar === true,
  'un offset equivocado no duplica bytes',
  'offset autoritativo=' + r.offset);

// Reenviar el adjunto ya completo: se reconoce como duplicado.
r = await subir(foto.length, 0);
ok(r.completa === true, 'reenviar un adjunto ya completo se reconoce');

console.log('\nIntegridad del archivo en disco:');
const mes = new Date().toISOString().slice(0, 7).split('-');
const ruta = join(EVIDENCIAS, mes[0], mes[1], uuid + '.webp');
ok(existsSync(ruta), 'el archivo existe', ruta.slice(-48));
if (existsSync(ruta)) {
  const enDisco = readFileSync(ruta);
  ok(enDisco.length === foto.length, 'tamanio exacto', enDisco.length + ' bytes');
  ok(createHash('sha256').update(enDisco).digest('hex') === sha, 'sha256 coincide');
  ok(enDisco.equals(foto), 'byte a byte identico al original');
}
ok(!ruta.includes('dist') && !ruta.includes('public_html'),
  'vive FUERA de public_html (el deploy FTP no se lo lleva)');

console.log(fallas === 0 ? '\nTodo OK.' : '\n' + fallas + ' fallas.');
process.exit(fallas === 0 ? 0 : 1);
