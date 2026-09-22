#!/usr/bin/env node
// ============================================================
// Pruebas del motor de permanencia. Corre en Node, sin navegador.
//
// Este es el codigo que decide si una parada se dio por hecha, asi que sus
// errores son caros de dos maneras: tildar una parada por la que solo se paso
// (CAMCA factura algo que no hizo) o no tildar una que si se hizo (el chofer
// deja de confiar en la app y vuelve al papel).
// ============================================================

import { Geocerca } from '../public/app/js/geocerca.js';
import { distancia } from '../public/app/js/geo.js';

let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok    ' : '  FALLA ') + texto + (extra ? '  ' + extra : ''));
  if (!cond) fallas++;
};

// Reloj monotono controlable: las pruebas no pueden depender de esperar de verdad.
let reloj = 0;
globalThis.performance = { now: () => reloj };
const avanzar = (seg) => { reloj += seg * 1000; };

const SITIO = { lat: -31.55288, lon: -68.59159 };

function parada(orden, extra = {}) {
  return {
    orden,
    estado: 'planificada',
    bloqueada: false,
    lat: SITIO.lat,
    lon: SITIO.lon,
    radio_m: 50,
    permanencia_seg: 90,
    cluster_id: null,
    ...extra,
  };
}

/** Desplaza un punto ~N metros al norte. */
function aMetros(m) {
  return { lat: SITIO.lat + m / 111320, lon: SITIO.lon };
}

const fix = (p, precision = 10) => ({ ...p, precision, ts: Date.now(), edad_seg: 1 });

// ------------------------------------------------------------------
console.log('Permanencia basica:');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p, info) => tildadas.push({ orden: p.orden, info }));
  g.fijarParadas([parada(1)]);

  g.procesar(fix(SITIO));
  avanzar(30);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 0, 'a los 30 s todavia NO se tilda');

  avanzar(65);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 1, 'a los 95 s se tilda sola');

  const arriboHaceSeg = (Date.now() - tildadas[0].info.arribo_ms) / 1000;
  ok(arriboHaceSeg >= 0 && tildadas[0].info.permanencia_seg >= 90,
    'la hora de arribo es el INICIO de la permanencia, no el final',
    'permanencia registrada=' + tildadas[0].info.permanencia_seg + 's');
}

// ------------------------------------------------------------------
console.log('\nPasar de largo no cuenta como servicio:');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p) => tildadas.push(p.orden));
  g.fijarParadas([parada(1)]);

  g.procesar(fix(SITIO));
  avanzar(40);
  g.procesar(fix(SITIO));
  avanzar(5);
  g.procesar(fix(aMetros(300)));          // se fue
  avanzar(60);
  g.procesar(fix(SITIO));                 // volvio
  avanzar(40);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 0, 'la permanencia se DESCARTA al salir del radio, no se acumula por tramos');

  avanzar(60);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 1, 'pero una permanencia continua posterior si tilda');
}

// ------------------------------------------------------------------
console.log('\nRadio y permanencia POR SITIO (H7):');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p) => tildadas.push(p.orden));
  // Un frente de obra grande: radio amplio y permanencia mas larga.
  g.fijarParadas([parada(1, { radio_m: 300, permanencia_seg: 240 })]);

  g.procesar(fix(aMetros(200)));          // dentro de 300 m, fuera de 50 m
  avanzar(100);
  g.procesar(fix(aMetros(200)));
  ok(tildadas.length === 0, 'a 200 m y 100 s todavia no: la permanencia del sitio son 240 s');

  avanzar(150);
  g.procesar(fix(aMetros(200)));
  ok(tildadas.length === 1, 'con el radio del sitio (300 m) si tilda a los 250 s');
  ok(distancia(SITIO.lat, SITIO.lon, aMetros(200).lat, aMetros(200).lon) > 50,
    'ese punto esta fuera del radio por defecto de 50 m (con el del prototipo nunca dispararia)');
}

// ------------------------------------------------------------------
console.log('\nFixes imprecisos:');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p) => tildadas.push(p.orden));
  g.fijarParadas([parada(1)]);

  g.procesar(fix(SITIO, 400));            // precision de 400 m con radio de 50
  avanzar(120);
  g.procesar(fix(SITIO, 400));
  ok(tildadas.length === 0, 'un fix con precision peor que el radio no afirma "esta adentro"');
}

// ------------------------------------------------------------------
console.log('\nAgujero de posiciones (pantalla apagada):');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p) => tildadas.push(p.orden));
  g.fijarParadas([parada(1)]);

  g.procesar(fix(SITIO));
  avanzar(600);                            // 10 minutos sin una sola posicion
  g.procesar(fix(SITIO));
  ok(tildadas.length === 0, 'tras un agujero de 10 min no se tilda: no hay permanencia demostrable');

  avanzar(95);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 1, 'el conteo arranca de nuevo desde la vuelta del GPS');
}

// ------------------------------------------------------------------
console.log('\nParadas que comparten coordenada (Olivos 164/17, La Ernestina 42/51):');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p, info) => tildadas.push({ orden: p.orden, info }));
  g.fijarParadas([parada(5, { cluster_id: 1 }), parada(6, { cluster_id: 1 })]);

  g.procesar(fix(SITIO));
  avanzar(95);
  g.procesar(fix(SITIO));

  ok(tildadas.length === 1, 'se tilda UNA sola, no las dos');
  ok(tildadas[0].orden === 5, 'la candidata es la de menor orden pendiente', 'orden=' + tildadas[0].orden);
  ok(tildadas[0].info.ambiguo === true, 'queda marcada como AMBIGUA para que el chofer confirme');
  ok(tildadas[0].info.companeras.includes(6), 'informa con cual se confunde', 'companeras=' + JSON.stringify(tildadas[0].info.companeras));
}

// ------------------------------------------------------------------
console.log('\nDestildado a mano:');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p) => tildadas.push(p.orden));
  g.fijarParadas([parada(1), parada(2, { lat: aMetros(5000).lat })]);

  g.procesar(fix(SITIO));
  avanzar(40);
  g.olvidar(1);                            // el chofer la destilda
  avanzar(120);
  g.procesar(fix(SITIO));
  avanzar(120);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 0, 'una parada destildada a mano NO se vuelve a tildar sola en el dia');
}

// ------------------------------------------------------------------
console.log('\nParadas ya resueltas:');
{
  reloj = 0;
  const tildadas = [];
  const g = new Geocerca((p) => tildadas.push(p.orden));
  g.fijarParadas([
    parada(1, { estado: 'ejecutada' }),
    parada(2, { estado: 'no_ejecutada' }),
    parada(3, { bloqueada: true }),
  ]);
  g.procesar(fix(SITIO));
  avanzar(200);
  g.procesar(fix(SITIO));
  ok(tildadas.length === 0, 'no se tocan las paradas ya ejecutadas, no ejecutadas ni bloqueadas');
}

console.log(fallas === 0 ? '\nTodo OK.' : '\n' + fallas + ' fallas.');
process.exit(fallas === 0 ? 0 : 1);
