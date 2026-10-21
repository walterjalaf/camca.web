// ============================================================
// Campañas (Fase 5, FJ.13).
//
// Lo que la oficina miraba en el PDF de Juli y en su planilla, en un solo
// lugar: cada día de campaña con sus turnos, cada baño con sus dos fotos, el
// odómetro contra el GPS y el combustible; los números que el chofer anotó y
// el inventario no reconoció, para vincularlos a su equipo; el consumo de
// cada camioneta en el mes, y la certificación mensual del cliente (FJ.12).
// ============================================================

import * as api from './api.js';

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const opcion = (v, t, sel) => '<option value="' + esc(v) + '"' + (String(sel) === String(v) ? ' selected' : '') + '>' + esc(t) + '</option>';
const hora = (utc) => utc ? new Date(Date.parse(utc.replace(' ', 'T') + 'Z')).toLocaleTimeString('es-AR', {
  hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'America/Argentina/San_Juan' }) : '—';
const ddmm = (f) => f ? f.slice(8, 10) + '/' + f.slice(5, 7) : '';
const hoyArt = () => new Date(Date.now() - 3 * 3600e3).toISOString().slice(0, 10);
const mesAnterior = () => {
  const d = new Date(Date.now() - 3 * 3600e3);
  d.setUTCDate(1);
  d.setUTCMonth(d.getUTCMonth() - 1);
  return d.toISOString().slice(0, 7);
};
const num = (n, dec = 0) => n === null || n === undefined ? '—'
  : Number(n).toLocaleString('es-AR', { minimumFractionDigits: dec, maximumFractionDigits: dec });
const TURNOS = { manana: 'Mañana', tarde: 'Tarde', noche: 'Noche' };

let ctx = { marcarConexion: () => {}, error: () => {} };
let dia = null;
let fuera = null;
let certificaciones = [];
let fotosAbiertas = [];   // las URL de las fotos a la vista, para soltarlas al repintar
let generacion = 0;      // sube al repintar: las descargas de antes se dejan de lado

export function iniciar(opciones) {
  ctx = { ...ctx, ...opciones };
  for (const id of ['campanas', 'cmp-panel']) {
    $(id).addEventListener('click', (ev) => {
      const b = ev.target.closest('button[data-cmp]');
      if (b) accion(b);
    });
  }
  $('campanas').addEventListener('change', (ev) => {
    if (ev.target.id === 'cmp-fecha') cargarDia();
    if (ev.target.id === 'cmp-mes') cargarConsumo();
  });
}

export async function cargar() {
  $('campanas').innerHTML =
    '<div class="app-tarjeta tarjeta-filtro"><div class="tar-cabeza"><p class="app-titulo">Día de campaña</p>' +
      '<div class="filtro-fecha"><div class="app-campo"><label for="cmp-fecha">Día</label><input id="cmp-fecha" type="date" value="' + hoyArt() + '" /></div>' +
      '<button class="app-btn" type="button" data-cmp="hoy">Hoy</button></div></div>' +
      '<p class="trabajo-error" id="cmp-dia-error" role="alert" hidden></p>' +
      '<div id="cmp-dia"><p class="app-nota">Cargando…</p></div></div>' +
    '<div class="app-tarjeta tarjeta-filtro"><p class="app-titulo">Números fuera del inventario</p>' +
      '<p class="app-nota">El chofer anota el número pintado en el baño. Si el inventario no lo reconoce, el servicio queda registrado igual y acá se dice a qué equipo corresponde.</p>' +
      '<p class="app-nota" id="cmp-fuera-estado" role="status" aria-live="polite"></p>' +
      '<div id="cmp-fuera"><p class="app-nota">Cargando…</p></div></div>' +
    '<div class="app-tarjeta tarjeta-filtro"><div class="tar-cabeza"><p class="app-titulo">Consumo de combustible</p>' +
      '<div class="app-campo"><label for="cmp-mes">Mes</label><input id="cmp-mes" type="month" value="' + hoyArt().slice(0, 7) + '" /></div></div>' +
      '<div id="cmp-consumo"><p class="app-nota">Cargando…</p></div></div>' +
    '<div class="app-tarjeta tarjeta-filtro"><p class="app-titulo">Certificación mensual</p>' +
      '<p class="app-nota">Reemplaza la hoja «Certificación» del REG 28: el resumen por punto, el detalle con remito y disposición final, lo que falta y las firmas. Se emite congelada y numerada; para corregirla se anula y se emite otra.</p>' +
      '<div id="cmp-cert"><p class="app-nota">Cargando…</p></div></div>';
  await Promise.all([cargarDia(), cargarFuera(), cargarConsumo(), cargarCertificaciones()]);
}

// ------------------------------------------------------------------
// El día
// ------------------------------------------------------------------
async function cargarDia() {
  // Las galerías abiertas siguen abiertas al repintar (después de vincular un número, por ejemplo).
  const abiertas = [...document.querySelectorAll('#cmp-dia button[data-cmp="fotos"][aria-expanded="true"]')].map((b) => b.dataset.jornada);
  try {
    dia = await api.pedir('/campanas/dia?fecha=' + encodeURIComponent($('cmp-fecha').value || hoyArt()));
    ctx.marcarConexion(true, 'conectado');
    soltarFotos();
    pintarDia();
    for (const id of abiertas) {
      const b = document.querySelector('#cmp-dia button[data-cmp="fotos"][data-jornada="' + id + '"]');
      if (b) verFotos(b);
    }
    if (!$('cmp-cert-cliente')) pintarCertificaciones();
  } catch (e) {
    ctx.error('cmp-dia', e);
  }
}

function pintarDia() {
  if (!dia.jornadas.length) {
    $('cmp-dia').innerHTML = '<p class="app-nota">No hay jornadas de campaña el ' + esc(ddmm(dia.fecha)) + '.</p>';
    return;
  }
  $('cmp-dia').innerHTML = dia.jornadas.map(jornadaHtml).join('');
}

function jornadaHtml(j) {
  const o = j.odometro;
  let odo = '<span class="cli-falta">Sin camioneta asignada.</span>';
  if (o) {
    const partes = [
      o.inicio ? 'salida ' + num(o.inicio.km) + ' km' : 'sin salida',
      o.fin ? 'llegada ' + num(o.fin.km) + ' km' : 'sin llegada',
    ];
    if (o.declarados !== null) partes.push('<b>' + num(o.declarados) + ' km declarados</b>');
    partes.push(o.gps === null ? 'sin GPS ese día' : 'GPS ' + num(o.gps, 1) + ' km');
    odo = partes.join(' · ') + (o.difiere ? ' <span class="sello sello--aviso">no coincide con el GPS</span>' : '');
    for (const l of [o.inicio, o.fin]) {
      if (l?.estado === 'observada') odo += '<div class="trabajo-error">Lectura observada: ' + esc(l.observacion ?? '') + '</div>';
    }
  }
  // Lo tardío (FC.3) se muestra pero no se cuenta hasta que la oficina decida.
  const banios = (t) => j.servicios.filter((s) => s.turno_uuid === t && s.tipo === 'limpieza' && !s.tardio).length;
  const desag = (t) => j.servicios.filter((s) => s.turno_uuid === t && s.tipo === 'desagote' && !s.tardio).length;
  const turnos = j.turnos.length
    ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Turno</th><th>Chofer</th><th>Horario</th><th class="num">Baños</th><th class="num">Desagotes</th><th></th></tr></thead><tbody>' +
      j.turnos.map((t) => '<tr><td><b>' + esc(TURNOS[t.turno] ?? t.turno) + '</b>' + (t.ultimo_del_dia ? ' <span class="sello sello--gris">último</span>' : '') + '</td>' +
        '<td>' + esc(t.chofer) + '</td><td>' + hora(t.inicio_utc) + ' a ' + (t.fin_utc ? hora(t.fin_utc) : '<span class="sello sello--aviso">abierto</span>') +
          (t.origen === 'juli' ? ' <span class="sello sello--gris" title="Importado de la app anterior: el fin es el del último punto">app anterior</span>' : '') + '</td>' +
        '<td class="num">' + banios(t.uuid) + '</td><td class="num">' + desag(t.uuid) + '</td>' +
        '<td><button class="app-btn rec-mini" type="button" data-cmp="abrir" data-ruta="/turno/' + esc(t.uuid) + '/informe">Informe PDF</button></td></tr>').join('') +
      '</tbody></table></div>'
    : '<p class="app-nota">Todavía no se abrió ningún turno.</p>';
  const comb = j.combustible.length
    ? j.combustible.map((c) => num(c.litros, c.litros % 1 ? 1 : 0) + ' L' + (c.lugar ? ' (' + esc(c.lugar) + ')' : '') + ' a las ' + hora(c.cargado_utc)).join(' · ')
    : 'no se cargó';
  const servicios = j.servicios.length
    ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Hora</th><th>Punto</th><th>Servicio</th><th>Fotos</th></tr></thead><tbody>' +
      j.servicios.map((s) => '<tr><td>' + hora(s.hora_utc) + '</td><td>' + esc(s.punto) + '</td><td>' +
        (s.tipo === 'desagote' ? 'Desagote · ' + num(s.litros) + ' L'
          : 'Baño <b>' + esc(s.numero) + '</b>' + (s.equipo && s.equipo !== s.numero ? ' <span class="cli-falta">(' + esc(s.equipo) + ')</span>' : '') +
            (s.fuera_inventario ? ' <span class="sello sello--aviso">fuera del inventario</span>' : '')) +
          (s.tardio ? ' <span class="sello sello--aviso" title="La parada ya estaba verificada cuando llegó: no cuenta hasta que la oficina lo incorpore o lo descarte">llegó después de verificar</span>' : '') + '</td>' +
        '<td>' + (s.tipo === 'desagote' ? '<span class="cli-falta">—</span>'
          : (s.fotos.filter((f) => f.completa).length + ' de ' + s.fotos_esperadas)) + '</td></tr>').join('') +
      '</tbody></table></div>' +
      '<div class="cli-acciones"><button class="app-btn" type="button" data-cmp="fotos" data-jornada="' + j.id + '" aria-expanded="false" aria-controls="cmp-gal-' + j.id + '">Ver las fotos</button></div>' +
      '<div class="cmp-galeria" id="cmp-gal-' + j.id + '" hidden></div>'
    : '<p class="app-nota">Todavía no hay servicios cargados.</p>';
  return '<article class="cmp-jornada" data-jornada="' + j.id + '">' +
    '<p class="cmp-jornada-titulo"><b>' + esc(j.campana) + '</b>' + (j.cliente ? ' · ' + esc(j.cliente) : '') +
      ' <span class="cli-falta">' + esc([j.patente, j.chofer].filter(Boolean).join(' · ')) + '</span></p>' +
    '<p class="app-nota">Odómetro: ' + odo + '</p>' +
    '<p class="app-nota">Combustible: ' + comb + '</p>' +
    turnos + servicios + '</article>';
}

// Las fotos se piden recién cuando alguien las quiere ver: un día de campaña
// son decenas, y cada una pasa por la sesión (viven fuera de public_html).
async function verFotos(boton) {
  const id = Number(boton.dataset.jornada);
  const gal = $('cmp-gal-' + id);
  const abierta = boton.getAttribute('aria-expanded') === 'true';
  boton.setAttribute('aria-expanded', String(!abierta));
  boton.textContent = abierta ? 'Ver las fotos' : 'Ocultar las fotos';
  gal.hidden = abierta;
  if (abierta || gal.dataset.cargada) return;
  gal.dataset.cargada = '1';
  const j = dia.jornadas.find((x) => x.id === id);
  const banios = j.servicios.filter((s) => s.tipo === 'limpieza');
  gal.innerHTML = banios.map((s) => '<div class="cmp-banio"><p class="cmp-banio-titulo"><b>Baño ' + esc(s.numero) + '</b> · ' + hora(s.hora_utc) + ' · ' + esc(s.punto) + '</p>' +
    '<div class="cmp-fotos">' + ['exterior', 'interior'].map((cat) => {
      const f = s.fotos.find((x) => x.categoria === cat && x.completa);
      const pie = cat === 'exterior' ? 'Por fuera' : 'Por dentro';
      return '<figure class="cmp-foto">' + (f
        ? '<img alt="Baño ' + esc(s.numero) + ', ' + pie.toLowerCase() + '" data-evidencia="' + esc(f.uuid) + '" />'
        : '<div class="cmp-foto-falta">' + (s.fotos.some((x) => x.categoria === cat) ? 'Subiendo…' : 'Pendiente') + '</div>') +
        '<figcaption>' + pie + '</figcaption></figure>';
    }).join('') + '</div></div>').join('') || '<p class="app-nota">No hay baños con fotos en esta jornada.</p>';
  // De a cuatro: una por vez tarda con decenas de fotos, y todas juntas
  // cargan de más al hosting compartido.
  const pendientes = [...gal.querySelectorAll('img[data-evidencia]')];
  const gen = generacion;
  const bajar = async () => {
    // Si el día se repintó, estas fotos ya no están en la pantalla: se deja
    // de bajarlas (revisión de la Fase 5).
    for (let img = pendientes.shift(); img && gen === generacion; img = pendientes.shift()) {
      try {
        const blob = await api.documento('/evidencia/' + img.dataset.evidencia);
        if (gen !== generacion) return;
        const url = URL.createObjectURL(blob);
        fotosAbiertas.push(url);
        img.src = url;
      } catch {
        img.replaceWith(Object.assign(document.createElement('div'), { className: 'cmp-foto-falta', textContent: 'No se pudo abrir' }));
      }
    }
  };
  await Promise.all([bajar(), bajar(), bajar(), bajar()]);
}

function soltarFotos() {
  generacion++;
  for (const u of fotosAbiertas) URL.revokeObjectURL(u);
  fotosAbiertas = [];
}

// ------------------------------------------------------------------
// Números fuera del inventario
// ------------------------------------------------------------------
async function cargarFuera() {
  try {
    fuera = await api.pedir('/campanas/fuera-inventario');
    pintarFuera();
  } catch (e) {
    ctx.error('cmp-fuera', e);
  }
}

function pintarFuera() {
  if (!fuera.pendientes.length) {
    $('cmp-fuera').innerHTML = '<p class="app-nota">No hay números pendientes: todos los baños anotados están en el inventario.</p>';
    return;
  }
  const todos = fuera.banios.map((b) => opcion(b.id, b.identificador, '')).join('');
  $('cmp-fuera').innerHTML = '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Fecha</th><th>Punto</th><th>Anotado</th><th>Chofer</th><th>Equipo del inventario</th><th></th></tr></thead><tbody>' +
    fuera.pendientes.map((p) => {
      const solo = p.candidatos.length === 1 ? p.candidatos[0].id : '';
      return '<tr data-servicio="' + esc(p.uuid) + '"><td>' + esc(ddmm(p.fecha)) + '</td><td>' + esc(p.punto) + '</td><td><b>' + esc(p.numero) + '</b></td>' +
        '<td>' + esc(p.chofer ?? '') + '</td>' +
        '<td><label class="visually-hidden" for="cmp-eq-' + esc(p.uuid) + '">Equipo para el baño ' + esc(p.numero) + '</label>' +
        '<select id="cmp-eq-' + esc(p.uuid) + '"><option value="">Elegí el baño…</option>' +
        (p.candidatos.length ? '<optgroup label="Con el mismo número">' + p.candidatos.map((c) => opcion(c.id, c.identificador, solo)).join('') + '</optgroup>' : '') +
        '<optgroup label="Todo el inventario">' + todos + '</optgroup></select></td>' +
        '<td><button class="app-btn rec-mini" type="button" data-cmp="conciliar" data-uuid="' + esc(p.uuid) + '" data-numero="' + esc(p.numero) + '">Vincular</button></td></tr>';
    }).join('') + '</tbody></table></div><p class="trabajo-error" id="cmp-fuera-error" role="alert" hidden></p>';
}

async function conciliar(b) {
  const sel = $('cmp-eq-' + b.dataset.uuid);
  const err = $('cmp-fuera-error');
  err.hidden = true;
  if (!sel.value) {
    err.textContent = 'Elegí a qué baño del inventario corresponde el ' + b.dataset.numero + '.';
    err.hidden = false;
    sel.focus();
    return;
  }
  b.disabled = true;
  try {
    const r = await api.pedir('/campanas/conciliar', { metodo: 'POST', cuerpo: { servicio_uuid: b.dataset.uuid, activo_id: Number(sel.value) } });
    $('cmp-fuera-estado').textContent = 'El baño anotado como ' + b.dataset.numero + ' quedó vinculado a ' + r.identificador + '.';
    fuera.pendientes = fuera.pendientes.filter((p) => p.uuid !== b.dataset.uuid);
    pintarFuera();
    cargarDia();
  } catch (e) {
    b.disabled = false;
    err.textContent = e.message || 'No se pudo vincular.';
    err.hidden = false;
  }
}

// ------------------------------------------------------------------
// Consumo
// ------------------------------------------------------------------
async function cargarConsumo() {
  try {
    const d = await api.pedir('/campanas/consumo?periodo=' + encodeURIComponent($('cmp-mes').value || hoyArt().slice(0, 7)));
    $('cmp-consumo').innerHTML = d.vehiculos.length
      ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Camioneta</th><th class="num">Cargas</th><th class="num">Litros</th>' +
        '<th class="num">Km declarados</th><th class="num">L/100 km</th><th class="num">Km GPS</th><th class="num">L/100 km (GPS)</th></tr></thead><tbody>' +
        d.vehiculos.map((v) => '<tr><td><b>' + esc(v.patente) + '</b></td><td class="num">' + v.cargas + '</td><td class="num">' + num(v.litros, 1) + '</td>' +
          '<td class="num">' + num(v.km_declarados) + ' <span class="cli-falta">(' + v.dias + (v.dias === 1 ? ' día' : ' días') + ')</span></td>' +
          '<td class="num"><b>' + num(v.l100_declarados, 1) + '</b></td><td class="num">' + (v.dias_gps ? num(v.km_gps, 1) : '—') + '</td>' +
          '<td class="num">' + num(v.l100_gps, 1) + '</td></tr>').join('') + '</tbody></table></div>' +
        '<p class="app-nota">Los km de un día cuentan con la salida y la llegada del tablero, sin observar. Los litros cada 100 km usan las cargas de esos mismos días, y el GPS se mide en esos días.</p>'
      : '<p class="app-nota">Sin cargas ni lecturas del odómetro en ' + esc(d.mes) + '.</p>';
  } catch (e) {
    ctx.error('cmp-consumo', e);
  }
}

// ------------------------------------------------------------------
// Certificación mensual (FJ.12)
// ------------------------------------------------------------------
async function cargarCertificaciones() {
  try {
    certificaciones = (await api.pedir('/certificaciones-mensuales')).certificaciones;
    if (dia) pintarCertificaciones();
  } catch (e) {
    ctx.error('cmp-cert', e);
  }
}

function pintarCertificaciones() {
  const cliente = $('cmp-cert-cliente')?.value ?? '';
  const mes = $('cmp-cert-mes')?.value || mesAnterior();
  const estado = { emitida: '<span class="sello sello--ok">emitida</span>', anulada: '<span class="sello sello--gris">anulada</span>' };
  $('cmp-cert').innerHTML =
    '<form class="cli-form"><div class="app-campo"><label for="cmp-cert-cliente">Cliente</label><select id="cmp-cert-cliente">' +
      (dia?.clientes ?? []).map((c) => opcion(c.id, c.nombre, cliente)).join('') + '</select></div>' +
    '<div class="app-campo"><label for="cmp-cert-mes">Mes</label><input id="cmp-cert-mes" type="month" value="' + esc(mes) + '" /></div></form>' +
    '<p class="trabajo-error" id="cmp-cert-error" role="alert" hidden></p><p class="app-nota" id="cmp-cert-estado" role="status" aria-live="polite"></p>' +
    '<div class="cli-acciones"><button class="app-btn" type="button" data-cmp="cert-previa">Vista previa</button>' +
      '<button class="app-btn app-btn--principal" type="button" data-cmp="cert-emitir">Emitir la certificación</button></div>' +
    (certificaciones.length
      ? '<div class="tabla-envoltorio"><table class="tabla"><thead><tr><th>Número</th><th>Cliente</th><th>Mes</th><th class="num">Limpiezas</th><th class="num">Desagotes</th><th>Estado</th><th></th></tr></thead><tbody>' +
        certificaciones.map((c) => '<tr data-cert="' + c.id + '"><td><b>' + esc(c.numero) + '</b></td><td>' + esc(c.cliente) + '</td><td>' + esc(c.mes) + '</td>' +
          '<td class="num">' + c.limpiezas + '</td><td class="num">' + c.desagotes + '</td><td>' + (estado[c.estado] ?? esc(c.estado)) +
          // FC.2: una que cambió en la base después de emitida no se muestra.
          (c.alterada ? ' <span class="sello sello--mal" title="Su contenido no coincide con lo emitido: avisar a CIAF">alterada</span>' : '') + '</td>' +
          '<td><div class="cli-acciones">' + (c.alterada ? '' :
            '<button class="app-btn rec-mini" type="button" data-cmp="abrir" data-ruta="/certificacion-mensual/' + c.id + '?formato=pdf">PDF</button>' +
            '<button class="app-btn rec-mini" type="button" data-cmp="abrir" data-ruta="/certificacion-mensual/' + c.id + '?formato=html">Ver</button>') +
          (c.estado === 'emitida' ? '<button class="app-btn rec-mini app-btn--peligro" type="button" data-cmp="pedir-anular" data-id="' + c.id + '" data-numero="' + esc(c.numero) + '">Anular</button>' : '') +
          '</div></td></tr>').join('') + '</tbody></table></div>'
      : '<p class="app-nota">Todavía no se emitió ninguna.</p>');
}

function errorCert(texto) {
  $('cmp-cert-error').textContent = texto;
  $('cmp-cert-error').hidden = !texto;
}

// Emitir no es un clic (FC.2): gasta un número y deja un papel congelado. Se
// muestra en la pantalla lo que se va a emitir y se confirma eso; si el mes
// cambia entre que se mira y se confirma, el servidor no emite (409).
async function pedirEmitir(b, aviso = '') {
  errorCert('');
  const clienteId = $('cmp-cert-cliente').value;
  const periodo = $('cmp-cert-mes').value;
  b.disabled = true;
  try {
    const r = await api.pedir('/certificacion-mensual/previa?cliente_id=' + encodeURIComponent(clienteId) + '&periodo=' + encodeURIComponent(periodo));
    const d = r.previa;
    const t = d.totales;
    const nombre = $('cmp-cert-cliente').selectedOptions[0]?.textContent ?? '';
    const enCurso = periodo >= hoyArt().slice(0, 7);
    const cuantos = (n, uno, varios) => num(n) + ' ' + (n === 1 ? uno : varios);
    const resumen = '<ul class="alertas"><li>Puntos con servicio: ' + num(d.puntos.filter((p) => p.total > 0).length) + ' de ' + num(d.puntos.length) + '</li>' +
      '<li>' + cuantos(t.limpiezas, 'limpieza', 'limpiezas') + ' (' + cuantos(t.banios, 'baño', 'baños') + ') y ' +
        cuantos(t.desagotes, 'desagote', 'desagotes') + ' (' + num(t.litros) + ' L)</li>' +
      (t.no_realizados ? '<li>' + cuantos(t.no_realizados, 'no realizado', 'no realizados') + ': figuran en el detalle y no se cuentan</li>' : '') + '</ul>';
    panel('<p class="app-titulo">Emitir la certificación de ' + esc(nombre) + ' · ' + esc(d.mes) + '</p>' +
      (aviso ? '<p class="trabajo-error" role="alert">' + esc(aviso) + '</p>' : '') +
      (r.emitida
        ? '<p class="app-nota">Ese mes ya tiene la <b>' + esc(r.emitida.numero) + '</b>. Para rehacerla, primero se anula.</p>' +
          '<div class="cli-acciones"><button class="app-btn" type="button" data-cmp="cerrar">Cerrar</button></div>'
        : resumen +
          (enCurso ? '<div class="aviso"><div><b>El mes todavía no terminó.</b> Lo que se haga hasta fin de mes no va a estar en esta certificación.</div></div>' : '') +
          (d.observaciones.length
            ? '<p class="app-nota">Sale con ' + num(d.observaciones.length) + (d.observaciones.length === 1 ? ' observación' : ' observaciones') + ':</p>' +
              '<ol class="aud-problemas">' + d.observaciones.map((o) => '<li>' + esc(o) + '</li>').join('') + '</ol>'
            : '<p class="app-nota">Sin observaciones: cada servicio tiene su remito y su disposición final.</p>') +
          '<p class="app-nota">Al confirmar toma número y queda congelada: para corregirla habrá que anularla y emitir otra.</p>' +
          '<p class="trabajo-error" id="cmp-emitir-error" role="alert" hidden></p>' +
          '<div class="cli-acciones"><button class="app-btn app-btn--principal" type="button" data-cmp="cert-confirmar" data-sha="' + esc(r.sha) +
            '" data-cliente="' + esc(clienteId) + '" data-periodo="' + esc(periodo) + '">Confirmar y emitir</button>' +
          '<button class="app-btn" type="button" data-cmp="cerrar">Cancelar</button></div>'));
  } catch (e) {
    errorCert(e.message || 'No se pudo armar el mes.');
  } finally {
    b.disabled = false;
  }
}

async function emitir(b) {
  const err = $('cmp-emitir-error');
  err.hidden = true;
  b.disabled = true;
  try {
    const r = await api.pedir('/certificacion-mensual', { metodo: 'POST',
      cuerpo: { cliente_id: Number(b.dataset.cliente), periodo: b.dataset.periodo, confirmacion: b.dataset.sha } });
    panel('');
    certificaciones = (await api.pedir('/certificaciones-mensuales')).certificaciones;
    pintarCertificaciones();
    $('cmp-cert-estado').textContent = 'Emitida la ' + r.numero + ': ' + r.datos.totales.limpiezas + ' limpiezas y ' + r.datos.totales.desagotes + ' desagotes.';
  } catch (e) {
    if (e?.codigo === 'PREVIA_DESACTUALIZADA') {
      // Se vuelve a armar con lo de ahora y se dice por qué.
      await pedirEmitir(b, 'El mes cambió desde que lo miraste: revisá el resumen de nuevo antes de confirmar.');
      return;
    }
    b.disabled = false;
    err.textContent = e.message || 'No se pudo emitir.';
    err.hidden = false;
  }
}

function panel(html) {
  $('cmp-panel').innerHTML = html ? '<div class="app-tarjeta tarjeta-filtro">' + html + '</div>' : '';
  if (html) {
    $('cmp-panel').scrollIntoView({ block: 'start' });
    $('cmp-panel').querySelector('input, button.app-btn--peligro')?.focus({ preventScroll: true });
  }
}

// Anular no es un clic: se confirma en la pantalla, con el motivo, nunca con
// un diálogo del sistema.
function pedirAnular(b) {
  panel('<p class="app-titulo">Anular la ' + esc(b.dataset.numero) + '</p>' +
    '<p class="app-nota">El número no se vuelve a usar y el mes queda libre para emitir otra.</p>' +
    '<form class="cli-form"><div class="app-campo"><label for="cmp-motivo">Motivo</label><input id="cmp-motivo" maxlength="255" /></div></form>' +
    '<p class="trabajo-error" id="cmp-anular-error" role="alert" hidden></p>' +
    '<div class="cli-acciones"><button class="app-btn app-btn--peligro" type="button" data-cmp="anular" data-id="' + esc(b.dataset.id) + '">Anular</button>' +
    '<button class="app-btn" type="button" data-cmp="cerrar">Cancelar</button></div>');
}

async function anular(b) {
  const err = $('cmp-anular-error');
  err.hidden = true;
  const motivo = $('cmp-motivo').value.trim();
  if (motivo.length < 3) {
    err.textContent = 'Escribí por qué se anula.';
    err.hidden = false;
    $('cmp-motivo').focus();
    return;
  }
  b.disabled = true;
  try {
    await api.pedir('/certificacion-mensual?accion=anular', { metodo: 'POST', cuerpo: { certificacion_id: Number(b.dataset.id), motivo } });
    panel('');
    certificaciones = (await api.pedir('/certificaciones-mensuales')).certificaciones;
    pintarCertificaciones();
    $('cmp-cert-estado').textContent = 'Anulada.';
  } catch (e) {
    b.disabled = false;
    err.textContent = e.message || 'No se pudo anular.';
    err.hidden = false;
  }
}

// La ventana se abre YA, dentro del clic: abierta después del fetch, el
// navegador la toma por un popup no pedido y la bloquea.
async function abrir(ruta, alFallar) {
  const ventana = window.open('', '_blank');
  try {
    const url = URL.createObjectURL(await api.documento(ruta));
    if (ventana) ventana.location.href = url; else location.href = url;
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  } catch (e) {
    ventana?.close();
    alFallar(e.message || 'No se pudo abrir.');
  }
}

async function accion(b) {
  const que = b.dataset.cmp;
  if (que === 'hoy') { $('cmp-fecha').value = hoyArt(); cargarDia(); return; }
  if (que === 'fotos') return verFotos(b);
  if (que === 'conciliar') return conciliar(b);
  if (que === 'cert-emitir') return pedirEmitir(b);
  if (que === 'cert-confirmar') return emitir(b);
  if (que === 'pedir-anular') return pedirAnular(b);
  if (que === 'anular') return anular(b);
  if (que === 'cerrar') return panel('');
  if (que === 'cert-previa') {
    errorCert('');
    return abrir('/certificacion-mensual/previa?cliente_id=' + encodeURIComponent($('cmp-cert-cliente').value) +
      '&periodo=' + encodeURIComponent($('cmp-cert-mes').value) + '&formato=html', errorCert);
  }
  if (que === 'abrir') {
    return abrir(b.dataset.ruta, (t) => {
      if (b.closest('#cmp-cert')) errorCert(t);
      else Object.assign($('cmp-dia-error'), { textContent: t, hidden: false });
    });
  }
}
