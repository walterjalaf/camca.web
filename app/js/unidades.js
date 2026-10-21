// ============================================================
// Registro baño por baño y desagotes, dentro del diálogo de la parada.
// Fase 5, paso FJ.6.
//
// Para los clientes que lo piden (Los Azules, supuesto S29) no alcanza con
// «cuántos baños»: cada baño va con su número y dos fotos —por fuera y por
// dentro—, y cada desagote con sus litros. Es lo que hacía la app de Juli y
// lo que respalda la certificación con el cliente.
//
// Lo aprendido de esa app, que se conserva: TODO se guarda en el teléfono a
// cada cambio, incluso las fotos del baño a medio cargar. En Android, abrir
// la cámara puede hacer que el sistema cierre el navegador; al volver, el
// borrador está entero (sólo se pierde la foto que se estaba sacando).
// ============================================================

import * as camara from './camara.js';
import * as cola from './cola.js';
import { leer, guardar, borrar } from './db.js';
import { ico } from './iconos.js';

const $ = (id) => document.getElementById(id);

let estado = null;        // { parada, contexto, filas, clave }
let pendienteFoto = null; // { fila, categoria } mientras la cámara está abierta

const CATEGORIAS = [['exterior', 'Por fuera'], ['interior', 'Por dentro']];

/** «13», «013», «B-013» y «b13» son el mismo baño. */
export function normalizar(numero) {
  const d = String(numero ?? '').replace(/\D+/g, '').replace(/^0+/, '');
  return d === '' && /0/.test(String(numero ?? '')) ? '0' : d;
}

/** ¿El diálogo abierto está en modo baño por baño? */
export function activas() {
  return !!estado;
}

function fotosPedidas() {
  const n = estado?.contexto?.fotosPorBanio ?? 2;
  return CATEGORIAS.slice(0, Math.max(0, Math.min(2, n)));
}

/**
 * Prepara el diálogo para la parada. Si no lleva registro por unidad, deja el
 * diálogo como siempre (la cantidad) y devuelve false.
 */
export async function preparar(parada, contexto) {
  const seccion = $('dlg-unidades');
  const campoCantidad = $('dlg-cantidad-campo');
  if (!parada.registro_por_unidad) {
    estado = null;
    if (seccion) seccion.hidden = true;
    if (campoCantidad) campoCantidad.hidden = false;
    return false;
  }
  seccion.hidden = false;
  campoCantidad.hidden = true;
  // Por el uuid del punto si lo tiene: su número puede cambiar al llegar al
  // servidor. «sumar» es el borrador de los baños que un turno le suma a una
  // parada ya hecha (revisión de la Fase 5).
  const clave = 'borrador:' + contexto.jornada_id + ':' + (parada.uuid || parada.orden) + ':' + (parada.ronda ?? 0) +
    (contexto.soloUnidades ? ':sumar' : '');
  estado = { parada, contexto, filas: [], clave };

  // Los números que el teléfono conoce para este punto, para elegir.
  $('dlg-numeros').innerHTML = (parada.unidades ?? [])
    .map((u) => '<option value="' + escapar(u.identificador) + '"></option>').join('');

  let recuperado = null;
  try { recuperado = await leer('meta', clave); } catch { /* sin borrador */ }
  $('dlg-unidades-recuperado').hidden = !(recuperado?.filas?.length);
  if (recuperado?.filas?.length) estado.filas = recuperado.filas;
  pintar();
  return true;
}

/** La clave del borrador abierto: campo.js lo borra recién cuando el cierre ya está en la cola. */
export function claveBorrador() {
  return estado?.clave ?? null;
}

/**
 * Después de confirmar Y de encolar el cierre de la parada (revisión de la
 * Fase 5): antes se borraba al confirmar, y si la app se cerraba entre eso y
 * la cola, lo cargado se perdía sin aviso.
 */
export async function borrarBorrador(clave) {
  if (!clave) return;
  try { await borrar('meta', clave); } catch { /* no estaba */ }
  if (estado?.clave === clave) estado = null;
}

/** Cerrar el diálogo sin confirmar NO borra el borrador: lo cargado no se pierde. */
export function soltar() {
  estado = null;
  pendienteFoto = null;
}

// Lo que se escribe se guarda medio segundo después de la última tecla: cada
// guardado reescribe el borrador entero, con sus fotos (revisión de la Fase 5).
let demora = null;
function guardarPronto() {
  clearTimeout(demora);
  demora = setTimeout(guardarBorrador, 500);
}

async function guardarBorrador() {
  clearTimeout(demora);
  if (!estado) return;
  try {
    await guardar('meta', { filas: estado.filas, guardado_ms: Date.now() }, estado.clave);
  } catch (e) {
    $('dlg-error').textContent = 'No se pudo guardar en el teléfono: ' + e.message;
  }
}

function posicion() {
  const p = estado?.contexto?.posicionActual?.() ?? estado?.contexto?.posicion ?? null;
  return p ? { lat: p.lat, lon: p.lon, precision_m: Math.round(p.precision ?? 0) || null } : { lat: null, lon: null, precision_m: null };
}

function agregar(tipo) {
  if (!estado) return;
  estado.filas.push({
    id: cola.uuid(),
    tipo,
    numero: '',
    litros: '',
    hora_ms: Date.now(),
    ...posicion(),
    fotos: {},
  });
  pintar();
  guardarBorrador();
  // El foco va al dato que falta: el número o los litros.
  const ultimo = $('dlg-unidades-lista').lastElementChild;
  ultimo?.querySelector('input')?.focus();
}

function quitar(id) {
  estado.filas = estado.filas.filter((f) => f.id !== id);
  pintar();
  guardarBorrador();
}

const escapar = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

function pintar() {
  const lista = $('dlg-unidades-lista');
  lista.innerHTML = '';
  const banios = estado.filas.filter((f) => f.tipo === 'limpieza').length;
  const desagotes = estado.filas.filter((f) => f.tipo === 'desagote').length;
  $('dlg-unidades-cuenta').textContent = [
    banios ? banios + (banios === 1 ? ' baño' : ' baños') : '',
    desagotes ? desagotes + (desagotes === 1 ? ' desagote' : ' desagotes') : '',
  ].filter(Boolean).join(' · ') || 'Nada cargado';

  for (const f of estado.filas) {
    const el = document.createElement('div');
    el.className = 'unidad';
    el.dataset.id = f.id;
    el.dataset.tipo = f.tipo;
    if (f.tipo === 'limpieza') {
      el.innerHTML =
        '<div class="unidad-cabeza">' +
          '<span class="unidad-tipo">' + ico('unidad') + ' Baño</span>' +
          '<input class="unidad-numero" type="text" inputmode="numeric" list="dlg-numeros" maxlength="20" ' +
                 'placeholder="Número" aria-label="Número del baño" value="' + escapar(f.numero) + '">' +
          '<button type="button" class="unidad-quitar" aria-label="Quitar este baño">×</button>' +
        '</div>' +
        '<div class="unidad-fotos">' +
          fotosPedidas().map(([cat, nombre]) => {
            const foto = f.fotos?.[cat];
            return '<button type="button" class="unidad-foto" data-cat="' + cat + '" data-tiene="' + (foto ? '1' : '0') + '">' +
              (foto ? '<img alt="' + nombre + '">' : ico('foto')) + '<span>' + nombre + '</span></button>';
          }).join('') +
        '</div>';
      el.querySelectorAll('.unidad-foto').forEach((b) => {
        const foto = f.fotos?.[b.dataset.cat];
        const img = b.querySelector('img');
        if (foto && img) {
          img.src = URL.createObjectURL(foto.blob);
          img.onload = () => URL.revokeObjectURL(img.src);
        }
        b.onclick = () => sacarFoto(f, b.dataset.cat);
      });
      el.querySelector('.unidad-numero').oninput = (ev) => { f.numero = ev.target.value; $('dlg-error').textContent = ''; guardarPronto(); };
    } else {
      el.innerHTML =
        '<div class="unidad-cabeza">' +
          '<span class="unidad-tipo">' + ico('gota') + ' Desagote</span>' +
          '<input class="unidad-litros" type="text" inputmode="numeric" autocomplete="off" maxlength="7" ' +
                 'placeholder="Litros" aria-label="Litros retirados" value="' + escapar(f.litros) + '">' +
          '<button type="button" class="unidad-quitar" aria-label="Quitar este desagote">×</button>' +
        '</div>';
      el.querySelector('.unidad-litros').oninput = (ev) => { f.litros = ev.target.value; $('dlg-error').textContent = ''; guardarPronto(); };
    }
    el.querySelector('.unidad-quitar').onclick = () => quitar(f.id);
    lista.appendChild(el);
  }
}

function sacarFoto(fila, categoria) {
  pendienteFoto = { id: fila.id, categoria };
  // El input con capture abre la cámara del teléfono; en una computadora,
  // el selector de archivos.
  $('dlg-foto-unidad').click();
}

async function fotoElegida(archivo) {
  if (!estado || !pendienteFoto || !archivo) return;
  const fila = estado.filas.find((f) => f.id === pendienteFoto.id);
  const categoria = pendienteFoto.categoria;
  pendienteFoto = null;
  if (!fila) return;
  if (!(await camara.hayEspacio())) {
    $('dlg-error').textContent = 'Queda poco espacio en el equipo. Sincronizá antes de sacar más fotos.';
    return;
  }
  try {
    const coord = posicion();
    if (coord.lat !== null && fila.lat === null) Object.assign(fila, coord);
    const ahora = new Date();
    const foto = await camara.procesar(archivo, {
      sitio: (estado.parada.nombre || 'CAMCA') + ' · Baño ' + (fila.numero || '?') + ' · ' + (categoria === 'exterior' ? 'por fuera' : 'por dentro'),
      linea2: ahora.toLocaleDateString('es-AR') + ' ' +
              ahora.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', hour12: false }) + ' · ' +
              (coord.lat !== null ? coord.lat.toFixed(5) + ', ' + coord.lon.toFixed(5) : 'sin GPS') + ' · CAMCA',
    }, camara.FOTO_UNIDAD);
    fila.fotos = { ...fila.fotos, [categoria]: { blob: foto.blob, sha256: foto.sha256 } };
    $('dlg-error').textContent = '';
    pintar();
    await guardarBorrador();
  } catch (e) {
    $('dlg-error').textContent = 'No se pudo procesar la foto: ' + e.message;
  }
}

/** Lo que falta para poder confirmar, dicho en castellano. Null si está bien. */
export function falta() {
  if (!estado) return null;
  if (!estado.filas.length) return 'Cargá al menos un baño o un desagote.';
  const vistos = new Map();
  for (const [i, f] of estado.filas.entries()) {
    if (f.tipo === 'limpieza') {
      const n = normalizar(f.numero);
      if (!String(f.numero).trim()) return 'Falta el número del baño ' + (i + 1) + ' de la lista.';
      if (n && vistos.has(n)) return 'El baño ' + f.numero.trim() + ' está cargado dos veces.';
      vistos.set(n, true);
      for (const [cat, nombre] of fotosPedidas()) {
        if (!f.fotos?.[cat]) return 'Al baño ' + f.numero.trim() + ' le falta la foto ' + nombre.toLowerCase() + '.';
      }
    } else {
      const l = leerLitros(f.litros);
      if (!Number.isInteger(l) || l < 1 || l > 60000) return 'Los litros del desagote: sólo números, entre 1 y 60.000 (por ejemplo 3000 o 3.000).';
    }
  }
  return null;
}

/**
 * Encola las fotos de cada baño y devuelve lo que campo.js manda como
 * eventos `servicio_registrado`, más el resumen para la tarjeta.
 */
export async function encolar() {
  const { parada, contexto } = estado;
  const servicios = [];
  const adjuntos = [];
  const porNumero = new Map((parada.unidades ?? []).map((u) => [normalizar(u.identificador), u.id]));
  for (const f of estado.filas) {
    const fotos = [];
    for (const [cat] of CATEGORIAS) {
      const foto = f.fotos?.[cat];
      if (!foto) continue;
      const uuid = await cola.encolarAdjunto('foto', foto.blob, {
        jornada_id: contexto.jornada_id,
        parada_orden: parada.orden,
        sha256: foto.sha256,
        servicio_uuid: f.id,
        categoria: cat,
        parada_uuid: parada.uuid ?? null,
      });
      fotos.push({ uuid, categoria: cat });
      adjuntos.push({ uuid, tipo: 'foto' });
    }
    servicios.push({
      servicio_uuid: f.id,
      parada_orden: parada.orden,
      ...(parada.uuid ? { parada_uuid: parada.uuid } : {}),
      ronda: parada.ronda ?? 0,
      turno_uuid: contexto.turno_uuid ?? null,
      tipo: f.tipo,
      numero: f.tipo === 'limpieza' ? String(f.numero).trim() : null,
      activo_id: f.tipo === 'limpieza' ? (porNumero.get(normalizar(f.numero)) ?? null) : null,
      litros: f.tipo === 'desagote' ? leerLitros(f.litros) : null,
      lat: f.lat, lon: f.lon, precision_m: f.precision_m,
      hora_ms: f.hora_ms,
      fotos,
    });
  }
  return {
    servicios,
    adjuntos,
    cantidad: estado.filas.filter((f) => f.tipo === 'limpieza').length,
    fotos: adjuntos.length,
  };
}

/**
 * Los litros como se escriben acá: «3.000» son tres mil, no tres (revisión
 * de la Fase 5). Con un campo numérico del navegador, «3.000» se leía 3.
 */
export function leerLitros(v) {
  const s = String(v ?? '').trim().replace(/\s+/g, '');
  if (/^\d{1,3}(\.\d{3})+$/.test(s)) return Number(s.replace(/\./g, ''));
  if (/^\d+$/.test(s)) return Number(s);
  return NaN;
}

export function montarUnidades() {
  $('dlg-agregar-banio')?.addEventListener('click', () => agregar('limpieza'));
  $('dlg-agregar-desagote')?.addEventListener('click', () => agregar('desagote'));
  $('dlg-foto-unidad')?.addEventListener('change', async (ev) => {
    const archivo = ev.target.files?.[0];
    ev.target.value = '';
    await fotoElegida(archivo);
  });
}
