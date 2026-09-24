// ============================================================
// Gestión ambiental (Obj. 5): el sistema de gestión ISO 14001 de CAMCA
// ligado a la operación.
//
//  - Disposición de efluentes (F4.2): cada servicio hecho, con la descarga en
//    planta habilitada que lo cierra o con la alerta que dice por qué no.
//  - Documentos controlados (F4.1): qué versión rige, quién la aprobó, cuándo
//    hay que revisarla y quién tomó conocimiento.
//
// Vive en su propio módulo para no seguir inflando supervisor.js; recibe de
// él lo que comparte (sesión, formato, avisos de conexión) por iniciar().
// ============================================================

import * as api from './api.js';

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const opcion = (v, t, sel) => '<option value="' + esc(v) + '"' + (String(sel) === String(v) ? ' selected' : '') + '>' + esc(t) + '</option>';
const fechaCorta = (iso) => iso ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + iso.slice(0, 4) : '';
// Un instante UTC de la base («2026-09-24 01:10:00»), como fecha de Argentina:
// aprobado a las 22 h del 23 no puede decir «el 24».
const diaArt = (utc) => utc ? fechaCorta(new Date(Date.parse(utc.replace(' ', 'T') + 'Z') - 3 * 3600e3).toISOString().slice(0, 10)) : '';

let ctx = { soyAdmin: false, marcarConexion: () => {}, error: () => {} };
let docDatos = null;
let abierto = null;   // id del documento cuyo detalle está a la vista

export function iniciar(opciones) {
  ctx = { ...ctx, ...opciones };
  for (const id of ['ambiente', 'amb-panel']) {
    $(id).addEventListener('click', (ev) => {
      const b = ev.target.closest('button[data-sga]');
      if (b) accion(b);
    });
  }
}

export async function cargar() {
  await Promise.all([cargarDisposicion(), cargarDocumentos()]);
}

async function cargarDocumentos() {
  try {
    docDatos = await api.pedir('/sga/documentos');
    ctx.marcarConexion(true, 'conectado');
    pintar();
    if (abierto !== null) await abrirDetalle(abierto, false);
  } catch (e) {
    ctx.error('amb-docs', e);
  }
}

// ------------------------------------------------------------------
// Disposición de efluentes (F4.2)
// ------------------------------------------------------------------
let dispDatos = null;
let dispDesde = null;
let dispHasta = null;
const sumarDias = (iso, n) => new Date(Date.parse(iso + 'T12:00:00Z') + n * 86400000).toISOString().slice(0, 10);
const hoyArt = () => new Date(Date.now() - 3 * 3600e3).toISOString().slice(0, 10);
const NIVEL = { alta: 'sello--mal', media: 'sello--aviso', baja: 'sello--gris' };
const ETIQUETA_ALERTA = {
  sin_disposicion: 'sin descarga', pendiente: 'en plazo', fuera_de_plazo: 'fuera de plazo', volumen_bajo: 'volumen bajo',
  planta_vencida: 'planta vencida', planta_por_vencer: 'planta por vencer',
};
const litros = (n) => Number(n).toLocaleString('es-AR') + ' L';

async function cargarDisposicion() {
  dispHasta ??= hoyArt();
  dispDesde ??= sumarDias(dispHasta, -13);
  try {
    dispDatos = await api.pedir('/ambiental?desde=' + dispDesde + '&hasta=' + dispHasta);
    ctx.marcarConexion(true, 'conectado');
    pintarDisposicion();
  } catch (e) {
    ctx.error('amb-disp', e);
  }
}

function pintarDisposicion() {
  const d = dispDatos;
  const r = d.resumen;
  const adm = ctx.soyAdmin;
  const selloAlerta = (a) => '<span class="sello ' + NIVEL[a.nivel] + '">' + esc(ETIQUETA_ALERTA[a.codigo] ?? a.codigo) + '</span>';

  const alertas = d.alertas.length
    ? '<ul class="rec-alertas">' + d.alertas.map((a) => '<li>' + selloAlerta(a) + ' ' +
        (a.fecha ? '<b>' + fechaCorta(a.fecha) + ' · ' + esc(a.ruta) + '</b> ' : '') + esc(a.texto) +
        (a.jornada_id && a.codigo === 'sin_disposicion'
          ? ' <button class="app-btn rec-mini" type="button" data-sga="amb-nueva" data-jornada="' + a.jornada_id + '">Registrar descarga</button>' : '') +
        '</li>').join('') + '</ul>'
    : '<p class="app-nota">Sin alertas: todo lo hecho en el período tiene su descarga, o todavía está en plazo.</p>';

  const conteos = '<ul class="conteos">' +
    '<li><b>' + r.servicios + '</b><span>servicios hechos</span></li>' +
    '<li><b>' + r.con_disposicion + '</b><span>con descarga trazada</span></li>' +
    '<li><b>' + r.pendientes + '</b><span>en plazo</span></li>' +
    '<li><b>' + r.sin_disposicion + '</b><span>sin descarga</span></li>' +
    '<li><b>' + litros(r.litros_dispuestos) + '</b><span>recibidos en planta, de ' + litros(r.litros_estimados) + ' estimados</span></li></ul>';

  const jornadas = d.jornadas.length
    ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Jornada</th><th>Servicios</th><th>Estimado</th>' +
      '<th>Descarga en planta</th><th>Estado</th><th></th></tr></thead><tbody>' +
      d.jornadas.map((j) => '<tr data-jornada="' + j.jornada_id + '"><td><b>' + fechaCorta(j.fecha) + '</b><div class="cli-falta">' + esc(j.ruta) + '</div></td>' +
        '<td>' + j.servicios + '<div class="cli-falta">' + j.banos + ' baños</div></td><td class="trabajo-doc">' + litros(j.litros_estimados) + '</td>' +
        '<td>' + (j.disposiciones.length
          ? j.disposiciones.map((x) => fechaCorta(x.fecha) + ' · ' + esc(x.planta) + '<div class="cli-falta">manifiesto ' + esc(x.manifiesto) + ' · ' + litros(x.litros_asignados) + '</div>').join('')
          : '—') + '</td>' +
        '<td>' + (j.alertas.length ? j.alertas.map(selloAlerta).join(' ') : '<span class="sello sello--ok">trazada</span>') + '</td>' +
        '<td>' + (j.disposiciones.length ? '' : '<button class="app-btn rec-mini" type="button" data-sga="amb-nueva" data-jornada="' + j.jornada_id + '">Registrar descarga</button>') + '</td></tr>').join('') +
      '</tbody></table></div>'
    : '<p class="app-nota">No hubo servicios hechos en el período.</p>';

  const descargas = d.descargas.length
    ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Fecha</th><th>Planta</th><th>Manifiesto</th><th>Litros</th>' +
      '<th>Jornadas</th><th></th></tr></thead><tbody>' +
      d.descargas.map((x) => '<tr data-descarga="' + x.id + '"><td>' + fechaCorta(x.fecha) + (x.patente ? '<div class="cli-falta">' + esc(x.patente) + '</div>' : '') + '</td>' +
        '<td>' + esc(x.planta) + '</td><td class="trabajo-doc">' + esc(x.manifiesto) + '</td><td class="trabajo-doc">' + litros(x.litros) + '</td>' +
        '<td>' + esc(x.jornadas) + '</td><td>' + (x.estado === 'anulada'
          ? '<span class="sello sello--gris">anulada</span><div class="cli-falta">' + esc(x.anulada_motivo) + '</div>'
          : (adm ? '<button class="app-btn rec-mini" type="button" data-sga="amb-pedir-anular" data-id="' + x.id + '">Anular</button>' : '')) + '</td></tr>').join('') +
      '</tbody></table></div>'
    : '<p class="app-nota">No hay descargas cargadas en el período.</p>';

  const plantas = (d.plantas.length
    ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Planta</th><th>Habilitación</th><th>Vence</th><th></th></tr></thead><tbody>' +
      d.plantas.map((p) => '<tr><td><b>' + esc(p.nombre) + '</b>' + (p.operador ? '<div class="cli-falta">' + esc(p.operador) + '</div>' : '') + '</td>' +
        '<td class="trabajo-doc">' + esc(p.habilitacion) + '</td>' +
        '<td>' + (p.habilitacion_vence ? fechaCorta(p.habilitacion_vence) : 'sin vencimiento declarado') + ' ' +
          (!p.activa ? '<span class="sello sello--gris">de baja</span>' : p.estado === 'vencida' ? '<span class="sello sello--mal">vencida</span>'
            : p.estado === 'por_vencer' ? '<span class="sello sello--aviso">por vencer</span>' : '<span class="sello sello--ok">vigente</span>') + '</td>' +
        '<td>' + (adm ? '<button class="app-btn rec-mini" type="button" data-sga="amb-planta" data-id="' + p.id + '">Editar</button>' : '') + '</td></tr>').join('') +
      '</tbody></table></div>'
    : '<p class="app-nota">No hay plantas cargadas. Sin una planta habilitada no se puede registrar ninguna descarga.</p>') +
    (adm ? '<div class="cli-acciones"><button class="app-btn rec-mini" type="button" data-sga="amb-planta">Agregar una planta</button></div>' : '');

  $('amb-disp').innerHTML =
    '<div class="app-tarjeta tarjeta-filtro"><div class="tar-cabeza"><p class="app-titulo">Disposición de efluentes</p>' +
    '<div class="cli-acciones"><button class="app-btn" type="button" data-sga="amb-nueva">Registrar descarga</button>' +
    '<button class="app-btn" type="button" data-sga="amb-registro">Imprimir el registro</button></div></div>' +
    '<div class="filtro-fecha"><div class="app-campo"><label for="amb-desde">Desde</label><input id="amb-desde" type="date" value="' + d.desde + '" /></div>' +
    '<div class="app-campo"><label for="amb-hasta">Hasta</label><input id="amb-hasta" type="date" value="' + d.hasta + '" /></div>' +
    '<button class="app-btn" type="button" data-sga="amb-ver">Ver</button></div>' + conteos +
    '<p class="app-titulo sga-sub">Alertas</p>' + alertas +
    '<p class="app-titulo sga-sub">Jornadas</p>' + jornadas +
    '<p class="app-nota">Estimado: baños atendidos × ' + d.config.litros_por_bano + ' L. Plazo para descargar: ' + d.config.plazo_dias + ' días desde la jornada.</p>' +
    '<p class="app-titulo sga-sub">Descargas</p>' + descargas +
    '<p class="app-titulo sga-sub">Plantas de tratamiento</p>' + plantas +
    '<p class="trabajo-error" id="amb-error-lista" role="alert" hidden></p></div>';
}

function formDescarga(jornadaId) {
  const d = dispDatos;
  const plantas = d.plantas.filter((p) => p.activa && p.estado !== 'vencida');
  const candidatas = d.jornadas;
  panel('<p class="app-titulo">Registrar una descarga en planta</p>' +
    '<p class="app-nota">Con el manifiesto que dio la planta. Marcá de qué jornadas es lo que se descargó.</p>' +
    '<form class="cli-form"><div class="app-campo"><label for="amb-fecha">Fecha de la descarga</label><input id="amb-fecha" type="date" value="' + hoyArt() + '" /></div>' +
    '<div class="app-campo"><label for="amb-planta">Planta</label><select id="amb-planta">' + plantas.map((p) => opcion(p.id, p.nombre, '')).join('') + '</select></div>' +
    '<div class="app-campo"><label for="amb-vehiculo">Vehículo <span class="conf-opcional">(opcional)</span></label><select id="amb-vehiculo"><option value="">—</option>' +
      d.vehiculos.map((v) => opcion(v.id, v.patente, '')).join('') + '</select></div>' +
    '<div class="app-campo"><label for="amb-litros">Litros recibidos</label><input id="amb-litros" type="number" min="1" max="60000" inputmode="numeric" /></div>' +
    '<div class="app-campo"><label for="amb-manifiesto">N.º de manifiesto</label><input id="amb-manifiesto" maxlength="60" /></div>' +
    '<div class="app-campo"><label for="amb-obs">Observaciones <span class="conf-opcional">(opcional)</span></label><input id="amb-obs" maxlength="255" /></div></form>' +
    (candidatas.length
      ? '<fieldset class="plan-activos"><legend>Jornadas que vacía</legend>' + candidatas.map((j) =>
          '<label><input type="checkbox" name="amb-jornada" value="' + j.jornada_id + '"' + (String(j.jornada_id) === String(jornadaId) ? ' checked' : '') + ' /> ' +
          fechaCorta(j.fecha) + ' · ' + esc(j.ruta) + ' <span class="cli-falta">' + litros(j.litros_estimados) + (j.disposiciones.length ? ' · ya tiene descarga' : '') + '</span></label>').join('') +
        '</fieldset>'
      : '<p class="app-nota">No hay jornadas con servicios hechos en el período elegido.</p>') +
    (plantas.length ? '' : '<p class="app-nota">No hay ninguna planta con la habilitación vigente: pedile a administración que la cargue.</p>') +
    '<p class="trabajo-error" id="sga-error" role="alert" hidden></p>' +
    (plantas.length ? botones('data-sga="amb-guardar"', 'Registrar')
                    : '<div class="cli-acciones"><button class="app-btn" type="button" data-sga="cerrar">Cerrar</button></div>'));
  $('amb-litros').focus({ preventScroll: true });
}

function formPlanta(id) {
  const p = dispDatos.plantas.find((x) => x.id === Number(id)) ?? {};
  panel('<p class="app-titulo">' + (p.id ? 'Planta ' + esc(p.nombre) : 'Agregar una planta de tratamiento') + '</p>' +
    '<p class="app-nota">Sólo se registran descargas en plantas con la habilitación vigente ese día.</p>' +
    '<form class="cli-form"><div class="app-campo"><label for="pl-nombre">Nombre</label><input id="pl-nombre" maxlength="120" value="' + esc(p.nombre ?? '') + '" /></div>' +
    '<div class="app-campo"><label for="pl-operador">Operador <span class="conf-opcional">(opcional)</span></label><input id="pl-operador" maxlength="120" value="' + esc(p.operador ?? '') + '" /></div>' +
    '<div class="app-campo"><label for="pl-hab">N.º de habilitación</label><input id="pl-hab" maxlength="60" value="' + esc(p.habilitacion ?? '') + '" /></div>' +
    '<div class="app-campo"><label for="pl-vence">Vence <span class="conf-opcional">(si tiene)</span></label><input id="pl-vence" type="date" value="' + esc(p.habilitacion_vence ?? '') + '" /></div>' +
    '<div class="app-campo"><label for="pl-dir">Dirección <span class="conf-opcional">(opcional)</span></label><input id="pl-dir" maxlength="200" value="' + esc(p.direccion ?? '') + '" /></div>' +
    (p.id ? '<div class="app-campo"><label for="pl-activa">Estado</label><select id="pl-activa">' + opcion('1', 'activa', p.activa ? '1' : '0') + opcion('0', 'de baja', p.activa ? '1' : '0') + '</select></div>' : '') +
    '</form><p class="trabajo-error" id="sga-error" role="alert" hidden></p>' +
    botones('data-sga="amb-guardar-planta"' + (p.id ? ' data-id="' + p.id + '"' : ''), 'Guardar'));
  $('pl-nombre').focus({ preventScroll: true });
}

async function abrirRegistro() {
  const ventana = window.open('', '_blank');
  try {
    const blob = await api.documento('/ambiental/registro?desde=' + dispDatos.desde + '&hasta=' + dispDatos.hasta);
    const url = URL.createObjectURL(new Blob([blob], { type: 'text/html' }));
    if (ventana) ventana.location.href = url; else location.href = url;
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  } catch (e) {
    ventana?.close();
    mostrarError(e, 'amb-error-lista');
  }
}

// ------------------------------------------------------------------
// Documentos controlados
// ------------------------------------------------------------------
const REVISION = {
  vencido: ['sello--mal', 'revisión vencida'],
  por_vencer: ['sello--aviso', 'revisar pronto'],
};
const ESTADO_VERSION = {
  borrador: ['sello--gris', 'borrador'], en_revision: ['sello--aviso', 'en revisión'],
  vigente: ['sello--ok', 'vigente'], obsoleta: ['sello--gris', 'obsoleta'], descartada: ['sello--gris', 'descartada'],
};
const sello = ([clase, texto]) => '<span class="sello ' + clase + '">' + esc(texto) + '</span>';

function pintar() {
  const d = docDatos;
  const pendientes = d.mis_pendientes.length
    ? '<div class="app-tarjeta tarjeta-filtro"><p class="app-titulo">Tenés que leer</p><ul class="rec-alertas">' +
      d.mis_pendientes.map((p) => '<li><b class="trabajo-doc">' + esc(p.codigo) + ' v' + p.version + '</b> ' + esc(p.titulo) +
        ' <button class="app-btn rec-mini" type="button" data-sga="abrir-archivo" data-version="' + p.version_id + '">Abrir</button>' +
        ' <button class="app-btn rec-mini" type="button" data-sga="leido" data-version="' + p.version_id + '">Lo leí</button></li>').join('') +
      '</ul><p class="trabajo-error" id="sga-error-pend" role="alert" hidden></p></div>'
    : '';

  const activos = d.documentos.filter((x) => x.activo);
  const vencidos = activos.filter((x) => x.vigente?.revision === 'vencido').length;
  const sinVigente = activos.filter((x) => !x.vigente).length;
  const conteos = '<ul class="conteos"><li><b>' + activos.length + '</b><span>documentos activos</span></li>' +
    '<li><b>' + vencidos + '</b><span>con la revisión vencida</span></li>' +
    '<li><b>' + sinVigente + '</b><span>sin versión aprobada</span></li></ul>';

  const filas = d.documentos.map((x) => {
    const vig = x.vigente;
    const estado = !x.activo ? sello(['sello--gris', 'retirado'])
      : !vig ? sello(['sello--aviso', 'sin versión vigente'])
      : (REVISION[vig.revision] ? sello(REVISION[vig.revision]) : sello(['sello--ok', 'en fecha']));
    return '<tr data-doc="' + x.id + '"><td><b class="trabajo-doc">' + esc(x.codigo) + '</b><div class="cli-falta">' + esc(x.tipo_texto) + '</div></td>' +
      '<td>' + esc(x.titulo) + (x.proceso ? '<div class="cli-falta">' + esc(x.proceso) + '</div>' : '') + '</td>' +
      '<td>' + (vig ? 'v' + vig.version + '<div class="cli-falta">desde ' + fechaCorta(vig.desde) + '</div>' : '—') + '</td>' +
      '<td>' + estado + (vig?.revisar_antes ? '<div class="cli-falta">revisar antes del ' + fechaCorta(vig.revisar_antes) + '</div>' : '') + '</td>' +
      '<td>' + (vig && vig.distribuidos ? vig.leidos + ' de ' + vig.distribuidos : '—') + '</td>' +
      '<td>' + (x.en_curso ? 'v' + x.en_curso.version + ' ' + sello(ESTADO_VERSION[x.en_curso.estado]) : '') + '</td>' +
      '<td><button class="app-btn rec-mini" type="button" data-sga="ver" data-doc="' + x.id + '">Ver</button></td></tr>';
  }).join('');

  $('amb-leer').innerHTML = pendientes;
  $('amb-docs').innerHTML =
    '<div class="app-tarjeta tarjeta-filtro"><div class="tar-cabeza"><p class="app-titulo">Documentos controlados</p>' +
    '<button class="app-btn" type="button" data-sga="nuevo">Nuevo documento</button></div>' + conteos +
    (d.documentos.length
      ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Código</th><th>Título</th><th>Vigente</th><th>Revisión</th>' +
        '<th>Leído</th><th>En curso</th><th></th></tr></thead><tbody>' + filas + '</tbody></table></div>'
      : '<p class="app-nota">Todavía no hay documentos. Empezá por la política ambiental y el procedimiento de disposición de efluentes.</p>') +
    '</div>';
}

function panel(html) {
  $('amb-panel').innerHTML = html ? '<div class="app-tarjeta tarjeta-filtro">' + html + '</div>' : '';
  if (html) $('amb-panel').scrollIntoView({ block: 'start' });
}

function mostrarError(e, id = 'sga-error') {
  const p = $(id);
  if (!p) return;
  p.textContent = e?.campos ? Object.values(e.campos).join(' ') : (e?.message || 'No se pudo.');
  p.hidden = false;
}

const botones = (accionData, texto) => '<div class="cli-acciones"><button class="app-btn app-btn--principal" type="button" ' + accionData + '>' +
  texto + '</button><button class="app-btn" type="button" data-sga="cerrar">Cerrar</button></div>';

function formNuevo() {
  panel('<p class="app-titulo">Nuevo documento</p>' +
    '<p class="app-nota">Nace con su versión 1 en borrador. Después se le sube el PDF y se envía a revisión.</p>' +
    '<form class="cli-form"><div class="app-campo"><label for="sga-codigo">Código</label><input id="sga-codigo" maxlength="30" placeholder="PR-AMB-001" /></div>' +
    '<div class="app-campo"><label for="sga-titulo">Título</label><input id="sga-titulo" maxlength="160" /></div>' +
    '<div class="app-campo"><label for="sga-tipo">Tipo</label><select id="sga-tipo">' +
      Object.entries(docDatos.tipos).map(([k, t]) => opcion(k, t, 'procedimiento')).join('') + '</select></div>' +
    '<div class="app-campo"><label for="sga-proceso">Proceso <span class="conf-opcional">(opcional)</span></label><input id="sga-proceso" maxlength="80" /></div>' +
    '<div class="app-campo"><label for="sga-meses">Revisar cada (meses)</label><input id="sga-meses" type="number" min="1" max="60" value="12" /></div>' +
    '</form><p class="trabajo-error" id="sga-error" role="alert" hidden></p>' + botones('data-sga="crear"', 'Crear'));
  $('sga-codigo').focus({ preventScroll: true });
}

async function abrirDetalle(id, desplazar = true) {
  abierto = id;
  let d;
  try {
    d = await api.pedir('/sga/documento/' + id);
  } catch (e) {
    panel('<p class="app-titulo">No se pudo abrir</p><p class="app-nota">' + esc(e.message) + '</p>' + botones('data-sga="cerrar"', 'Cerrar'));
    return;
  }
  const adm = ctx.soyAdmin;
  const vig = d.versiones.find((v) => v.estado === 'vigente');
  const enCurso = d.versiones.find((v) => v.estado === 'borrador' || v.estado === 'en_revision');

  const versiones = d.versiones.map((v) => {
    let acciones = '';
    if (v.archivo) acciones += '<button class="app-btn rec-mini" type="button" data-sga="abrir-archivo" data-version="' + v.version_id + '">Abrir PDF</button> ';
    if (v.estado === 'borrador' && d.activo) {
      acciones += '<div class="filtro-fecha sga-subir"><div class="app-campo"><label for="sga-pdf-' + v.version_id + '">PDF de la v' + v.version + '</label>' +
        '<input id="sga-pdf-' + v.version_id + '" type="file" accept="application/pdf" /></div>' +
        '<button class="app-btn rec-mini" type="button" data-sga="subir" data-version="' + v.version_id + '">Subir</button></div>' +
        '<button class="app-btn rec-mini app-btn--principal" type="button" data-sga="enviar" data-version="' + v.version_id + '"' + (v.archivo ? '' : ' disabled') + '>Enviar a revisión</button> ' +
        '<button class="app-btn rec-mini" type="button" data-sga="pedir-motivo" data-que="descartar" data-version="' + v.version_id + '">Descartar</button>';
    }
    if (v.estado === 'en_revision' && adm) {
      acciones += '<button class="app-btn rec-mini app-btn--principal" type="button" data-sga="aprobar" data-version="' + v.version_id + '">Aprobar</button> ' +
        '<button class="app-btn rec-mini" type="button" data-sga="pedir-motivo" data-que="devolver" data-version="' + v.version_id + '">Devolver</button>';
    }
    const quien = [v.elaborado_por ? 'elaboró ' + esc(v.elaborado_por) : '',
                   v.aprobado_por ? 'aprobó ' + esc(v.aprobado_por) + ' el ' + diaArt(v.aprobado_utc) : ''].filter(Boolean).join(' · ');
    return '<tr data-version="' + v.version_id + '"><td><b>v' + v.version + '</b></td><td>' + sello(ESTADO_VERSION[v.estado]) +
      (v.revision && REVISION[v.revision] ? ' ' + sello(REVISION[v.revision]) : '') +
      (v.devuelta_motivo ? '<div class="cli-falta">' + (v.estado === 'descartada' ? 'Descartada: ' : 'Devuelta: ') + esc(v.devuelta_motivo) + '</div>' : '') + '</td>' +
      '<td>' + esc(v.cambios) + '<div class="cli-falta">' + quien + '</div>' +
      (v.archivo ? '<div class="aud-datos">' + esc(v.archivo.nombre) + ' · sha256 ' + esc(v.archivo.sha256.slice(0, 16)) + '…</div>' : '') + '</td>' +
      '<td>' + (v.vigente_desde ? 'desde ' + fechaCorta(v.vigente_desde) : '') + (v.revisar_antes ? '<div class="cli-falta">revisar antes del ' + fechaCorta(v.revisar_antes) + '</div>' : '') + '</td>' +
      '<td>' + acciones + '</td></tr>';
  }).join('');

  // Distribución de la vigente: quién leyó y quién falta.
  const dist = vig ? d.distribucion.filter((x) => x.version_id === vig.version_id) : [];
  const distHtml = vig
    ? (dist.length
        ? '<ul class="rec-alertas">' + dist.map((x) => '<li>' + esc(x.nombre) + ' ' +
            (x.leida_utc ? sello(['sello--ok', 'leído ' + diaArt(x.leida_utc)]) + (x.registrada_por ? ' <span class="cli-falta">registró ' + esc(x.registrada_por) + '</span>' : '')
                         : sello(['sello--aviso', 'falta leer']) + ' <button class="app-btn rec-mini" type="button" data-sga="entregado" data-version="' + vig.version_id + '" data-usuario="' + x.usuario_id + '">Registrar entrega en mano</button>') +
            '</li>').join('') + '</ul>'
        : '<p class="app-nota">La v' + vig.version + ' no se distribuyó a nadie. Elegí a quién abajo.</p>')
    : '';
  const marcados = new Set(d.destinatarios.map((x) => x.usuario_id));
  const lista = d.activo
    ? '<fieldset class="plan-activos"><legend>Lista de distribución</legend>' +
      docDatos.usuarios.map((u) => '<label><input type="checkbox" name="sga-dest" value="' + u.id + '"' + (marcados.has(u.id) ? ' checked' : '') + ' /> ' +
        esc(u.nombre) + ' <span class="cli-falta">' + esc(u.rol) + '</span></label>').join('') +
      '</fieldset><div class="cli-acciones"><button class="app-btn rec-mini" type="button" data-sga="destinatarios" data-doc="' + d.id + '">Guardar la lista</button></div>'
    : '';

  const cabeza = [];
  if (d.activo && !enCurso) {
    cabeza.push('<div class="filtro-fecha"><div class="app-campo"><label for="sga-cambios">Qué cambia en la versión nueva</label><input id="sga-cambios" maxlength="1000" /></div>' +
      '<button class="app-btn rec-mini" type="button" data-sga="nueva-version" data-doc="' + d.id + '">Abrir versión nueva</button></div>');
  }
  if (d.activo && vig && adm) {
    cabeza.push('<button class="app-btn rec-mini" type="button" data-sga="confirmar" data-doc="' + d.id + '">Revisada sin cambios: confirmar vigencia</button>');
  }
  if (d.activo && adm) {
    cabeza.push('<button class="app-btn rec-mini" type="button" data-sga="pedir-motivo" data-que="retirar" data-doc="' + d.id + '">Retirar el documento</button>');
  }

  panel('<div class="tar-cabeza"><p class="app-titulo">' + esc(d.codigo) + ' · ' + esc(d.titulo) + '</p>' +
    '<button class="app-btn rec-mini" type="button" data-sga="cerrar">Cerrar</button></div>' +
    '<p class="app-nota">' + esc(d.tipo_texto) + (d.responsable ? ' · responsable ' + esc(d.responsable) : '') + ' · se revisa cada ' + d.revision_meses + ' meses' +
      (d.activo ? '' : ' · <b>retirado</b>: ' + esc(d.retirado_motivo)) + '</p>' +
    '<p class="trabajo-error" id="sga-error" role="alert" hidden></p>' +
    '<div id="sga-motivo"></div>' +
    (cabeza.length ? '<div class="cli-acciones">' + cabeza.join('') + '</div>' : '') +
    '<p class="app-titulo sga-sub">Versiones</p><div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Versión</th><th>Estado</th>' +
    '<th>Qué cambió</th><th>Vigencia</th><th></th></tr></thead><tbody>' + versiones + '</tbody></table></div>' +
    (vig ? '<p class="app-titulo sga-sub">Toma de conocimiento de la v' + vig.version + '</p>' + distHtml : '') + lista);
  if (!desplazar) return;
  $('amb-panel').querySelector('.app-titulo')?.setAttribute('tabindex', '-1');
  $('amb-panel').querySelector('.app-titulo')?.focus({ preventScroll: true });
}

async function abrirArchivo(versionId) {
  const ventana = window.open('', '_blank');
  try {
    const blob = await api.documento('/sga/version/' + versionId + '/archivo');
    const url = URL.createObjectURL(blob);
    if (ventana) ventana.location.href = url; else location.href = url;
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  } catch (e) {
    ventana?.close();
    mostrarError(e);
  }
}

const MOTIVO = {
  descartar: ['Por qué se descarta este borrador', 'Descartar'],
  devolver: ['Qué hay que corregir', 'Devolver'],
  retirar: ['Por qué se retira el documento', 'Retirar'],
};

async function accion(b) {
  const a = b.dataset.sga;
  if (a === 'cerrar') { abierto = null; panel(''); return; }
  if (a === 'amb-nueva') { formDescarga(b.dataset.jornada); return; }
  if (a === 'amb-planta') { formPlanta(b.dataset.id); return; }
  if (a === 'amb-registro') { await abrirRegistro(); return; }
  if (a === 'amb-ver') {
    dispDesde = $('amb-desde').value || dispDesde;
    dispHasta = $('amb-hasta').value || dispHasta;
    await cargarDisposicion();
    return;
  }
  if (a === 'amb-pedir-anular') {
    const x = dispDatos.descargas.find((y) => y.id === Number(b.dataset.id));
    panel('<p class="app-titulo">Anular la descarga ' + esc(x?.manifiesto ?? '') + '</p>' +
      '<p class="app-nota">No se borra: queda anulada con el motivo, y el manifiesto se libera para cargarlo bien.</p>' +
      '<form class="cli-form"><div class="app-campo"><label for="amb-motivo">Motivo</label><input id="amb-motivo" maxlength="255" /></div></form>' +
      '<p class="trabajo-error" id="sga-error" role="alert" hidden></p>' + botones('data-sga="amb-anular" data-id="' + b.dataset.id + '"', 'Anular'));
    $('amb-motivo').focus({ preventScroll: true });
    return;
  }
  if (a === 'nuevo') { formNuevo(); return; }
  if (a === 'ver') { await abrirDetalle(Number(b.dataset.doc)); return; }
  if (a === 'abrir-archivo') { await abrirArchivo(b.dataset.version); return; }
  if (a === 'pedir-motivo') {
    const [etiqueta, texto] = MOTIVO[b.dataset.que];
    const dato = b.dataset.version ? 'data-version="' + b.dataset.version + '"' : 'data-doc="' + b.dataset.doc + '"';
    $('sga-motivo').innerHTML = '<div class="filtro-fecha"><div class="app-campo"><label for="sga-motivo-txt">' + etiqueta + '</label>' +
      '<input id="sga-motivo-txt" maxlength="255" /></div><button class="app-btn rec-mini app-btn--peligro" type="button" data-sga="' + b.dataset.que + '" ' + dato + '>' +
      texto + '</button></div>';
    $('sga-motivo-txt').focus();
    return;
  }

  b.disabled = true;
  const v = b.dataset.version;
  try {
    if (a === 'amb-guardar') {
      await api.pedir('/ambiental/descarga', { metodo: 'POST', cuerpo: {
        fecha: $('amb-fecha').value, planta_id: Number($('amb-planta').value) || 0,
        vehiculo_id: Number($('amb-vehiculo').value) || undefined, litros: Number($('amb-litros').value) || 0,
        manifiesto: $('amb-manifiesto').value, observaciones: $('amb-obs').value.trim() || undefined,
        jornadas: [...document.querySelectorAll('input[name="amb-jornada"]:checked')].map((x) => Number(x.value)) } });
      panel('');
      await cargarDisposicion();
      return;
    }
    if (a === 'amb-guardar-planta') {
      const cuerpo = { nombre: $('pl-nombre').value.trim(), operador: $('pl-operador').value.trim() || undefined,
        habilitacion: $('pl-hab').value.trim(), habilitacion_vence: $('pl-vence').value || undefined,
        direccion: $('pl-dir').value.trim() || undefined };
      if (b.dataset.id) { cuerpo.id = Number(b.dataset.id); cuerpo.activa = $('pl-activa').value === '1'; }
      await api.pedir('/ambiental/planta', { metodo: 'POST', cuerpo });
      panel('');
      await cargarDisposicion();
      return;
    }
    if (a === 'amb-anular') {
      await api.pedir('/ambiental/descarga/anular', { metodo: 'POST', cuerpo: { id: Number(b.dataset.id), motivo: $('amb-motivo').value.trim() } });
      panel('');
      await cargarDisposicion();
      return;
    }
    if (a === 'crear') {
      const r = await api.pedir('/sga/documento', { metodo: 'POST', cuerpo: {
        codigo: $('sga-codigo').value, titulo: $('sga-titulo').value.trim(), tipo: $('sga-tipo').value,
        proceso: $('sga-proceso').value.trim() || undefined, revision_meses: Number($('sga-meses').value) || 12 } });
      await cargarDocumentos();
      await abrirDetalle(r.id);
      return;
    }
    if (a === 'leido') {
      await api.pedir('/sga/version/' + v + '/conocimiento', { metodo: 'POST', cuerpo: {} });
    } else if (a === 'entregado') {
      await api.pedir('/sga/version/' + v + '/conocimiento', { metodo: 'POST', cuerpo: { usuario_id: Number(b.dataset.usuario) } });
    } else if (a === 'subir') {
      const archivo = $('sga-pdf-' + v).files[0];
      if (!archivo) { b.disabled = false; mostrarError({ message: 'Elegí el PDF primero.' }); return; }
      await api.pedir('/sga/version/' + v + '/archivo', { metodo: 'POST', cuerpo: archivo, timeout: 120000,
        headers: { 'X-Camca-Nombre': encodeURIComponent(archivo.name) } });
    } else if (a === 'enviar' || a === 'aprobar') {
      await api.pedir('/sga/version/' + v + '/' + a, { metodo: 'POST', cuerpo: {} });
    } else if (a === 'descartar' || a === 'devolver') {
      await api.pedir('/sga/version/' + v + '/' + a, { metodo: 'POST', cuerpo: { motivo: $('sga-motivo-txt').value.trim() } });
    } else if (a === 'retirar') {
      await api.pedir('/sga/documento/' + b.dataset.doc + '/retirar', { metodo: 'POST', cuerpo: { motivo: $('sga-motivo-txt').value.trim() } });
    } else if (a === 'confirmar') {
      await api.pedir('/sga/documento/' + b.dataset.doc + '/confirmar', { metodo: 'POST', cuerpo: {} });
    } else if (a === 'nueva-version') {
      await api.pedir('/sga/documento/' + b.dataset.doc + '/version', { metodo: 'POST', cuerpo: { cambios: $('sga-cambios').value.trim() } });
    } else if (a === 'destinatarios') {
      const usuarios = [...document.querySelectorAll('input[name="sga-dest"]:checked')].map((x) => Number(x.value));
      await api.pedir('/sga/documento/' + b.dataset.doc + '/destinatarios', { metodo: 'POST', cuerpo: { usuarios } });
    }
    await cargarDocumentos();
  } catch (e) {
    b.disabled = false;
    mostrarError(e, a === 'leido' ? 'sga-error-pend' : 'sga-error');
  }
}
