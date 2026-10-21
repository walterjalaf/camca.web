// ============================================================
// Turnos mañana, tarde y noche. Fase 5, paso FJ.5.
//
// En las jornadas de campaña (Los Azules) el trabajo se cuenta por turno, como
// en la app de Juli. El turno se abre y se cierra SIN SEÑAL: se escribe en el
// estado local y en la cola, y viaja al servidor como dos eventos
// (`turno_iniciado`, `turno_cerrado`) con el uuid que le pone el teléfono. Los
// servicios que se cargan mientras está abierto llevan ese uuid (FJ.6).
//
// Mientras la jornada use turnos, no se cierra una parada sin un turno
// abierto: es lo que después agrupa el informe del turno (FJ.11).
// ============================================================

import * as cola from './cola.js';
import * as camara from './camara.js';
import * as api from './api.js';
import { sincronizarAhora } from './sync.js';
import { ico } from './iconos.js';
import * as fmt from './formato.js';

const $ = (id) => document.getElementById(id);

export const NOMBRES = { manana: 'Mañana', tarde: 'Tarde', noche: 'Noche' };

let ctx = null;
let eleccion = null;          // el turno elegido en la tarjeta, antes de abrirlo
let ultimoDelDia = null;      // la respuesta del diálogo de cierre
let fotoTablero = { inicio: null, fin: null, ticket: null };   // fotos optativas: tablero (S23) y ticket (FJ.9)
let cargoCombustible = null;  // la respuesta del diálogo de cierre (FJ.9)
let menorConfirmado = null;   // la salida menor que la última, ya avisada (revisión de la Fase 5)
let informe = null;           // el informe preparado: { turno, archivo, url, enlace } (FJ.11)
let fotoPara = null;

/**
 * El odómetro como lo escribe el chofer (FJ.8). «51.763», «51 763» y «51763»
 * son lo mismo; «51,7» o «abc» no son un odómetro: el tablero muestra km
 * enteros. La app de Juli leía «45.820» como 45,82 km.
 */
export function leerKm(texto) {
  const t = String(texto ?? '').trim();
  if (!/^\d{1,3}([. ]\d{3})*$|^\d{1,7}$/.test(t)) return null;
  return Number(t.replace(/\D/g, ''));
}

const miles = (n) => fmt.entero(n) + ' km';
const lts = (n) => Number(n).toLocaleString('es-AR', { maximumFractionDigits: 2 }) + ' L';

/** «85», «85,5» y «85.5» son litros; «8,555» o «abc», no (FJ.9). */
export function leerLitros(texto) {
  const t = String(texto ?? '').trim();
  if (!/^\d{1,4}([.,]\d{1,2})?$/.test(t)) return null;
  return Number(t.replace(',', '.'));
}
const diaMes = (f) => f.slice(8, 10) + '/' + f.slice(5, 7);

/** ¿Hay que pedir el odómetro de salida al abrir este turno? */
function pideInicio(j) {
  return !!j?.odometro && !j.odometro.inicio;
}

/** El turno que corresponde a esta hora: lo que se sugiere al abrir. */
export function sugerido(fecha = new Date()) {
  const h = fecha.getHours();
  return h < 12 ? 'manana' : (h < 19 ? 'tarde' : 'noche');
}

// El chofer de este teléfono (revisión de la Fase 5).
let yo = null;
export function establecerUsuario(id) { yo = id ?? null; }

/**
 * El turno abierto de la jornada EN ESTE TELÉFONO, o null: el de su chofer, o
 * uno abierto acá que todavía no llegó al servidor. Con dos choferes de la
 * cuadrilla en turnos que se pisan (mañana y tarde), el teléfono de la tarde
 * tomaba el turno de la mañana y le cargaba (y le deshacía) los baños.
 */
export function turnoAbierto(j) {
  return (j?.turnos ?? []).find((t) => t.estado === 'abierto' && (t.local || yo === null || t.chofer_id == null || t.chofer_id === yo)) ?? null;
}

const horaLocal = (utc) => new Date(utc + (utc.endsWith('Z') ? '' : 'Z'))
  .toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', hour12: false });

/**
 * @param {{jornada: () => object|null, guardar: () => Promise<void>, repintar: () => void,
 *          alCerrar?: (j: object, turno: object) => void}} c
 */
export function montarTurno(c) {
  ctx = c;
  for (const b of document.querySelectorAll('[data-turno]')) {
    b.addEventListener('click', () => {
      if (b.disabled) return;
      eleccion = b.dataset.turno;
      pintarTurno(ctx.jornada());
    });
  }
  $('btn-abrir-turno')?.addEventListener('click', abrir);
  $('btn-cerrar-turno')?.addEventListener('click', () => pedirCierre());
  $('turno-km-inicio')?.addEventListener('input', () => { $('turno-error').textContent = ''; });
  for (const id of ['trn-km-fin', 'trn-litros', 'trn-comb-km', 'trn-comb-lugar']) {
    $(id)?.addEventListener('input', () => { $('trn-error').textContent = ''; });
  }

  // La foto del tablero es optativa (S23): un solo input de archivo para
  // las dos, con capture para que en el teléfono abra la cámara.
  $('turno-odo-foto')?.addEventListener('click', () => { fotoPara = 'inicio'; $('odo-foto').click(); });
  $('trn-odo-foto')?.addEventListener('click', () => { fotoPara = 'fin'; $('odo-foto').click(); });
  $('trn-ticket-foto')?.addEventListener('click', () => { fotoPara = 'ticket'; $('odo-foto').click(); });
  for (const b of document.querySelectorAll('[data-combustible]')) {
    b.addEventListener('click', () => {
      cargoCombustible = b.dataset.combustible === 'si';
      for (const x of document.querySelectorAll('[data-combustible]')) x.setAttribute('aria-pressed', String(x === b));
      $('trn-comb').hidden = !cargoCombustible;
      $('trn-error').textContent = '';
      if (cargoCombustible) $('trn-litros').focus();
    });
  }
  $('odo-foto')?.addEventListener('change', async (ev) => {
    const archivo = ev.target.files?.[0];
    ev.target.value = '';
    if (!archivo || !fotoPara) return;
    const cual = fotoPara;
    fotoPara = null;
    try {
      const j = ctx.jornada();
      const ahora = new Date();
      fotoTablero[cual] = await camara.procesar(archivo, {
        sitio: (cual === 'ticket' ? 'Ticket de combustible' : 'Odómetro') + ' · ' + (j?.odometro?.patente ?? '') +
               (cual === 'ticket' ? '' : ' · ' + (cual === 'inicio' ? 'salida' : 'llegada')),
        linea2: ahora.toLocaleDateString('es-AR') + ' ' + ahora.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', hour12: false }) + ' · CAMCA',
      }, camara.FOTO_UNIDAD);
      $({ inicio: 'turno-odo-foto', fin: 'trn-odo-foto', ticket: 'trn-ticket-foto' }[cual]).textContent =
        cual === 'ticket' ? 'Foto del ticket cargada' : 'Foto del tablero cargada';
    } catch (e) {
      $(cual === 'inicio' ? 'turno-error' : 'trn-error').textContent = 'No se pudo procesar la foto: ' + e.message;
    }
  });

  for (const b of document.querySelectorAll('[data-ultimo]')) {
    b.addEventListener('click', () => {
      ultimoDelDia = b.dataset.ultimo === 'si';
      for (const x of document.querySelectorAll('[data-ultimo]')) x.setAttribute('aria-pressed', String(x === b));
      $('trn-error').textContent = '';
      // El odómetro de llegada, en el último turno del día de la camioneta.
      const j = ctx.jornada();
      const pide = ultimoDelDia && !!j?.odometro && !j.odometro.fin;
      $('trn-odo').hidden = !pide;
      if (pide) {
        $('trn-odo-nota').textContent = j.odometro.inicio ? 'Salió con ' + miles(j.odometro.inicio.km) + '.' : 'No hay odómetro de salida de hoy.';
        $('trn-km-fin').focus();
      }
    });
  }
  $('trn-cancelar')?.addEventListener('click', () => { $('dialogo-turno').hidden = true; });
  $('trn-confirmar')?.addEventListener('click', confirmarCierre);

  // El informe del turno (FJ.11).
  $('turnos-hechos')?.addEventListener('click', (ev) => {
    const b = ev.target.closest('[data-informe]');
    if (!b) return;
    const j = ctx.jornada();
    const t = (j?.turnos ?? []).find((x) => x.uuid === b.dataset.informe);
    if (t) abrirInforme(j, t);
  });
  $('inf-preparar')?.addEventListener('click', prepararInforme);
  $('inf-compartir')?.addEventListener('click', compartirInforme);
  $('inf-ver')?.addEventListener('click', () => {
    if (!informe?.url) return;
    const a = document.createElement('a');
    a.href = informe.url; a.target = '_blank'; a.rel = 'noopener';
    document.body.appendChild(a); a.click(); a.remove();
  });
  $('inf-cerrar')?.addEventListener('click', cerrarInforme);
}

export function pintarTurno(j) {
  const tarjeta = $('turno');
  if (!tarjeta) return;
  // También la de ayer si tiene un turno abierto: el turno noche pasa la
  // medianoche y se cierra al otro día (revisión de la Fase 5).
  if (!j || !j.usa_turnos || !(j.es_hoy || turnoAbierto(j))) { tarjeta.hidden = true; return; }
  tarjeta.hidden = false;

  const abierto = turnoAbierto(j);
  const usados = new Set((j.turnos ?? []).map((t) => t.turno));
  $('turno-abierto').hidden = !abierto;
  $('turno-elegir').hidden = !!abierto;

  if (abierto) {
    $('turno-nombre').textContent = 'Turno ' + NOMBRES[abierto.turno].toLowerCase();
    $('turno-desde').textContent = 'desde las ' + horaLocal(abierto.inicio_utc) +
      (abierto.chofer ? ' · ' + abierto.chofer : '');
  } else {
    // El odómetro de salida, sólo la primera vez del día para esta camioneta.
    const pide = pideInicio(j);
    $('turno-odo').hidden = !pide;
    if (pide) {
      const u = j.odometro.ultimo_fin;
      $('turno-odo-nota').textContent = (j.odometro.patente ? j.odometro.patente + ' · ' : '') +
        (u ? 'el último registrado es ' + miles(u.km) + ' (' + diaMes(u.fecha) + ')' : 'primer registro de esta camioneta');
    }
    // Se sugiere el de la hora, salvo que ya se haya usado.
    if (!eleccion || usados.has(eleccion)) {
      eleccion = [sugerido(), 'manana', 'tarde', 'noche'].find((t) => !usados.has(t)) ?? null;
    }
    for (const b of document.querySelectorAll('[data-turno]')) {
      const usado = usados.has(b.dataset.turno);
      b.disabled = usado;
      b.setAttribute('aria-pressed', String(b.dataset.turno === eleccion));
      b.title = usado ? 'Ese turno ya se hizo hoy' : '';
    }
    $('btn-abrir-turno').disabled = !eleccion;
    $('turno-ayuda').textContent = eleccion
      ? 'Abrí el turno antes de cargar los baños: todo lo que cargues queda en este turno.'
      : 'Los tres turnos de hoy ya se hicieron.';
  }

  const o = j.odometro;
  const litros = (j.combustible ?? []).reduce((a, c) => a + Number(c.litros), 0);
  $('turno-odo-dato').textContent = [
    o?.inicio ? 'Salida: ' + miles(o.inicio.km) + (o.fin ? ' · Llegada: ' + miles(o.fin.km) + ' · Recorrido: ' + miles(o.fin.km - o.inicio.km) : '') : '',
    litros ? 'Combustible hoy: ' + lts(litros) : '',
  ].filter(Boolean).join(' · ');

  const cerrados = (j.turnos ?? []).filter((t) => t.estado === 'cerrado');
  $('turnos-hechos').innerHTML = cerrados.map((t) =>
    '<li>' + ico('tilde') + '<span><b>' + NOMBRES[t.turno] + '</b> · ' + horaLocal(t.inicio_utc) +
    (t.fin_utc ? ' a ' + horaLocal(t.fin_utc) : '') + (t.ultimo_del_dia ? ' · último del día' : '') + '</span>' +
    '<button type="button" class="turno-informe" data-informe="' + t.uuid + '">Informe</button></li>'
  ).join('');
}

async function abrir() {
  const j = ctx.jornada();
  if (!j || !eleccion || turnoAbierto(j)) return;
  $('turno-error').textContent = '';

  // El odómetro de salida se valida ACÁ, antes de abrir: es lo que la app de
  // Juli dejaba pasar (letras, «45.820» como 45,82, menor que el anterior).
  let kmInicio = null;
  if (pideInicio(j)) {
    kmInicio = leerKm($('turno-km-inicio').value);
    if (kmInicio === null) {
      $('turno-error').textContent = 'Escribí el odómetro de salida: sólo números, sin decimales (por ejemplo 51763).';
      $('turno-km-inicio').focus();
      return;
    }
    // Menor que el último de la camioneta: se avisa, y si el chofer insiste
    // es lo que dice el tablero (el último pudo estar mal cargado). Va igual
    // y el servidor lo deja observado para la oficina. Antes no dejaba abrir
    // el turno, y sin turno no se cierra ninguna parada.
    const u = j.odometro.ultimo_fin;
    if (u && kmInicio < u.km && menorConfirmado !== kmInicio) {
      menorConfirmado = kmInicio;
      $('turno-error').textContent = 'Es menor que el último de la camioneta: ' + miles(u.km) + ' del ' + diaMes(u.fecha) +
        '. Si el tablero dice ' + miles(kmInicio) + ', tocá «Abrir el turno» otra vez: se manda marcado para que la oficina lo revise.';
      $('turno-km-inicio').focus();
      return;
    }
  }
  const ahora = Date.now();
  const t = {
    uuid: cola.uuid(),
    turno: eleccion,
    estado: 'abierto',
    inicio_utc: new Date(ahora).toISOString().slice(0, 19),
    fin_utc: null,
    ultimo_del_dia: false,
    chofer: null,
    local: true,
  };
  // Primero el estado local, después la cola: si el teléfono se apaga entre
  // las dos, al volver el turno sigue abierto y el evento se reconstruye del
  // estado (ver campo.js, fusionarConPendientes).
  j.turnos = [...(j.turnos ?? []), t];
  await ctx.guardar();
  await cola.encolar('turno_iniciado', { turno_uuid: t.uuid, turno: t.turno, inicio_ms: ahora }, { jornada_id: j.id });
  if (kmInicio !== null) {
    await declararKm(j, 'inicio', kmInicio, t.uuid, ahora);
    $('turno-km-inicio').value = '';
  }
  eleccion = null;
  ctx.repintar();
}

/** La carga de combustible: al estado local, el ticket a la cola, el evento a la cola. */
async function registrarCarga(j, carga, turnoUuid, ahora) {
  const foto = fotoTablero.ticket;
  let ticketUuid = null;
  if (foto) {
    ticketUuid = await cola.encolarAdjunto('foto', foto.blob, { jornada_id: j.id, sha256: foto.sha256, categoria: 'ticket' });
    fotoTablero.ticket = null;
    $('trn-ticket-foto').textContent = 'Foto del ticket (opcional)';
  }
  const uuid = cola.uuid();
  j.combustible = [...(j.combustible ?? []), { uuid, ...carga, cargado_utc: new Date(ahora).toISOString().slice(0, 19), local: true }];
  await ctx.guardar();
  await cola.encolar('combustible_cargado', {
    carga_uuid: uuid, litros: carga.litros, km: carga.km, lugar: carga.lugar, ticket_uuid: ticketUuid,
    turno_uuid: turnoUuid, cargado_ms: ahora, vehiculo_id: j.odometro?.vehiculo_id ?? null,
  }, { jornada_id: j.id });
}

/** La lectura del odómetro: al estado local, la foto a la cola, el evento a la cola. */
async function declararKm(j, momento, km, turnoUuid, ahora) {
  const foto = fotoTablero[momento];
  let fotoUuid = null;
  if (foto) {
    fotoUuid = await cola.encolarAdjunto('foto', foto.blob, { jornada_id: j.id, sha256: foto.sha256, categoria: 'odometro' });
    fotoTablero[momento] = null;
    $(momento === 'inicio' ? 'turno-odo-foto' : 'trn-odo-foto').textContent = 'Foto del tablero (opcional)';
  }
  j.odometro = { ...j.odometro, [momento]: { km, estado: 'local' } };
  await ctx.guardar();
  await cola.encolar('odometro_declarado', {
    lectura_uuid: cola.uuid(), momento, km, turno_uuid: turnoUuid, leido_ms: ahora, foto_uuid: fotoUuid,
    vehiculo_id: j.odometro.vehiculo_id,
  }, { jornada_id: j.id });
}

/** El diálogo de cierre: si es el último del día (FJ.8 suma el odómetro). */
export function pedirCierre() {
  const j = ctx.jornada();
  const t = turnoAbierto(j);
  if (!t) return;
  ultimoDelDia = null;
  for (const x of document.querySelectorAll('[data-ultimo]')) x.setAttribute('aria-pressed', 'false');
  $('trn-error').textContent = '';
  $('trn-odo').hidden = true;
  $('trn-km-fin').value = '';
  cargoCombustible = null;
  for (const x of document.querySelectorAll('[data-combustible]')) x.setAttribute('aria-pressed', 'false');
  $('trn-comb').hidden = true;
  // Sin camioneta no hay a qué cargarle el combustible.
  $('trn-comb-pregunta').hidden = !j.odometro;
  for (const id of ['trn-litros', 'trn-comb-km', 'trn-comb-lugar']) $(id).value = '';
  $('trn-sub').textContent = 'Turno ' + NOMBRES[t.turno].toLowerCase() + ', desde las ' + horaLocal(t.inicio_utc);
  $('dialogo-turno').hidden = false;
  document.querySelector('[data-ultimo="si"]')?.focus();
}

async function confirmarCierre() {
  const j = ctx.jornada();
  const t = turnoAbierto(j);
  if (!t) { $('dialogo-turno').hidden = true; return; }
  // Un aviso viejo no se queda en pantalla mientras se guarda lo corregido.
  $('trn-error').textContent = '';
  if (ultimoDelDia === null) {
    $('trn-error').textContent = 'Decí si es el último turno del día.';
    return;
  }
  let kmFin = null;
  if (ultimoDelDia && j.odometro && !j.odometro.fin) {
    kmFin = leerKm($('trn-km-fin').value);
    if (kmFin === null) {
      $('trn-error').textContent = 'Escribí el odómetro de llegada: sólo números, sin decimales.';
      $('trn-km-fin').focus();
      return;
    }
    const ini = j.odometro.inicio?.km;
    if (ini !== undefined && kmFin < ini) {
      $('trn-error').textContent = 'No puede ser menor que el de salida (' + miles(ini) + ').';
      return;
    }
    if (ini !== undefined && kmFin - ini > (j.odometro.tope_diario ?? 1000)) {
      $('trn-error').textContent = 'Son ' + miles(kmFin - ini) + ' en un día: revisá el número.';
      return;
    }
  }
  // El combustible, como lo preguntaba la app de Juli al terminar (FJ.9).
  let carga = null;
  if (j.odometro) {
    if (cargoCombustible === null) {
      $('trn-error').textContent = 'Decí si cargaste combustible en este turno.';
      return;
    }
    if (cargoCombustible) {
      const litros = leerLitros($('trn-litros').value);
      const tope = ctx.topeCombustible?.() ?? 400;
      if (litros === null || litros <= 0) {
        $('trn-error').textContent = 'Escribí los litros cargados (por ejemplo 85 o 85,5).';
        $('trn-litros').focus();
        return;
      }
      if (litros > tope) {
        $('trn-error').textContent = 'Son ' + lts(litros) + ' en una carga: más de ' + tope + ' L no entra en el tanque. Revisá el número.';
        return;
      }
      const kmTexto = $('trn-comb-km').value.trim();
      const km = kmTexto === '' ? null : leerKm(kmTexto);
      if (kmTexto !== '' && km === null) {
        $('trn-error').textContent = 'El odómetro de la carga son sólo números, sin decimales.';
        return;
      }
      carga = { litros, km, lugar: $('trn-comb-lugar').value.trim() || null };
    }
  }
  const ahora = Date.now();
  t.estado = 'cerrado';
  t.fin_utc = new Date(ahora).toISOString().slice(0, 19);
  t.ultimo_del_dia = ultimoDelDia;
  await ctx.guardar();
  await cola.encolar('turno_cerrado', { turno_uuid: t.uuid, fin_ms: ahora, ultimo_del_dia: ultimoDelDia }, { jornada_id: j.id });
  if (kmFin !== null) await declararKm(j, 'fin', kmFin, t.uuid, ahora);
  if (carga) await registrarCarga(j, carga, t.uuid, ahora);
  $('dialogo-turno').hidden = true;
  ctx.repintar();
  ctx.alCerrar?.(j, t);
  // Como en la app de Juli: al terminar el turno, el informe para mandar.
  abrirInforme(j, t);
}

// ------------------------------------------------------------------
// El informe del turno (FJ.11)
//
// Dos toques y no uno, a propósito. El navegador sólo deja abrir «Compartir»
// en el instante en que la persona toca un botón: la app de Juli subía las
// fotos y armaba el PDF ANTES de compartir, y con muchas fotos ese instante
// ya había pasado, así que en vez de abrir WhatsApp descargaba el PDF. Acá
// «Preparar» sincroniza y baja el PDF, y «Compartir» lo comparte en el mismo
// toque, sin esperar nada.
// ------------------------------------------------------------------
function abrirInforme(j, t) {
  cerrarInforme();
  informe = { turno: t, jornada: j, archivo: null, url: null, enlace: null };
  $('inf-sub').textContent = 'Turno ' + NOMBRES[t.turno].toLowerCase() + ' · ' + horaLocal(t.inicio_utc) +
    (t.fin_utc ? ' a ' + horaLocal(t.fin_utc) : '');
  $('inf-estado').textContent = navigator.onLine
    ? 'Prepará el informe: primero se mandan las fotos que falten y después se arma el PDF.'
    : 'Sin señal todavía. Lo cargado ya está guardado; prepará el informe cuando haya cobertura (queda en «Turnos hechos»).';
  $('inf-preparar').hidden = false;
  $('inf-preparar').disabled = false;
  $('inf-compartir').hidden = true;
  $('inf-ver').disabled = true;
  $('dialogo-informe').hidden = false;
  $('inf-preparar').focus();
}

function cerrarInforme() {
  if (informe?.url) URL.revokeObjectURL(informe.url);
  informe = null;
  if ($('dialogo-informe')) $('dialogo-informe').hidden = true;
}

async function prepararInforme() {
  if (!informe) return;
  // Si mientras tanto se cierra y se abre el de otro turno, este resultado ya
  // no va (revisión de la Fase 5).
  const inf = informe;
  const t = informe.turno;
  const boton = $('inf-preparar');
  boton.disabled = true;
  try {
    $('inf-estado').textContent = 'Mandando lo que falta…';
    await sincronizarAhora().catch(() => {});
    if (informe !== inf) return;
    // Lo que todavía no subió figura «pendiente» en el informe: se dice.
    const sinSubir = (await cola.adjuntosPendientes()).filter((a) => a.jornada_id === inf.jornada?.id).length;
    $('inf-estado').textContent = 'Armando el PDF…';
    const blob = await api.documento('/turno/' + t.uuid + '/informe');
    if (informe !== inf) return;
    // El enlace firmado, por si el teléfono no puede compartir archivos: se
    // pide ahora para que «Compartir» no tenga que esperar nada.
    const enlace = await api.pedir('/turno/' + t.uuid + '/enlace', { metodo: 'POST', cuerpo: {} }).catch(() => null);
    if (informe !== inf) return;
    informe.enlace = enlace;
    const nombre = 'Turno_' + (informe.jornada?.fecha ?? '') + '_' + NOMBRES[t.turno] + '.pdf';
    informe.archivo = new File([blob], nombre, { type: 'application/pdf' });
    informe.url = URL.createObjectURL(blob);
    const kb = Math.max(1, Math.round(blob.size / 1024));
    $('inf-estado').textContent = 'Listo: ' + (kb > 1024 ? (kb / 1024).toFixed(1).replace('.', ',') + ' MB' : kb + ' kB') + '. ' +
      (sinSubir > 0 ? (sinSubir === 1 ? 'Una foto todavía no subió y figura' : sinSubir + ' fotos todavía no subieron y figuran') +
        ' «pendiente»: con más señal, preparalo de nuevo. ' : '') + 'Tocá «Compartir» para mandarlo.';
    boton.hidden = true;
    $('inf-compartir').hidden = false;
    $('inf-ver').disabled = false;
  } catch (e) {
    if (informe !== inf) return;
    boton.disabled = false;
    $('inf-estado').textContent = e.codigo === 'SIN_RED' || !navigator.onLine
      ? 'Sin señal: el informe se arma en el servidor. Probá cuando haya cobertura; lo cargado no se pierde.'
      : 'No se pudo armar el informe: ' + (e.message || 'error') + '. Probá de nuevo en un rato.';
  }
}

function compartirInforme() {
  if (!informe?.archivo) return;
  const j = informe.jornada;
  const texto = 'Informe de turno – ' + (j?.ruta ?? 'CAMCA') + ' – ' + (j?.odometro?.patente ?? '') +
    ' – Turno ' + NOMBRES[informe.turno.turno].toLowerCase();
  // Sin ningún await antes: el navegador lo permite sólo en el toque.
  if (navigator.canShare && navigator.canShare({ files: [informe.archivo] })) {
    navigator.share({ files: [informe.archivo], text: texto })
      .then(() => { $('inf-estado').textContent = 'Compartido.'; })
      .catch((e) => { if (e?.name !== 'AbortError') $('inf-estado').textContent = 'No se pudo compartir: probá con «Ver» y mandalo desde ahí.'; });
    return;
  }
  // Sin compartir archivos (una computadora, un navegador viejo): el enlace
  // firmado por WhatsApp, que vence a los pocos días (S25).
  const enlace = informe.enlace?.ruta ? location.origin + informe.enlace.ruta : null;
  const a = document.createElement('a');
  a.href = 'https://wa.me/?text=' + encodeURIComponent(texto + (enlace ? '\n' + enlace : ''));
  a.target = '_blank'; a.rel = 'noopener';
  document.body.appendChild(a); a.click(); a.remove();
  $('inf-estado').textContent = enlace ? 'Se abrió WhatsApp con el enlace al informe.' : 'Se abrió WhatsApp. Adjuntá el PDF desde «Ver».';
}

/**
 * Funde los turnos del servidor con los del teléfono. Gana el del teléfono
 * mientras tenga un evento sin confirmar (el servidor todavía no lo vio);
 * si no, gana el servidor, que además trae los de otros de la cuadrilla.
 */
export function fundirTurnos(servidor = [], local = [], pendientes = []) {
  const enVuelo = new Set(pendientes
    .filter((r) => r.tipo === 'turno_iniciado' || r.tipo === 'turno_cerrado')
    .map((r) => r.datos?.turno_uuid));
  const porUuid = new Map(servidor.map((t) => [t.uuid, t]));
  for (const t of local) {
    if (enVuelo.has(t.uuid) || !porUuid.has(t.uuid)) {
      // Lo local sin evento pendiente y sin estar en el servidor fue
      // rechazado: se conserva igual, para que el chofer lo vea y lo diga.
      if (!enVuelo.has(t.uuid) && !porUuid.has(t.uuid) && !t.local) continue;
      porUuid.set(t.uuid, { ...porUuid.get(t.uuid), ...t });
    }
  }
  return [...porUuid.values()].sort((a, b) => String(a.inicio_utc).localeCompare(String(b.inicio_utc)));
}
