// ============================================================
// Flota (F3.8): dónde está cada camión ahora, y por dónde anduvo un día.
//
// Dos vistas sobre el mismo mapa de calles:
//
//   AHORA      la última posición de cada unidad, con la edad del dato y el
//              rastro de la última hora. Una posición de hace media hora no
//              dice dónde está el camión: dice dónde estaba.
//   RECORRIDO  una unidad y un día: el camino, dónde se detuvo y cuánto, y
//              las paradas que tenía la ruta de ese día. Lo medido va en
//              tinta llena; lo que no se sabe (un tramo sin posiciones) va
//              punteado, nunca unido con una línea como si se supiera.
//
// La pantalla pide /flota cada 30 segundos, sólo mientras la pestaña está a
// la vista y la ventana no está minimizada: un panel abierto toda la noche
// en otra pestaña no tiene por qué seguir preguntando. Wialon no aparece por
// ningún lado: las posiciones salen de nuestra base, que llena el cron.
//
// El mapa se arma UNA vez y después sólo se le cambian los datos: rearmarlo
// en cada refresco lo devolvería al encuadre inicial cada 30 segundos, justo
// cuando alguien lo había acercado para mirar una esquina.
// ============================================================

import * as api from './api.js';
import * as fmt from './formato.js';
import { MapaCalles } from './mapa_calles.js';
import { tesela } from './teselas.js';

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

const CADA_MS = 30000;
const ZONA = 'America/Argentina/Buenos_Aires';
const ESTADOS_JORNADA = {
  planificada: 'planificada',
  en_curso: 'en curso',
  cerrada: 'cerrada, con evidencias subiendo',
  cerrada_confirmada: 'cerrada y confirmada',
};
const ESTADOS_PARADA = { ejecutada: 'hecha', no_ejecutada: 'no se hizo', planificada: 'pendiente' };
const CONCILIACION = {
  doble: 'el teléfono y el camión coinciden',
  solo_flota: 'lo dice sólo el camión',
  solo_telefono: 'lo dice sólo el teléfono',
  contradiccion: 'el teléfono y el camión no coinciden',
  sin_evidencia: 'sin evidencia de ninguno de los dos',
};

const hora = (t) => new Date(t * 1000).toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: ZONA });
const horaConSegundos = (iso) => new Date(iso).toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone: ZONA });
/** «2026-10-01 21:43:33» en UTC, como lo guarda la base, a segundos. */
const deUtc = (s) => Date.parse(String(s).replace(' ', 'T') + 'Z') / 1000;
const diaHora = (t) => new Date(t * 1000).toLocaleString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: ZONA });
const sumarDias = (f, n) => new Date(Date.parse(f + 'T12:00:00Z') + n * 86400000).toISOString().slice(0, 10);
const fechaLarga = (f) => new Date(f + 'T12:00:00Z').toLocaleDateString('es-AR', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });
const fechaCorta = (f) => new Date(f + 'T12:00:00Z').toLocaleDateString('es-AR', { weekday: 'short', timeZone: 'UTC' }).replace('.', '') +
  ' ' + f.slice(8, 10) + '/' + f.slice(5, 7);
const nombreDe = (u) => u.patente || u.nombre;
const n1 = (v) => Number(v).toFixed(1);

function duracion(seg) {
  const m = Math.round(seg / 60);
  return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0') + ' min';
}

let ctx = { marcarConexion: () => {}, error: () => {} };
let timer = null;
let mapa = null;
let vista = 'vivo';                        // 'vivo' | 'recorrido'
let vivo = null;                           // la última respuesta de /flota
let rec = null;                            // la última respuesta de /flota/recorrido
let sel = { unidad: null, fecha: null };   // lo que se eligió mirar en «recorrido»
let cursor = null;                         // punto que marca el deslizador; null = el último
let reproduccion = null;
let falla = '';
let recPintado = null;                    // el recorrido que ya está dibujado en la pantalla

/** El recorrido cargado, sólo si es el que se eligió: mientras llega otro no se dibuja el anterior. */
const recorridoElegido = () => (rec && rec.unidad.id === sel.unidad && rec.fecha === sel.fecha ? rec : null);

const aLaVista = () => !$('flota').closest('[data-panel]').hidden && document.visibilityState === 'visible';

export function iniciar(opciones) {
  ctx = { ...ctx, ...opciones };
  const caja = $('flota');
  caja.addEventListener('click', alClic);
  caja.addEventListener('change', alCambiar);
  caja.addEventListener('input', (ev) => { if (ev.target.id === 'flota-cursor') moverCursor(Number(ev.target.value)); });
  document.addEventListener('visibilitychange', () => { if (aLaVista()) cargar(true); });
}

function programar() {
  clearTimeout(timer);
  if (aLaVista()) timer = setTimeout(() => { if (aLaVista()) cargar(true); }, CADA_MS);
}

export async function cargar(silencioso = false) {
  if (!vivo && !silencioso) $('flota').innerHTML = '<p class="app-nota">Cargando…</p>';
  try {
    const d = await api.pedir('/flota');
    ctx.marcarConexion(true, 'conectado');
    vivo = d;
    // El recorrido de HOY sigue creciendo: se vuelve a pedir en cada refresco.
    // El de un día pasado no cambia, y no se vuelve a pedir.
    if (vista === 'recorrido' && sel.unidad !== null && (sel.fecha === d.hoy || !recorridoElegido())) {
      try { await pedirRecorrido(); falla = ''; } catch (e) { falla = e?.message || 'No se pudo cargar el recorrido.'; }
    }
    pintar();
  } catch (e) {
    if (!silencioso || !vivo) {
      mapa?.destruir();
      mapa = null;
      ctx.error('flota', e);
    } else {
      ctx.marcarConexion(false, 'sin conexión');
    }
  }
  programar();
}

// ------------------------------------------------------------------
// Qué se mira
// ------------------------------------------------------------------

async function pedirRecorrido() {
  const { unidad, fecha } = sel;
  const d = await api.pedir('/flota/recorrido?unidad=' + encodeURIComponent(unidad) + '&fecha=' + encodeURIComponent(fecha));
  if (sel.unidad !== unidad || sel.fecha !== fecha) return;     // mientras llegaba se eligió otra cosa
  const otro = !rec || rec.unidad.id !== d.unidad.id || rec.fecha !== d.fecha;
  rec = d;
  if (otro) {
    cursor = null;
    detener();
    if (mapa) mapa.tocado = false;
  } else if (cursor !== null) {
    cursor = Math.min(cursor, d.puntos.length - 1);
  }
}

/**
 * Pasa a mirar el recorrido de una unidad en un día.
 *
 * @param {object} [op]
 * @param {boolean} [op.buscarUltimo] si ese día no tiene posiciones, salta al
 *        último que sí tenga. Es para cuando no se eligió un día (se tocó un
 *        camión en el mapa): abrir en un día vacío obligaría a adivinar cuál no lo está.
 */
async function elegir(unidad, fecha, op = {}) {
  detener();
  sel = { unidad, fecha: fecha > vivo.hoy ? vivo.hoy : fecha };
  vista = 'recorrido';
  falla = '';
  pintar();
  try {
    await pedirRecorrido();
    if (op.buscarUltimo && rec && rec.resumen.puntos === 0 && rec.dias.length && sel.unidad === unidad) {
      sel = { unidad, fecha: rec.dias[0].fecha };
      await pedirRecorrido();
    }
    ctx.marcarConexion(true, 'conectado');
  } catch (e) {
    if (e?.esAuth) { ctx.error('flota', e); return; }   // de vuelta a la entrada
    falla = e?.message || 'No se pudo cargar el recorrido.';
  }
  pintar();
  programar();
}

/** Desde otra pestaña del panel (el cierre del día) o desde un camión del mapa. */
export async function abrirRecorrido(unidad, fecha = null) {
  if (!vivo) await cargar();
  if (!vivo) return;
  await elegir(Number(unidad), fecha ?? vivo.hoy, { buscarUltimo: fecha === null });
}

function cambiarVista(v) {
  if (v === vista) return;
  detener();
  if (v === 'recorrido') {
    // Sin unidad elegida, la primera que tenga posición.
    const unidad = sel.unidad ?? (vivo.unidades.find((u) => u.lat !== null) ?? vivo.unidades[0]).id;
    elegir(unidad, sel.fecha ?? vivo.hoy, { buscarUltimo: sel.fecha === null });
    return;
  }
  vista = v;
  if (mapa) mapa.tocado = false;
  pintar();
}

function alClic(ev) {
  const b = ev.target.closest('button');
  if (!b || !vivo) return;
  if (b.id === 'flota-actualizar') { cargar(true); return; }
  switch (b.dataset.flota) {
    case 'vista': cambiarVista(b.dataset.vista); break;
    case 'recorrido': abrirRecorrido(b.dataset.unidad); break;
    case 'dia': elegir(sel.unidad, sumarDias(sel.fecha, Number(b.dataset.paso))); break;
    case 'hoy': elegir(sel.unidad, vivo.hoy); break;
    case 'fecha': elegir(sel.unidad, b.dataset.fecha); break;
    case 'reproducir': reproducir(); break;
    case 'ir': {
      const d = recorridoElegido()?.detenciones[Number(b.dataset.i)];
      if (!d || !mapa) break;
      mapa.tocado = true;
      mapa.centrar(d.lat, d.lon, Math.max(mapa.z, 16));
      $('flota-mapa').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      break;
    }
    default:
  }
}

function alCambiar(ev) {
  if (!vivo) return;
  if (ev.target.id === 'flota-unidad') elegir(Number(ev.target.value), sel.fecha ?? vivo.hoy);
  // El año a medio tipear («0002-10-01») también es una fecha válida: no se pide.
  else if (ev.target.id === 'flota-fecha' && /^20\d{2}-\d{2}-\d{2}$/.test(ev.target.value)) elegir(sel.unidad, ev.target.value);
}

/** Clic sobre algo del mapa: un camión abre su recorrido. */
function tocar(valor) {
  const [tipo, id] = valor.split(':');
  if (tipo === 'u') abrirRecorrido(id);
}

// ------------------------------------------------------------------
// El deslizador: mover el camión por el recorrido
// ------------------------------------------------------------------

function textoCursor(p) {
  const v = p[3] === null || p[3] === undefined ? '' : (p[3] === 0 ? ' · detenido' : ' · ' + p[3] + ' km/h');
  return hora(p[2]) + v;
}

function moverCursor(i) {
  const r = recorridoElegido();
  if (!r || !r.puntos.length) return;
  const ultimo = r.puntos.length - 1;
  cursor = i >= ultimo ? null : Math.max(0, i);
  const p = r.puntos[cursor ?? ultimo];
  const salida = $('flota-cursor-hora');
  if (salida) salida.textContent = textoCursor(p);
  // Sólo se corre la marca: rearmar la capa entera en cada paso del
  // deslizador es lo que lo haría ir a los saltos.
  const marca = document.getElementById('flota-cursor-m');
  if (marca && mapa) {
    const [x, y] = mapa.local(p[0], p[1]);
    marca.setAttribute('transform', 'translate(' + n1(x) + ' ' + n1(y) + ')');
  }
}

function reproducir() {
  if (reproduccion) { detener(); return; }
  const r = recorridoElegido();
  if (!r || r.puntos.length < 2) return;
  const ultimo = r.puntos.length - 1;
  let i = cursor === null ? 0 : cursor;
  // Unos 400 cuadros como mucho: un día entero se ve en veinte segundos.
  const paso = Math.max(1, Math.round(r.puntos.length / 400));
  reproduccion = setInterval(() => {
    i = Math.min(ultimo, i + paso);
    const barra = $('flota-cursor');
    if (barra) barra.value = String(i);
    moverCursor(i);
    if (i >= ultimo) detener();
  }, 50);
  rotularReproducir();
}

function detener() {
  clearInterval(reproduccion);
  reproduccion = null;
  rotularReproducir();
}

function rotularReproducir() {
  const b = document.querySelector('#flota button[data-flota="reproducir"]');
  if (b) b.textContent = reproduccion ? 'Pausar' : 'Reproducir el recorrido';
}

// ------------------------------------------------------------------
// Lo que se dibuja sobre el mapa
// ------------------------------------------------------------------

function marcaBase(c, b) {
  const [x, y] = c.xy(b.lat, b.lon);
  return '<rect class="flota-base" x="' + n1(x - 8) + '" y="' + n1(y - 8) + '" width="16" height="16" rx="3"><title>' + esc(b.nombre) + '</title></rect>';
}

function capaVivo(c) {
  const d = vivo;
  if (!d) return '';
  const conPos = d.unidades.filter((u) => u.lat !== null);
  const bases = d.bases.map((b) => marcaBase(c, b)).join('');
  const rastros = conPos.filter((u) => u.rastro.length > 1).map((u) =>
    '<polyline class="flota-rastro" points="' + u.rastro.map(([la, lo]) => c.xy(la, lo).map(n1).join(',')).join(' ') + '" />').join('');

  // Dos camiones en la base son un solo punto en el mapa. Los rótulos se
  // apilan en vez de pisarse: si no, se lee una patente que no existe.
  const apilados = [];
  const unidades = conPos.map((u) => {
    const [x, y] = c.xy(u.lat, u.lon);
    const vecinos = apilados.filter((p) => Math.abs(p[0] - x) < 26 && Math.abs(p[1] - y) < 26).length;
    apilados.push([x, y]);
    const titulo = nombreDe(u) + (u.asignado ? ' · ' + u.asignado : '') + ' · hace ' + u.edad_min + ' min' +
      (u.velocidad ? ' · ' + u.velocidad + ' km/h' : '') + '. Tocá para ver su recorrido.';
    // El rumbo sólo si se está moviendo: el de un camión quieto es ruido del GPS.
    const rumbo = u.velocidad > 3 && u.curso !== null
      ? '<path class="flota-rumbo" d="M0 -19 L6 -10 L-6 -10 Z" transform="translate(' + n1(x) + ' ' + n1(y) + ') rotate(' + u.curso + ')" />'
      : '';
    return '<g class="flota-unidad' + (u.senial_vieja ? ' flota-unidad--vieja' : '') + '" data-mc="u:' + u.id + '" tabindex="0" role="button" aria-label="' + esc(titulo) + '">' +
      rumbo + '<circle cx="' + n1(x) + '" cy="' + n1(y) + '" r="9" />' +
      '<text class="flota-rotulo" x="' + n1(x + 14) + '" y="' + n1(y + 4 + vecinos * 15) + '">' + esc(nombreDe(u)) + '</text>' +
      '<title>' + esc(titulo) + '</title></g>';
  }).join('');
  return bases + rastros + unidades;
}

/** El camino, cortado donde no hubo posiciones: de ahí sale una línea punteada. */
function trazas(c, r) {
  const cortes = new Set(r.huecos.map((h) => h.desde));
  const tramos = [];
  const huecos = [];
  const flechas = [];
  let actual = [];
  let previo = null;
  let andado = 0;
  let proxima = 70;
  for (const p of r.puntos) {
    const [x, y] = c.xy(p[0], p[1]);
    if (previo && cortes.has(previo.t)) {
      if (actual.length > 1) tramos.push(actual);
      actual = [];
      huecos.push('<line class="flota-hueco" x1="' + n1(previo.x) + '" y1="' + n1(previo.y) + '" x2="' + n1(x) + '" y2="' + n1(y) + '" />');
    } else if (previo) {
      // Una punta de flecha cada tanto: sin ella un recorrido de ida y vuelta
      // por la misma calle no dice para qué lado iba.
      const largo = Math.hypot(x - previo.x, y - previo.y);
      while (largo > 0.5 && andado + largo >= proxima && flechas.length < 80) {
        const f = (proxima - andado) / largo;
        const giro = (Math.atan2(y - previo.y, x - previo.x) * 180) / Math.PI;
        flechas.push('<path class="flota-flecha" d="M-5 -5 L5 0 L-5 5 Z" transform="translate(' +
          n1(previo.x + (x - previo.x) * f) + ' ' + n1(previo.y + (y - previo.y) * f) + ') rotate(' + n1(giro) + ')" />');
        proxima += 150;
      }
      andado += largo;
    }
    actual.push(n1(x) + ',' + n1(y));
    previo = { x, y, t: p[2] };
  }
  if (actual.length > 1) tramos.push(actual);
  const linea = (clase) => tramos.map((t) => '<polyline class="' + clase + '" points="' + t.join(' ') + '" />').join('');
  return linea('flota-traza-borde') + linea('flota-traza') + huecos.join('') + flechas.join('');
}

function tituloParada(p) {
  const estado = ESTADOS_PARADA[p.estado] ?? p.estado;
  const partes = ['Parada ' + p.orden, p.sitio, estado + (p.estado === 'no_ejecutada' && p.motivo ? ': ' + p.motivo : '')];
  if (p.arribo) partes.push('llegó ' + hora(deUtc(p.arribo)));
  if (CONCILIACION[p.conciliacion]) partes.push(CONCILIACION[p.conciliacion]);
  return partes.join(' · ');
}

function capaRecorrido(c) {
  const r = recorridoElegido();
  if (!r) return (vivo?.bases ?? []).map((b) => marcaBase(c, b)).join('');

  const bases = r.bases.map((b) => marcaBase(c, b)).join('');
  const detenciones = r.detenciones.map((d) => {
    const [x, y] = c.xy(d.lat, d.lon);
    // El tamaño dice cuánto estuvo: dos minutos y una hora no pesan lo mismo.
    const radio = 8 + Math.min(11, Math.sqrt(d.seg / 60) * 1.5);
    return '<circle class="flota-det" cx="' + n1(x) + '" cy="' + n1(y) + '" r="' + n1(radio) + '"><title>' +
      esc('Detenido ' + duracion(d.seg) + ' · de ' + hora(d.desde) + ' a ' + hora(d.hasta) + (d.lugar ? ' · ' + d.lugar : '')) + '</title></circle>';
  }).join('');

  // Las paradas que comparten coordenada se corren de a una al costado: una
  // encima de la otra se ve una sola, y la de abajo no se puede ni leer.
  const puestas = [];
  const paradas = r.jornadas.flatMap((j) => j.paradas).map((p) => {
    let [x, y] = c.xy(p.lat, p.lon);
    while (puestas.some((q) => Math.abs(q[0] - x) < 14 && Math.abs(q[1] - y) < 14)) x += 20;
    puestas.push([x, y]);
    // El estado se lee por color Y por forma: hecha es un círculo lleno, la
    // que no se hizo un cuadrado, la pendiente un círculo vacío.
    const forma = p.estado === 'no_ejecutada'
      ? '<rect x="' + n1(x - 10) + '" y="' + n1(y - 10) + '" width="20" height="20" rx="4" />'
      : '<circle cx="' + n1(x) + '" cy="' + n1(y) + '" r="11" />';
    return '<g class="flota-parada" data-estado="' + esc(p.estado) + '">' + forma +
      '<text x="' + n1(x) + '" y="' + n1(y + 4) + '">' + p.orden + '</text><title>' + esc(tituloParada(p)) + '</title></g>';
  }).join('');

  let extremos = '';
  if (r.puntos.length) {
    const primero = r.puntos[0];
    const [x0, y0] = c.xy(primero[0], primero[1]);
    extremos = '<circle class="flota-extremo" cx="' + n1(x0) + '" cy="' + n1(y0) + '" r="6"><title>' + esc('Primera posición del día · ' + hora(primero[2])) + '</title></circle>';
    const p = r.puntos[cursor ?? r.puntos.length - 1];
    const [x, y] = c.xy(p[0], p[1]);
    extremos += '<g class="flota-cursor" id="flota-cursor-m" transform="translate(' + n1(x) + ' ' + n1(y) + ')"><circle r="10" /><circle class="flota-cursor-centro" r="4" /></g>';
  }
  return bases + trazas(c, r) + detenciones + paradas + extremos;
}

// ------------------------------------------------------------------
// La pantalla
// ------------------------------------------------------------------

/**
 * Por qué el rastreo no está en vivo. «No responde» a secas no le dice a
 * nadie qué hacer: sin token, rechazado por Wialon y sin muestreo no los
 * arregla la misma persona.
 */
function avisoRastreo(r) {
  if (!r || r.vivo) return '';
  const viejas = ' Las posiciones de abajo pueden estar viejas.';
  const ultimo = r.ultimo_ok ? ' La última vez que respondió fue el ' + diaHora(deUtc(r.ultimo_ok)) + '.' : '';
  const causa = r.detalle ? ' (' + esc(r.detalle) + ')' : '';
  const texto = {
    sin_configurar: 'El rastreo en vivo todavía no está conectado: falta cargar el token de Wialon en el servidor. ' +
      'Lo que se ve abajo es lo último que quedó guardado.',
    en_espera: 'El rastreo de flota no está respondiendo' + causa + '. Se vuelve a intentar' +
      (r.hasta ? ' el ' + diaHora(deUtc(r.hasta)) : ' más tarde') + '.' +
      // Sólo cuando fue Wialon el que dijo que no: ahí esperar no lo arregla.
      (/token|acceso denegado/i.test(r.detalle ?? '') ? ' Wialon rechazó el token: hay que cargar uno nuevo en el servidor.' : '') + viejas,
    sin_muestreo: 'El muestreo del rastreo no está corriendo' + (r.muestreo ? ' desde el ' + diaHora(deUtc(r.muestreo)) : '') +
      ': hay que revisar la tarea programada del servidor.' + viejas,
  }[r.estado] ?? 'El rastreo de flota no está respondiendo' + (r.detalle ? ': ' + esc(r.detalle) : '') + '.' + viejas;
  return '<div class="app-pendientes flota-aviso" role="status">' + texto + ultimo + '</div>';
}

const ESQUELETO =
  '<div id="flota-aviso"></div>' +
  '<div class="app-tarjeta tarjeta-filtro">' +
    '<div class="tar-cabeza flota-cabeza">' +
      '<div class="flota-vistas" role="group" aria-label="Qué se mira">' +
        '<button class="ind-preset" type="button" data-flota="vista" data-vista="vivo" aria-pressed="true">Ahora</button>' +
        '<button class="ind-preset" type="button" data-flota="vista" data-vista="recorrido" aria-pressed="false">Recorrido de un día</button>' +
      '</div>' +
      '<p class="app-nota" id="flota-hora" role="status"></p>' +
      '<button class="app-btn rec-mini" type="button" id="flota-actualizar">Actualizar ahora</button>' +
    '</div>' +
    '<div class="filtro-fecha flota-filtro" id="flota-filtro" hidden>' +
      '<div class="app-campo"><label for="flota-unidad">Unidad</label><select id="flota-unidad"></select></div>' +
      '<div class="app-campo"><label for="flota-fecha">Día</label><input id="flota-fecha" type="date" /></div>' +
      '<button class="app-btn rec-mini" type="button" data-flota="dia" data-paso="-1">Día anterior</button>' +
      '<button class="app-btn rec-mini" type="button" data-flota="dia" data-paso="1">Día siguiente</button>' +
      '<button class="app-btn rec-mini" type="button" data-flota="hoy">Hoy</button>' +
    '</div>' +
    '<div class="flota-dias" id="flota-dias" hidden></div>' +
    '<div class="flota-lienzo" id="flota-mapa"></div>' +
    '<ul class="leyenda flota-leyenda" id="flota-leyenda"></ul>' +
    '<div id="flota-resumen"></div>' +
  '</div>' +
  '<div id="flota-detalle"></div>';

const deLeyenda = (clase, texto) => '<li><i class="flota-m ' + clase + '"></i> ' + texto + '</li>';
const LEYENDA_VIVO = deLeyenda('flota-m--unidad', 'al día') + deLeyenda('flota-m--vieja', 'señal de más de 15 min') +
  deLeyenda('flota-m--base', 'base') + deLeyenda('flota-m--rastro', 'última hora');
const LEYENDA_RECORRIDO = deLeyenda('flota-m--traza', 'recorrido') + deLeyenda('flota-m--hueco', 'sin datos') +
  deLeyenda('flota-m--det', 'detención') + deLeyenda('flota-m--hecha', 'parada hecha') + deLeyenda('flota-m--nohecha', 'no se hizo') +
  deLeyenda('flota-m--pendiente', 'pendiente') + deLeyenda('flota-m--base', 'base');

function armar(d) {
  if ($('flota-mapa')) return;
  mapa?.destruir();
  recPintado = null;
  $('flota').innerHTML = ESQUELETO;
  mapa = new MapaCalles($('flota-mapa'), {
    etiqueta: 'Mapa de la flota. Se arrastra; con las flechas se mueve y con más y menos se acerca.',
    // Sin proveedor de teselas configurado el mapa queda sobre fondo liso: la
    // flota se ve igual, sin las calles.
    teselas: d.mapa?.activo ? tesela : null,
    zoomMax: d.mapa?.zoom_max ?? 18,
    atribucion: d.mapa?.activo ? { texto: d.mapa.atribucion, url: d.mapa.atribucion_url } : null,
    capa: (c) => (vista === 'recorrido' ? capaRecorrido(c) : capaVivo(c)),
    alTocar: tocar,
    alEncuadrar: encuadrar,
  });
}

function encuadrar() {
  if (!mapa || !vivo) return;
  const r = vista === 'recorrido' ? recorridoElegido() : null;
  let puntos;
  if (r) {
    puntos = r.puntos.map((p) => [p[0], p[1]]);
    for (const j of r.jornadas) for (const p of j.paradas) puntos.push([p.lat, p.lon]);
    if (!puntos.length) puntos = r.bases.map((b) => [b.lat, b.lon]);
  } else {
    puntos = [
      ...vivo.unidades.filter((u) => u.lat !== null).flatMap((u) => [[u.lat, u.lon], ...u.rastro]),
      ...vivo.bases.map((b) => [b.lat, b.lon]),
    ];
  }
  if (!puntos.length) return;
  // La flota entera se mira de más lejos que un recorrido: con todos los
  // camiones en la base, abrir a nivel de vereda no muestra dónde es eso.
  mapa.encuadrar(puntos, { zoomMax: r ? 16 : 15 });
  mapa.tocado = false;
}

function pintar() {
  const d = vivo;
  const aviso = avisoRastreo(d.rastreo);
  if (!d.unidades.length) {
    mapa?.destruir();
    mapa = null;
    $('flota').innerHTML = aviso + '<div class="app-tarjeta"><p class="app-titulo">Sin unidades</p>' +
      '<p class="app-nota">Todavía no se registró ninguna unidad: aparecen solas la primera vez que el rastreo responde.</p></div>';
    return;
  }
  armar(d);
  $('flota-aviso').innerHTML = aviso;
  for (const b of document.querySelectorAll('#flota button[data-vista]')) {
    b.setAttribute('aria-pressed', String(b.dataset.vista === vista));
  }
  $('flota-filtro').hidden = vista !== 'recorrido';
  $('flota-dias').hidden = vista !== 'recorrido';
  if (vista === 'recorrido') pintarRecorrido(); else pintarVivo();
  mapa.actualizar();
  if (!mapa.tocado) encuadrar();
}

function pintarVivo() {
  const d = vivo;
  recPintado = null;
  $('flota-hora').textContent = 'Actualizado a las ' + horaConSegundos(d.generado) + ' · se actualiza sola cada 30 s';
  $('flota-leyenda').innerHTML = LEYENDA_VIVO;
  $('flota-resumen').innerHTML = '';
  $('flota-detalle').innerHTML =
    '<div class="app-tarjeta"><div class="tabla-envoltorio"><table class="tabla">' +
    '<thead><tr><th>Unidad</th><th>Hoy</th><th>Última posición</th><th class="num">Antigüedad</th>' +
    '<th class="num">Velocidad</th><th>Odómetro</th><th></th></tr></thead><tbody>' +
    d.unidades.map((u) => {
      const vieja = u.senial_vieja
        ? '<span class="sello sello--aviso">' + u.edad_min + ' min</span>'
        : (u.edad_min === null ? '—' : u.edad_min + ' min');
      const pos = u.lat === null ? '—'
        : '<a href="https://www.google.com/maps/search/?api=1&query=' + u.lat + ',' + u.lon +
          '" target="_blank" rel="noopener">' + u.lat.toFixed(5) + ', ' + u.lon.toFixed(5) + '</a>';
      const odo = u.reporta_odo === null ? 'sin datos aún' : (u.reporta_odo ? 'sí' : 'no reporta');
      return '<tr data-unidad="' + u.id + '"><td><b>' + esc(nombreDe(u)) + '</b>' + (u.patente ? '<div class="cli-falta">' + esc(u.nombre) + '</div>' : '') + '</td>' +
        '<td>' + esc(u.asignado ?? '—') + '</td>' +
        '<td>' + pos + '</td><td class="num">' + vieja + '</td>' +
        '<td class="num">' + (u.velocidad === null ? '—' : u.velocidad + ' km/h') + '</td>' +
        '<td>' + odo + '</td>' +
        '<td><button class="app-btn rec-mini" type="button" data-flota="recorrido" data-unidad="' + u.id + '">Ver recorrido</button></td></tr>';
    }).join('') +
    '</tbody></table></div></div>';
}

function pintarRecorrido() {
  const lista = vivo.unidades.map((u) => [u.id, nombreDe(u)]);
  const firma = JSON.stringify(lista);
  const unidades = $('flota-unidad');
  // La lista sólo se rearma si cambió: rearmarla en cada refresco la cerraría
  // en la cara de quien la tiene desplegada.
  if (unidades.dataset.firma !== firma) {
    unidades.innerHTML = lista.map(([id, n]) => '<option value="' + id + '">' + esc(n) + '</option>').join('');
    unidades.dataset.firma = firma;
  }
  unidades.value = String(sel.unidad);
  const fecha = $('flota-fecha');
  fecha.max = vivo.hoy;
  if (document.activeElement !== fecha) fecha.value = sel.fecha;
  document.querySelector('#flota button[data-paso="1"]').disabled = sel.fecha >= vivo.hoy;
  $('flota-leyenda').innerHTML = LEYENDA_RECORRIDO;

  const r = recorridoElegido();
  if (!r) {
    $('flota-hora').textContent = falla ? '' : 'Cargando el recorrido…';
    $('flota-dias').innerHTML = '';
    $('flota-resumen').innerHTML = falla ? '<p class="app-nota flota-jornada" role="alert">' + esc(falla) + '</p>' : '';
    $('flota-detalle').innerHTML = '';
    recPintado = null;
    return;
  }
  // El recorrido de un día pasado no cambia: no se vuelve a pintar en cada
  // refresco, que le sacaría el deslizador de la mano a quien lo está moviendo.
  if (r === recPintado) return;
  recPintado = r;

  const esHoy = r.fecha === vivo.hoy;
  $('flota-hora').textContent = esHoy
    ? 'Recorrido de hoy · actualizado a las ' + horaConSegundos(r.generado) + ' · se actualiza sola cada 30 s'
    : 'Recorrido del ' + fechaLarga(r.fecha);
  $('flota-dias').innerHTML = r.dias.length
    ? '<span>Días con recorrido:</span>' + r.dias.slice(0, 14).map((x) =>
        '<button class="flota-dia" type="button" data-flota="fecha" data-fecha="' + esc(x.fecha) + '" aria-pressed="' + (x.fecha === r.fecha) + '">' +
        esc(fechaCorta(x.fecha)) + '</button>').join('')
    : '<span>Esta unidad todavía no tiene posiciones guardadas.</span>';
  $('flota-resumen').innerHTML = resumen(r);
  $('flota-detalle').innerHTML = detenciones(r);
}

function resumen(r) {
  const s = r.resumen;
  const jornadas = r.jornadas.map((j) => {
    const hechas = j.paradas.filter((p) => p.estado === 'ejecutada').length;
    return '<p class="app-nota flota-jornada">Ruta <b>' + esc(j.ruta) + '</b> · ' + esc(j.chofer || 'sin chofer asignado') + ' · ' +
      esc(ESTADOS_JORNADA[j.estado] ?? j.estado) + ' · ' + hechas + ' de ' + fmt.plural(j.paradas.length, 'parada hecha', 'paradas hechas') + '</p>';
  }).join('') || '<p class="app-nota flota-jornada">Ese día esta unidad no tenía una ruta asignada.</p>';

  if (!s.puntos) {
    return jornadas + '<p class="app-nota flota-jornada"><b>Sin posiciones de ' + esc(nombreDe(r.unidad)) + ' el ' + esc(fechaLarga(r.fecha)) + '.</b>' +
      (r.dias.length ? ' Elegí arriba uno de los días con recorrido.' : '') + '</p>';
  }

  // Los km se presentan por lo que son: sin odómetro es una suma de
  // distancias entre posiciones, que infla por el ruido del GPS.
  const cifras = [
    [hora(s.desde), 'primera posición'],
    [hora(s.hasta), 'última posición'],
    [fmt.km(s.km), s.km_fuente === 'odometro' ? 'por odómetro' : 'aproximado por posiciones'],
    [duracion(s.en_marcha_seg), 'en marcha'],
    [duracion(s.detenido_seg), 'detenido, en ' + fmt.plural(r.detenciones.length, 'detención', 'detenciones')],
    [s.vel_max === null ? '—' : s.vel_max + ' km/h', 'velocidad máxima'],
  ];
  const ultimo = r.puntos.length - 1;
  const en = cursor ?? ultimo;
  return jornadas +
    '<ul class="conteos">' + cifras.map(([n, t]) => '<li><b>' + esc(n) + '</b><span>' + esc(t) + '</span></li>').join('') + '</ul>' +
    (r.huecos.length
      ? '<p class="app-nota flota-jornada">Hay ' + fmt.plural(r.huecos.length, 'tramo', 'tramos') +
        ' sin posiciones (línea punteada): ahí no se sabe por dónde fue el camión.</p>'
      : '') +
    '<div class="flota-cursor-caja">' +
      '<label for="flota-cursor">Mover el camión por el recorrido</label>' +
      '<input id="flota-cursor" type="range" min="0" max="' + ultimo + '" value="' + en + '" />' +
      '<button class="app-btn rec-mini" type="button" data-flota="reproducir">' + (reproduccion ? 'Pausar' : 'Reproducir el recorrido') + '</button>' +
      '<output class="flota-cursor-hora" id="flota-cursor-hora" for="flota-cursor">' + esc(textoCursor(r.puntos[en])) + '</output>' +
    '</div>';
}

function detenciones(r) {
  if (!r.resumen.puntos) return '';
  if (!r.detenciones.length) {
    return '<div class="app-tarjeta"><p class="app-nota">Ese día el camión no estuvo detenido más de dos minutos en ningún lugar.</p></div>';
  }
  return '<div class="app-tarjeta"><p class="app-titulo">Dónde se detuvo</p><div class="tabla-envoltorio"><table class="tabla">' +
    '<thead><tr><th>Llegó</th><th>Se fue</th><th class="num">Estuvo</th><th>Dónde</th><th></th></tr></thead><tbody>' +
    r.detenciones.map((d, i) => {
      const punto = '<a href="https://www.google.com/maps/search/?api=1&query=' + d.lat + ',' + d.lon +
        '" target="_blank" rel="noopener">' + d.lat.toFixed(5) + ', ' + d.lon.toFixed(5) + '</a>';
      const donde = d.tipo === 'base' ? '<b>Base</b><div class="cli-falta">' + esc(d.lugar) + '</div>'
        : d.tipo === 'parada' ? '<b>Parada ' + d.orden + '</b> · ' + esc(d.lugar)
        : d.tipo === 'sitio' ? esc(d.lugar) + '<div class="cli-falta">no era una parada de la ruta de ese día</div>'
        : '<span class="sello sello--gris">fuera de los sitios conocidos</span> ' + punto;
      return '<tr><td>' + hora(d.desde) + '</td><td>' + hora(d.hasta) + '</td><td class="num">' + duracion(d.seg) + '</td>' +
        '<td>' + donde + '</td>' +
        '<td><button class="app-btn rec-mini" type="button" data-flota="ir" data-i="' + i + '">Ver en el mapa</button></td></tr>';
    }).join('') +
    '</tbody></table></div></div>';
}
