// ============================================================
// Las teselas del mapa de calles, pedidas al propio servidor.
//
// La pantalla NO habla con el proveedor del mapa: la CSP del panel sólo deja
// hablar con el propio origen, y eso no se toca. Cada tesela se le pide a
// /api/v1/tesela/{z}/{x}/{y}, que la saca de lo que ya tiene guardado o la
// baja en ese momento (api/lib/Teselas.php).
//
// Tres cosas que este módulo cuida:
//
//  - DOS pedidos a la vez, no veinte. Una pantalla de mapa son unas veinte
//    teselas; pedidas todas juntas son veinte procesos de PHP en un hosting
//    compartido, y del otro lado el proveedor pide no abrir más de dos
//    conexiones. Las que dejaron de hacer falta mientras esperaban (porque el
//    mapa se movió) no se piden.
//  - Se guardan del lado del navegador, en Cache Storage, por mes. La API
//    contesta todo con no-store (es lo correcto para el resto), así que sin
//    esto cada vez que se abre el panel se volvería a pedir el mapa entero.
//  - Una tesela que falta no es un error: ese cuadro queda sin fondo y la
//    flota se sigue viendo. No se reintenta en cada movimiento.
// ============================================================

import * as sesion from './sesion.js';

const BASE = '/api/v1/tesela/';
const MAX_EN_VUELO = 2;
const MAX_EN_MEMORIA = 400;
const NO_INSISTIR_MS = 5 * 60 * 1000;

const memoria = new Map();     // clave -> URL de objeto; el orden de inserción hace de «más reciente»
const negadas = new Map();     // clave -> hasta cuándo no se vuelve a pedir
const enCurso = new Map();     // clave -> { promesa, interesados }
const cola = [];
let enVuelo = 0;
let sinSesion = false;

const NOMBRE = 'camca-teselas-' + new Date().toISOString().slice(0, 7);
let almacen = null;

/** El guardado del mes. Los de meses anteriores se borran: así el mapa se renueva solo. */
function abrir() {
  almacen ??= (async () => {
    if (!('caches' in globalThis)) return null;
    try {
      for (const n of await caches.keys()) {
        if (n.startsWith('camca-teselas-') && n !== NOMBRE) caches.delete(n);
      }
      return await caches.open(NOMBRE);
    } catch {
      return null;    // navegación privada, disco lleno: se sigue sin guardar
    }
  })();
  return almacen;
}

function recordar(clave, blob) {
  const url = URL.createObjectURL(blob);
  memoria.set(clave, url);
  if (memoria.size > MAX_EN_MEMORIA) {
    const [vieja, urlVieja] = memoria.entries().next().value;
    memoria.delete(vieja);
    URL.revokeObjectURL(urlVieja);
  }
  return url;
}

function bombear() {
  while (enVuelo < MAX_EN_VUELO && cola.length) {
    const t = cola.shift();
    if (!t.haceFalta()) { t.resolver(null); continue; }
    enVuelo++;
    t.tarea().then(t.resolver, () => t.resolver(null)).finally(() => { enVuelo--; bombear(); });
  }
}

async function bajar(clave, guardado) {
  const tok = await sesion.token();
  let res;
  try {
    res = await fetch(BASE + clave, {
      headers: tok ? { Authorization: 'Bearer ' + tok } : {},
      credentials: 'same-origin',
    });
  } catch {
    return null;    // sin red: se vuelve a intentar con el próximo movimiento
  }
  // Con la sesión vencida no tiene sentido seguir pidiendo: el resto del
  // panel ya lo está diciendo.
  if (res.status === 401) { sinSesion = true; return null; }
  if (!res.ok || !(res.headers.get('Content-Type') ?? '').startsWith('image/')) {
    negadas.set(clave, Date.now() + NO_INSISTIR_MS);
    return null;
  }
  if (guardado) {
    try { await guardado.put(BASE + clave, res.clone()); } catch { /* sin lugar: se sigue sin guardar */ }
  }
  return res.blob();
}

/**
 * La dirección de la imagen de una tesela, o null si no hay.
 *
 * @param {() => boolean} haceFalta se consulta justo antes de pedirla al
 *        servidor: si el mapa ya se movió, no se pide.
 * @returns {Promise<string|null>}
 */
export function tesela(z, x, y, haceFalta = () => true) {
  const clave = z + '/' + x + '/' + y;

  const guardada = memoria.get(clave);
  if (guardada) {
    memoria.delete(clave);
    memoria.set(clave, guardada);
    return Promise.resolve(guardada);
  }
  if (sinSesion || (negadas.get(clave) ?? 0) > Date.now()) return Promise.resolve(null);

  const yaPedida = enCurso.get(clave);
  if (yaPedida) {
    yaPedida.interesados.push(haceFalta);
    return yaPedida.promesa;
  }

  const interesados = [haceFalta];
  const promesa = (async () => {
    const guardado = await abrir();
    if (guardado) {
      try {
        const r = await guardado.match(BASE + clave);
        if (r) return recordar(clave, await r.blob());
      } catch { /* se pide al servidor */ }
    }
    const blob = await new Promise((resolver) => {
      cola.push({ tarea: () => bajar(clave, guardado), haceFalta: () => interesados.some((f) => f()), resolver });
      bombear();
    });
    return blob ? recordar(clave, blob) : null;
  })().finally(() => enCurso.delete(clave));

  enCurso.set(clave, { promesa, interesados });
  return promesa;
}
