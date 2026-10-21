// ============================================================
// Campañas (Fase 5, FJ.13).
//
// Lo que la oficina miraba en el PDF de Juli y en su planilla, en un solo
// lugar: cada día de campaña con sus turnos, cada baño con sus dos fotos, el
// odómetro contra el GPS y el combustible; los números que el chofer anotó y
// el inventario no reconoció, para vincularlos a su equipo; el consumo de
// cada camioneta en el mes, y la certificación mensual del cliente (FJ.12).
//
// Fase 6, FC.6: el parque de baños de cada punto, con sus entregas y retiros
// (lo que se cobra por abono). Cada envío lleva su uuid: un doble clic o una
// respuesta perdida no cargan dos veces; se cambia recién después de guardar.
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
let parque = null;       // GET /parque del cliente y mes elegidos
let prqUuid = null;      // la clave del envío en curso: igual hasta que el servidor lo guarda
let prqCorrige = null;   // el movimiento que se está corrigiendo, o null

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
    if (ev.target.id === 'prq-cliente' || ev.target.id === 'prq-mes') cargarParque();
    if (ev.target.name === 'prq-tipo' || ev.target.id === 'prq-punto') formParque();
  });
  $('campanas').addEventListener('input', (ev) => {
    if (ev.target.closest('#prq-form')) formParque();
  });
  // Formularios de verdad: Enter guarda (o confirma la anulación) sin recargar la página.
  $('campanas').addEventListener('submit', (ev) => {
    ev.preventDefault();
    if (ev.target.id === 'prq-form') guardarParque();
    if (ev.target.classList.contains('prq-anular-form')) anularParque(ev.target);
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
    '<div class="app-tarjeta tarjeta-filtro" id="prq-tarjeta"><p class="app-titulo">Parque de baños</p>' +
      '<p class="app-nota">Cuántos baños hay instalados en cada punto, día por día, con cada entrega y cada retiro. ' +
      'Es lo que se cobra cuando el cliente paga por abono. La entrega cuenta desde su día; el retiro, hasta su día inclusive.</p>' +
      '<div id="prq-filtros"><p class="app-nota">Cargando…</p></div>' +
      '<div id="prq-datos"></div>' +
      '<div id="prq-carga"></div></div>' +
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
    // Una sola vez: repintar los filtros del parque borraría lo que se está cargando.
    if (!$('prq-cliente')) { pintarFiltrosParque(); cargarParque(); }
  } catch (e) {
    ctx.error('cmp-dia', e);
    // Sin la lista de clientes, el parque no puede quedar en «Cargando…» para siempre.
    if (!$('prq-cliente')) {
      $('prq-filtros').innerHTML = '<p class="trabajo-error" role="alert">No se pudo leer la lista de clientes.</p>' +
        '<div class="cli-acciones"><button class="app-btn" type="button" data-cmp="hoy">Reintentar</button></div>';
    }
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
// Parque de baños (Fase 6, FC.6)
// ------------------------------------------------------------------
const banos = (n) => num(n) + (n === 1 ? ' baño' : ' baños');
const diaSiguiente = (f) => new Date(Date.parse(f + 'T12:00:00Z') + 86400e3).toISOString().slice(0, 10);
// Las mismas cuentas que Parque.php: la entrega cuenta desde su día y el retiro hasta su día.
const totalEn = (movs, f) => movs.reduce((t, m) => t + (m.tipo === 'entrega' ? (m.fecha <= f ? m.cantidad : 0) : (m.fecha < f ? -m.cantidad : 0)), 0);
const faltante = (movs) => {
  const dias = {};
  for (const m of movs) (dias[m.fecha] ??= { entrega: 0, retiro: 0 })[m.tipo] += m.cantidad;
  let saldo = 0;
  for (const f of Object.keys(dias).sort()) {
    const habia = saldo + dias[f].entrega;
    saldo = habia - dias[f].retiro;
    if (saldo < 0) return { fecha: f, habia, retiro: dias[f].retiro };
  }
  return null;
};
const textoMov = (m) => ddmm(m.fecha) + ' · ' + (m.tipo === 'entrega' ? 'entrega' : m.desactivado ? 'retiro (desactivado en el lugar)' : 'retiro') +
  ' de ' + banos(m.cantidad) + ' en ' + m.punto;

function pintarFiltrosParque() {
  const clientes = dia?.clientes ?? [];
  $('prq-filtros').innerHTML = clientes.length
    ? '<div class="cli-form"><div class="app-campo"><label for="prq-cliente">Cliente</label><select id="prq-cliente">' +
        clientes.map((c) => opcion(c.id, c.nombre, '')).join('') + '</select></div>' +
      '<div class="app-campo"><label for="prq-mes">Mes</label><input id="prq-mes" type="month" value="' + hoyArt().slice(0, 7) + '" /></div></div>' +
      '<p class="trabajo-error" id="prq-error-carga" role="alert" hidden></p>'
    : '<p class="app-nota">Todavía no hay clientes.</p>';
}

async function cargarParque() {
  const cliente = $('prq-cliente')?.value;
  if (!cliente) return;
  const mes = $('prq-mes').value || hoyArt().slice(0, 7);
  $('prq-error-carga').hidden = true;
  try {
    const nuevo = await api.pedir('/parque?cliente_id=' + encodeURIComponent(cliente) + '&mes=' + encodeURIComponent(mes));
    const otroCliente = !parque || parque.cliente.id !== nuevo.cliente.id;
    parque = nuevo;
    pintarParque();
    // El formulario se rehace sólo al cambiar de cliente: lo que se está cargando no se pierde.
    if (otroCliente || !$('prq-form')) pintarFormParque(); else actualizarPuntosForm();
  } catch (e) {
    // Con otro cliente elegido, lo de antes no puede quedar a la vista como si fuera suyo.
    if (parque && String(parque.cliente.id) !== String(cliente)) {
      parque = null;
      $('prq-datos').innerHTML = '';
      $('prq-carga').innerHTML = '';
    }
    $('prq-error-carga').textContent = e.message || 'No se pudo leer el parque.';
    $('prq-error-carga').hidden = false;
  }
}

function pintarParque() {
  const p = parque;
  const abono = p.modo === 'abono';
  const activo = (id) => p.puntos.find((x) => x.sitio_id === id)?.activo ?? false;
  const tramo = (t) => (t.desde === t.hasta ? 'el ' + ddmm(t.desde) : 'del ' + ddmm(t.desde) + ' al ' + ddmm(t.hasta)) + ': ' + banos(t.cantidad);
  const puntos = p.puntos.length
    ? '<ul class="prq-puntos">' + p.puntos.map((x) => '<li class="prq-punto">' +
        '<p class="prq-punto-nombre"><b>' + esc(x.nombre) + '</b>' + (x.activo ? '' : ' <span class="sello sello--gris">de baja</span>') + '</p>' +
        '<p>Hoy ' + banos(x.hoy) + (x.manana !== x.hoy ? ' · desde mañana ' + banos(x.manana) : '') + '</p>' +
        '<p>' + (x.bano_dias ? num(x.bano_dias) + ' baño-días en ' + esc(p.mes_nombre) + ' · ' + esc(x.tramos.map(tramo).join('; ')) : 'Sin baños en ' + esc(p.mes_nombre)) + '</p>' +
        (x.limpiezas || x.inventario ? '<p class="app-nota">Baños atendidos en el mes: ' + num(x.limpiezas) + ' · inventario numerado hoy: ' + num(x.inventario) + '</p>' : '') +
        // En un mes por abono el aviso es plata: se marca. En los demás, es un dato.
        x.avisos.map((a) => '<p class="prq-aviso">' + (abono ? '<span class="sello sello--aviso">revisar</span> ' : '') + esc(a) + '</p>').join('') +
      '</li>').join('') + '</ul>'
    : '<p class="app-nota">Este cliente todavía no tiene puntos. Se cargan en su ficha, en Clientes.</p>';
  const vigentes = p.movimientos.filter((m) => m.estado === 'vigente');
  const anulados = p.movimientos.filter((m) => m.estado === 'anulado');
  const fila = (m) => '<li><span>' + esc(textoMov(m) + (m.nota ? ' · «' + m.nota + '»' : '') + (m.creado_por ? ' · cargó ' + m.creado_por : '') +
      (m.origen === 'importacion' ? ' · importado' : '')) + '</span>' +
    (m.puede_corregir && activo(m.sitio_id)
      ? '<button class="app-btn rec-mini" type="button" data-cmp="prq-corregir" data-id="' + m.id + '">Corregir<span class="visually-hidden"> ' + esc(textoMov(m)) + '</span></button>' +
        '<button class="app-btn rec-mini app-btn--peligro" type="button" data-cmp="prq-anular" data-id="' + m.id + '">Anular<span class="visually-hidden"> ' + esc(textoMov(m)) + '</span></button>'
      : '') +
    '<div class="prq-anular" id="prq-anular-' + m.id + '"></div></li>';
  $('prq-datos').innerHTML =
    '<p class="app-nota">' + (abono ? '<span class="sello sello--aviso">por abono</span> ' : '') + esc(p.modo_texto) + '</p>' +
    '<ul class="conteos"><li><b>' + num(p.totales.hoy) + '</b><span>baños hoy</span></li>' +
      '<li><b>' + num(p.totales.bano_dias) + '</b><span>baño-días en ' + esc(p.mes_nombre) + '</span></li></ul>' +
    puntos +
    '<p class="app-titulo prq-sub">Movimientos de ' + esc(p.mes_nombre) + '</p>' +
    (vigentes.length ? '<ul class="prq-movs">' + vigentes.map(fila).join('') + '</ul>' : '<p class="app-nota">Ninguno.</p>') +
    (anulados.length
      ? '<details class="prq-anulados"><summary>Anulados (' + anulados.length + ')</summary><ul class="prq-movs">' +
          anulados.map((m) => '<li><span>' + esc(textoMov(m) + ' · anuló ' + (m.anulado_por ?? '—') + ': «' + (m.motivo ?? '') + '»') + '</span></li>').join('') +
        '</ul></details>'
      : '');
}

function pintarFormParque() {
  const p = parque;
  prqCorrige = null;
  prqUuid = crypto.randomUUID();
  if (!p.cliente.activo || !p.para_cargar.length) {
    $('prq-carga').innerHTML = '<p class="app-nota">Para cargar entregas y retiros, el cliente necesita puntos activos.</p>';
    return;
  }
  $('prq-carga').innerHTML =
    '<form id="prq-form" class="prq-form" novalidate>' +
      '<p class="app-titulo prq-sub" id="prq-form-titulo">Cargar una entrega o un retiro</p>' +
      '<fieldset class="prq-tipo"><legend>¿Qué pasó?</legend>' +
        '<label><input type="radio" name="prq-tipo" value="entrega" checked /> Entrega: se suman baños</label>' +
        '<label><input type="radio" name="prq-tipo" value="retiro" /> Retiro: se sacan baños</label></fieldset>' +
      '<div class="cli-form">' +
        '<div class="app-campo"><label for="prq-punto">Punto</label><select id="prq-punto">' + opcionesPuntos('') + '</select></div>' +
        '<div class="app-campo"><label for="prq-fecha" id="prq-fecha-etiqueta">Día</label>' +
          '<input id="prq-fecha" type="date" value="' + esc(p.hoy) + '" min="' + esc(p.ventana[0]) + '" max="' + esc(p.ventana[1]) + '" /></div>' +
        '<div class="app-campo"><label for="prq-cantidad">Cuántos baños</label>' +
          '<input id="prq-cantidad" type="number" inputmode="numeric" min="1" max="500" step="1" /></div>' +
        '<div class="app-campo"><label for="prq-nota">Nota (optativa)</label><input id="prq-nota" maxlength="255" /></div>' +
        '<div class="app-campo" id="prq-motivo-campo" hidden><label for="prq-motivo">Por qué se corrige</label><input id="prq-motivo" maxlength="255" /></div>' +
      '</div>' +
      '<label class="prq-desactivado" id="prq-desactivado-campo" hidden><input type="checkbox" id="prq-desactivado" /> ' +
        'Quedó desactivado en el lugar (no se lo llevaron)</label>' +
      '<p class="app-nota" id="prq-eco" aria-live="polite"></p>' +
      '<div id="prq-decision"></div>' +
      '<p class="trabajo-error" id="prq-error" role="alert" hidden></p>' +
      '<div class="cli-acciones"><button class="app-btn app-btn--principal" type="submit" id="prq-guardar">Guardar</button>' +
        '<button class="app-btn" type="button" data-cmp="prq-no-corregir" id="prq-no-corregir" hidden>No corregir</button></div>' +
    '</form>' +
    '<p class="app-nota" id="prq-estado" role="status" aria-live="polite" tabindex="-1"></p>';
  formParque();
}

function opcionesPuntos(sel) {
  return parque.para_cargar.map((x) => opcion(x.id, x.nombre, sel)).join('');
}

function actualizarPuntosForm() {
  const s = $('prq-punto');
  if (!s) return;
  s.innerHTML = opcionesPuntos(s.value);
  formParque();
}

// El formulario habla de movimientos; la gente piensa en totales: antes de
// guardar se dice cómo queda el punto.
function formParque() {
  if (!$('prq-form') || !parque) return;
  // Una confirmación vale sólo para los datos que se mostraron: si cambian, se vuelve a preguntar.
  $('prq-decision').innerHTML = '';
  const tipo = document.querySelector('input[name="prq-tipo"]:checked')?.value ?? 'entrega';
  $('prq-fecha-etiqueta').textContent = tipo === 'entrega' ? 'Día de la entrega (cuenta desde ese día)' : 'Día del retiro (ese día todavía cuenta)';
  $('prq-desactivado-campo').hidden = tipo !== 'retiro';
  if (tipo !== 'retiro') $('prq-desactivado').checked = false;
  const punto = parque.puntos.find((x) => String(x.sitio_id) === $('prq-punto').value);
  const fecha = $('prq-fecha').value;
  const n = Number($('prq-cantidad').value);
  let eco = '';
  if (punto && /^\d{4}-\d{2}-\d{2}$/.test(fecha) && Number.isInteger(n) && n >= 1) {
    // Lo que va a quedar, con la regla del servidor: lo de ahora, sin lo que se corrige, más esto.
    const ahora = punto.movs;
    const queda = [...ahora.filter((m) => !prqCorrige || m.id !== prqCorrige.id), { tipo, fecha, cantidad: n }];
    const falta = faltante(queda);
    const desde = tipo === 'entrega' ? fecha : diaSiguiente(fecha);
    if (falta) {
      eco = punto.nombre + ': el ' + ddmm(falta.fecha) + ' habría ' + banos(falta.habia) + ' y se sacarían ' + num(falta.retiro) + '. No alcanza.';
    } else {
      eco = punto.nombre + ': el ' + ddmm(desde) + ' pasa de ' + banos(totalEn(ahora, desde)) + ' a ' + banos(totalEn(queda, desde)) +
        (parque.hoy > desde ? '; hoy, de ' + banos(totalEn(ahora, parque.hoy)) + ' a ' + banos(totalEn(queda, parque.hoy)) : '') +
        (tipo === 'retiro' ? ' (el ' + ddmm(fecha) + ' todavía cuenta).' : '.');
    }
  }
  $('prq-eco').textContent = eco;
}

async function guardarParque(confirmado = []) {
  const err = $('prq-error');
  const fallar = (texto, campo) => {
    err.textContent = texto;
    err.hidden = false;
    if (campo) $(campo).focus();
  };
  err.hidden = true;
  $('prq-decision').innerHTML = '';
  const tipo = document.querySelector('input[name="prq-tipo"]:checked')?.value ?? 'entrega';
  const cantidad = $('prq-cantidad').value.trim();
  if (!/^\d{1,3}$/.test(cantidad) || Number(cantidad) < 1 || Number(cantidad) > 500) return fallar('Cuántos baños: un número entero de 1 a 500.', 'prq-cantidad');
  if (!$('prq-fecha').value) return fallar('Falta el día.', 'prq-fecha');
  const cuerpo = { uuid: prqUuid, sitio_id: Number($('prq-punto').value), tipo, fecha: $('prq-fecha').value, cantidad: Number(cantidad),
                   desactivado: tipo === 'retiro' && $('prq-desactivado').checked, confirmado };
  const nota = $('prq-nota').value.trim();
  if (nota) cuerpo.nota = nota;
  if (prqCorrige) {
    const motivo = $('prq-motivo').value.trim();
    if (motivo.length < 3) return fallar('Escribí por qué se corrige.', 'prq-motivo');
    cuerpo.reemplaza_id = prqCorrige.id;
    cuerpo.motivo = motivo;
  }
  const b = $('prq-guardar');
  b.disabled = true;
  try {
    const r = await api.pedir('/parque/movimiento', { metodo: 'POST', cuerpo });
    // Guardado (o ya estaba): lo próximo es otro envío. Punto, tipo y día
    // quedan, porque un mismo aviso suele traer varias líneas.
    terminarCorreccion();
    prqUuid = crypto.randomUUID();
    $('prq-cantidad').value = '';
    $('prq-nota').value = '';
    $('prq-desactivado').checked = false;
    await cargarParque();
    $('prq-estado').textContent = r.mensaje;
    $('prq-cantidad').focus();
  } catch (e) {
    // Si no llegó la respuesta, el mismo uuid reintenta sin cargar dos veces.
    if (e.codigo === 'CONFIRMAR') return pedirConfirmacion(e, confirmado);
    if (e.codigo === 'UUID_REUSADO') {
      // Lo de antes ya se había guardado con otros datos: está en la lista para corregirlo.
      // Este envío es otro: lleva clave nueva. No se reenvía solo (sumaría dos movimientos).
      prqUuid = crypto.randomUUID();
      await cargarParque();
    }
    fallar(e.campos && !e.campos.avisos ? Object.values(e.campos).join(' ') : (e.message || 'No se pudo guardar.'),
           e.campos?.fecha ? 'prq-fecha' : e.campos?.cantidad ? 'prq-cantidad' : undefined);
  } finally {
    b.disabled = false;
  }
}

// Un movimiento igual ya cargado, o un mes que factura la app anterior: decide una persona.
function pedirConfirmacion(e, previos) {
  const avisos = e.campos?.avisos ?? [];
  const codigos = [...previos, ...avisos.map((a) => a.codigo)];
  $('prq-decision').innerHTML = '<div class="aviso aviso--decision" role="alert"><div>' +
    avisos.map((a) => '<p>' + esc(a.texto) + '</p>').join('') +
    '<div class="cli-acciones"><button class="app-btn app-btn--principal" type="button" data-cmp="prq-confirmar" data-codigos="' + esc(codigos.join(',')) +
      '">Guardar igual</button><button class="app-btn" type="button" data-cmp="prq-no-guardar">No guardar</button></div></div></div>';
  $('prq-decision').querySelector('button').focus();
}

function empezarCorreccion(id) {
  const m = parque.movimientos.find((x) => x.id === id);
  if (!m || !$('prq-form')) return;
  prqCorrige = m;
  document.querySelector('input[name="prq-tipo"][value="' + m.tipo + '"]').checked = true;
  $('prq-punto').value = String(m.sitio_id);
  $('prq-punto').disabled = true;   // se corrige en el mismo punto; otro punto es anular y cargar de nuevo
  $('prq-fecha').value = m.fecha;
  $('prq-cantidad').value = String(m.cantidad);
  $('prq-nota').value = m.nota ?? '';
  $('prq-desactivado').checked = m.desactivado;
  $('prq-motivo').value = '';
  $('prq-motivo-campo').hidden = false;
  $('prq-no-corregir').hidden = false;
  $('prq-guardar').textContent = 'Guardar la corrección';
  $('prq-form-titulo').textContent = 'Corregir: ' + textoMov(m);
  $('prq-error').hidden = true;
  $('prq-decision').innerHTML = '';
  formParque();
  $('prq-form').scrollIntoView({ block: 'start' });
  $('prq-cantidad').focus();
}

function terminarCorreccion() {
  prqCorrige = null;
  if (!$('prq-form')) return;
  $('prq-decision').innerHTML = '';
  $('prq-punto').disabled = false;
  $('prq-motivo').value = '';
  $('prq-motivo-campo').hidden = true;
  $('prq-no-corregir').hidden = true;
  $('prq-guardar').textContent = 'Guardar';
  $('prq-form-titulo').textContent = 'Cargar una entrega o un retiro';
}

function abrirAnular(b) {
  const id = b.dataset.id;
  $('prq-anular-' + id).innerHTML = '<form class="prq-anular-form" data-id="' + esc(id) + '">' +
    '<div class="app-campo"><label for="prq-motivo-' + esc(id) + '">Por qué se anula</label><input id="prq-motivo-' + esc(id) + '" maxlength="255" /></div>' +
    '<p class="trabajo-error" role="alert" hidden></p>' +
    '<div class="cli-acciones"><button class="app-btn app-btn--peligro" type="submit">Anular</button>' +
    '<button class="app-btn" type="button" data-cmp="prq-anular-cancelar" data-id="' + esc(id) + '">Cancelar</button></div></form>';
  $('prq-motivo-' + id).focus();
}

async function anularParque(form) {
  const err = form.querySelector('.trabajo-error');
  const motivo = form.querySelector('input').value.trim();
  err.hidden = true;
  if (motivo.length < 3) {
    err.textContent = 'Escribí por qué se anula.';
    err.hidden = false;
    form.querySelector('input').focus();
    return;
  }
  const b = form.querySelector('button[type="submit"]');
  b.disabled = true;
  try {
    const r = await api.pedir('/parque/anular', { metodo: 'POST', cuerpo: { id: Number(form.dataset.id), motivo } });
    await cargarParque();
    const estado = $('prq-estado');
    if (estado) {
      estado.textContent = r.mensaje;
      estado.focus();
    }
  } catch (e) {
    b.disabled = false;
    err.textContent = e.campos ? Object.values(e.campos).join(' ') : (e.message || 'No se pudo anular.');
    err.hidden = false;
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
  if (que === 'prq-confirmar') return guardarParque(b.dataset.codigos.split(',').filter(Boolean));
  if (que === 'prq-no-guardar') { $('prq-decision').innerHTML = ''; $('prq-cantidad').focus(); return; }
  if (que === 'prq-corregir') return empezarCorreccion(Number(b.dataset.id));
  if (que === 'prq-no-corregir') { terminarCorreccion(); formParque(); $('prq-cantidad').focus(); return; }
  if (que === 'prq-anular') return abrirAnular(b);
  if (que === 'prq-anular-cancelar') {
    $('prq-anular-' + b.dataset.id).innerHTML = '';
    document.querySelector('button[data-cmp="prq-anular"][data-id="' + b.dataset.id + '"]')?.focus();
    return;
  }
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
