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
import { ico } from './iconos.js';

const $ = (id) => document.getElementById(id);

export const NOMBRES = { manana: 'Mañana', tarde: 'Tarde', noche: 'Noche' };

let ctx = null;
let eleccion = null;          // el turno elegido en la tarjeta, antes de abrirlo
let ultimoDelDia = null;      // la respuesta del diálogo de cierre

/** El turno que corresponde a esta hora: lo que se sugiere al abrir. */
export function sugerido(fecha = new Date()) {
  const h = fecha.getHours();
  return h < 12 ? 'manana' : (h < 19 ? 'tarde' : 'noche');
}

/** El turno abierto de la jornada, o null. */
export function turnoAbierto(j) {
  return (j?.turnos ?? []).find((t) => t.estado === 'abierto') ?? null;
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

  for (const b of document.querySelectorAll('[data-ultimo]')) {
    b.addEventListener('click', () => {
      ultimoDelDia = b.dataset.ultimo === 'si';
      for (const x of document.querySelectorAll('[data-ultimo]')) x.setAttribute('aria-pressed', String(x === b));
      $('trn-error').textContent = '';
    });
  }
  $('trn-cancelar')?.addEventListener('click', () => { $('dialogo-turno').hidden = true; });
  $('trn-confirmar')?.addEventListener('click', confirmarCierre);
}

export function pintarTurno(j) {
  const tarjeta = $('turno');
  if (!tarjeta) return;
  if (!j || !j.usa_turnos || !j.es_hoy) { tarjeta.hidden = true; return; }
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

  const cerrados = (j.turnos ?? []).filter((t) => t.estado === 'cerrado');
  $('turnos-hechos').innerHTML = cerrados.map((t) =>
    '<li>' + ico('tilde') + '<span><b>' + NOMBRES[t.turno] + '</b> · ' + horaLocal(t.inicio_utc) +
    (t.fin_utc ? ' a ' + horaLocal(t.fin_utc) : '') + (t.ultimo_del_dia ? ' · último del día' : '') + '</span></li>'
  ).join('');
}

async function abrir() {
  const j = ctx.jornada();
  if (!j || !eleccion || turnoAbierto(j)) return;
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
  eleccion = null;
  ctx.repintar();
}

/** El diálogo de cierre: si es el último del día (FJ.8 suma el odómetro). */
export function pedirCierre() {
  const j = ctx.jornada();
  const t = turnoAbierto(j);
  if (!t) return;
  ultimoDelDia = null;
  for (const x of document.querySelectorAll('[data-ultimo]')) x.setAttribute('aria-pressed', 'false');
  $('trn-error').textContent = '';
  $('trn-sub').textContent = 'Turno ' + NOMBRES[t.turno].toLowerCase() + ', desde las ' + horaLocal(t.inicio_utc);
  $('dialogo-turno').hidden = false;
}

async function confirmarCierre() {
  const j = ctx.jornada();
  const t = turnoAbierto(j);
  if (!t) { $('dialogo-turno').hidden = true; return; }
  if (ultimoDelDia === null) {
    $('trn-error').textContent = 'Decí si es el último turno del día.';
    return;
  }
  const ahora = Date.now();
  t.estado = 'cerrado';
  t.fin_utc = new Date(ahora).toISOString().slice(0, 19);
  t.ultimo_del_dia = ultimoDelDia;
  await ctx.guardar();
  await cola.encolar('turno_cerrado', { turno_uuid: t.uuid, fin_ms: ahora, ultimo_del_dia: ultimoDelDia }, { jornada_id: j.id });
  $('dialogo-turno').hidden = true;
  ctx.repintar();
  ctx.alCerrar?.(j, t);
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
