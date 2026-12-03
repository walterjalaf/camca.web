// =====================================================================
// Controlador de la interfaz.
//   1. Autenticación (Supabase Auth)
//   2. Carga diaria: formulario + fotos -> Storage + insert en servicios
//   3. Cierre mensual: agrupación, vista previa y emisión del PDF
// =====================================================================
import { CONFIG } from './config.js';
import {
  sb, configurado, comprimirImagen, subirArchivo, borrarArchivos,
  urlFirmada, prepararLogo, descargarFotos, blobADataURL,
} from './supabase.js';
import { calcularCierre, controlFinanciero, rangoMes, MESES, normalizar, rangos, leerNumeros } from './calculos.js';
import { construirDocumento } from './pdf.js';
import { escanearDocumento } from './escaner.js';
import { aPDF } from './apdf.js';

// ---------- Utilidades ----------
const $ = (sel, raiz = document) => raiz.querySelector(sel);
const $$ = (sel, raiz = document) => [...raiz.querySelectorAll(sel)];
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const MONEDA = CONFIG.MONEDA || 'USD'; // moneda del contrato (si no está en config.js, USD)
const fmt$ = (n) => new Intl.NumberFormat('es-AR', { style: 'currency', currency: MONEDA, minimumFractionDigits: 2 }).format(Number(n) || 0);
const fmtPct = (n) => `${new Intl.NumberFormat('es-AR', { maximumFractionDigits: 2, minimumFractionDigits: 2 }).format(n)} %`;
const fmtF = (iso) => (iso ? iso.slice(0, 10).split('-').reverse().join('/') : '—');
const hoyISO = () => {
  const d = new Date();
  d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
  return d.toISOString().slice(0, 10);
};
const mostrar = (el, display = '') => { el.classList.remove('hidden'); if (display) el.classList.add(display); };
const ocultar = (el, display = '') => { el.classList.add('hidden'); if (display) el.classList.remove(display); };

const estado = {
  contratos: [],
  parque: [],                            // baños instalados del contrato elegido
  fotos: { remito: null, osse: null },   // Blobs JPEG ya comprimidos
  previews: { remito: null, osse: null }, // object URLs para liberar memoria
  osseExistente: null,                    // certificado OSSE ya cargado con otro remito
  driveUrl: '',                           // dirección del puente de Drive (tabla ajustes)
  mesesCerrados: new Set(),               // 'AAAA-MM' con certificado emitido y no reabierto
  huellas: { remito: null, osse: null }, // SHA-256 del archivo elegido, para detectar uno ya cargado
  avisos: { remito: '', osse: '', osseFecha: '' }, // avisos de documento ya cargado
  conHuellas: null,                       // la base tiene las columnas de huella (sql/08)
  remitoRepetido: null,                   // remito ya cargado con el número que se está escribiendo
  cierre: null,
  appIniciada: false,
};

function toast(mensaje, tipo = 'info') {
  const colores = { info: 'bg-tinta', ok: 'bg-ok', error: 'bg-alerta' };
  const el = document.createElement('div');
  el.className = `pointer-events-auto max-w-md rounded-md px-4 py-3 text-sm text-white shadow-lg ${colores[tipo]}`;
  el.textContent = mensaje;
  $('#toasts').append(el);
  setTimeout(() => el.remove(), tipo === 'error' ? 7000 : 3500);
}

function estadoBoton(boton, texto) {
  if (!boton.dataset.original) boton.dataset.original = boton.textContent;
  boton.disabled = Boolean(texto);
  boton.textContent = texto || boton.dataset.original;
}

// ---------- Meses cerrados (certificado emitido) ----------
async function cargarMesesCerrados() {
  const { data, error } = await sb.from('certificados').select('*');
  if (error) { console.warn('Certificados:', error.message); return; }
  estado.mesesCerrados = new Set((data || []).filter((c) => !c.reabierto_at)
    .map((c) => `${c.anio}-${String(c.mes).padStart(2, '0')}`));
}
const mesCerrado = (fechaISO) => Boolean(fechaISO) && estado.mesesCerrados.has(String(fechaISO).slice(0, 7));
const nombreMes = (fechaISO) => { const [y, m] = String(fechaISO).split('-').map(Number); return `${MESES[m - 1]} ${y}`; };
const avisoMesCerrado = (fechaISO, accion) =>
  `${nombreMes(fechaISO)} ya fue certificado y está cerrado. Para ${accion}, reabrir el mes en Cierre mensual.`;

/** ¿Algún mes cerrado se superpone con el rango [desde, hasta]? (hasta vacío = sin fin) */
function rangoTocaMesCerrado(desde, hasta) {
  for (const ym of estado.mesesCerrados) {
    const [y, m] = ym.split('-').map(Number);
    const { inicio, fin } = rangoMes(y, m);
    if (inicio <= (hasta || '9999-12-31') && desde <= fin) return ym;
  }
  return null;
}

/** Traduce errores de la base a mensajes claros. */
function mensajeError(err) {
  const m = err?.message || String(err);
  if (/MES_CERRADO:/.test(m)) return m.replace(/^.*MES_CERRADO:\s*/, '');
  return m;
}

// =====================================================================
// 1. Autenticación
// =====================================================================
function iniciar() {
  if (!configurado) { mostrar($('#pantalla-config'), 'grid'); return; }

  // onAuthStateChange emite INITIAL_SESSION al suscribirse.
  // Se difiere con setTimeout: Supabase recomienda no await dentro del callback.
  sb.auth.onAuthStateChange((_evento, sesion) => {
    setTimeout(() => {
      if (sesion && !estado.appIniciada) entrarApp(sesion);
      if (!sesion) salirApp();
    }, 0);
  });

  $('#form-login').addEventListener('submit', async (e) => {
    e.preventDefault();
    const boton = $('#login-btn');
    estadoBoton(boton, 'Ingresando…');
    const { error } = await sb.auth.signInWithPassword({
      email: $('#login-email').value.trim(),
      password: $('#login-clave').value,
    });
    estadoBoton(boton);
    if (error) {
      const msg = error.message || '';
      if (/invalid login credentials/i.test(msg)) toast('Correo o contraseña incorrectos, o el usuario no existe en Supabase.', 'error');
      else if (/email not confirmed/i.test(msg)) toast('El usuario existe pero no está confirmado. Confirmarlo en Supabase (Authentication > Users).', 'error');
      else if (/fetch|network/i.test(msg)) toast('No hay conexión con Supabase. Revisar la URL en js/config.js.', 'error');
      else toast(`No se pudo ingresar: ${msg}`, 'error');
    }
  });

  $('#btn-salir').addEventListener('click', () => sb.auth.signOut());
}

function salirApp() {
  estado.appIniciada = false;
  ocultar($('#app'));
  mostrar($('#vista-login'), 'grid');
}

async function entrarApp(sesion) {
  estado.appIniciada = true;
  ocultar($('#vista-login'), 'grid');
  mostrar($('#app'));
  $('#usuario-email').textContent = sesion.user.email;

  prepararPestanas();
  prepararFormulario();
  prepararParque();
  prepararCierre();
  prepararDrive();

  try {
    await Promise.all([cargarContratos(), cargarAjustesDrive(), cargarMesesCerrados()]);
    await cargarParque($('#f-contrato').value);
  } catch (e) {
    toast(`No se pudieron leer los datos del contrato: ${e.message}`, 'error');
  }
  cargarRecientes();
}

// ---------- Pestañas ----------
let pestanasListas = false;
function prepararPestanas() {
  if (pestanasListas) return;
  pestanasListas = true;
  $$('[data-tab]').forEach((b) => b.addEventListener('click', () => {
    $$('[data-tab]').forEach((x) => {
      x.setAttribute('aria-selected', String(x === b));
      $(`#vista-${x.dataset.tab}`).classList.toggle('hidden', x !== b);
    });
  }));
}

// ---------- Contratos y tarifas ----------
async function cargarContratos() {
  const { data, error } = await sb
    .from('contratos')
    .select('id, numero, descripcion, monto_total, fecha_inicio, fecha_fin, cliente:clientes(id, razon_social, proyecto, cuit), tarifas(id, tipo, descripcion, destino, unidad, precio_unitario, activo)')
    .eq('activo', true)
    .order('created_at');
  if (error) throw error;
  estado.contratos = data;

  const opciones = data.length
    ? data.map((c) => `<option value="${c.id}">${esc(c.cliente.razon_social)}, ${esc(c.cliente.proyecto || '')} (contrato ${esc(c.numero)})</option>`).join('')
    : '<option value="">No hay contratos activos</option>';
  ['#f-contrato', '#p-contrato', '#c-contrato'].forEach((s) => { $(s).innerHTML = opciones; });
  actualizarTarifas();
}

const contratoPorId = (id) => estado.contratos.find((c) => c.id === id);
const tipoElegido = () => $('input[name="tipo"]:checked').value;
const esLimpieza = () => tipoElegido() === 'alquiler_sanitario'; // en la base, limpieza = 'alquiler_sanitario'
const tarifaSanitario = (contrato) =>
  (contrato?.tarifas || []).find((t) => t.activo && t.tipo === 'alquiler_sanitario');

/** Tarifas de desagote (una por destino) del contrato elegido. */
function actualizarTarifas() {
  const contrato = contratoPorId($('#f-contrato').value);
  const tarifas = (contrato?.tarifas || []).filter((t) => t.activo && t.tipo === 'desagote_camara');
  // Sin destino preseleccionado: el operador tiene que elegirlo, porque define el precio
  $('#f-tarifa').innerHTML = tarifas.length
    ? '<option value="">Elegir destino…</option>' + tarifas
      .slice().sort((x, y) => String(x.destino).localeCompare(String(y.destino)))
      .map((t) => {
        const destino = t.destino ? `${t.destino}` : t.descripcion;
        return `<option value="${t.id}">${esc(destino)} (${fmt$(t.precio_unitario)} por evento)</option>`;
      }).join('')
    : '<option value="">Sin destinos cargados</option>';
}

// =====================================================================
// 2. Carga diaria
// =====================================================================
let formularioListo = false;
function prepararFormulario() {
  if (formularioListo) return;
  formularioListo = true;
  const form = $('#form-servicio');

  $('#f-fecha').value = hoyISO();
  $('#f-osse-fecha').value = hoyISO();
  $('#f-osse').addEventListener('change', buscarOsseExistente);
  $('#f-fecha').addEventListener('change', () => { if ($('#f-osse').value.trim()) buscarOsseExistente(); });
  let esperaRemito;
  $('#f-remito').addEventListener('input', () => {
    clearTimeout(esperaRemito);
    esperaRemito = setTimeout(() => revisarRemitoRepetido(), 400);
  });
  aplicarTipo();

  $('#f-contrato').addEventListener('change', async () => {
    actualizarTarifas();
    $('#p-contrato').value = $('#f-contrato').value;
    await cargarParque($('#f-contrato').value);
  });
  $$('input[name="tipo"]').forEach((r) => r.addEventListener('change', aplicarTipo));
  $('#f-ubicacion-parque').addEventListener('change', renderBanosLimpieza);
  $('#f-fecha').addEventListener('change', renderBanosLimpieza);
  $('#btn-todos-banos').addEventListener('click', () => {
    const cajas = $$('#lista-banos input');
    const todas = cajas.every((c) => c.checked);
    cajas.forEach((c) => { c.checked = !todas; });
    $('#btn-todos-banos').textContent = todas ? 'Marcar todos' : 'Desmarcar todos';
  });
  $$('input[type="file"][data-slot]').forEach((input) => input.addEventListener('change', manejarFoto));
  form.addEventListener('submit', guardarServicio);

  // Lista de registros: últimos cargados o todo un mes, agrupado por día
  const hoy = new Date();
  const meses = Array.from({ length: 12 }, (_, i) => new Date(hoy.getFullYear(), hoy.getMonth() - i, 1));
  $('#r-periodo').innerHTML = '<option value="ultimos">Últimos cargados</option>'
    + meses.map((d) => `<option value="${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}">${MESES[d.getMonth()]} ${d.getFullYear()}</option>`).join('');
  $('#r-periodo').addEventListener('change', cargarRecientes);
  $('#r-buscar').addEventListener('input', filtrarRegistros);
  $('#btn-refrescar').addEventListener('click', cargarRecientes);
  $('#lista-recientes').addEventListener('click', accionReciente);
}

/** Un remito = una limpieza o un desagote. Limpieza: ubicación del parque, sin tarifa. Desagote: destino con tarifa y cantidad. */
function aplicarTipo() {
  const limpieza = esLimpieza();
  $('#grupo-limpieza').classList.toggle('hidden', !limpieza);
  $('#grupo-desagote').classList.toggle('hidden', limpieza);
  $('#f-fecha-label').textContent = limpieza ? 'Fecha de la limpieza (fecha del remito)' : 'Fecha del desagote (fecha del remito)';
  renderBanosLimpieza();
}

/** Baños numerados instalados en una ubicación en una fecha (según el parque). */
function banosEn(ubicacion, fecha) {
  const nums = new Set();
  for (const p of estado.parque) {
    if (normalizar(p.ubicacion) !== normalizar(ubicacion) || !p.numeros?.length) continue;
    if (p.fecha_desde <= fecha && (!p.fecha_hasta || p.fecha_hasta >= fecha)) p.numeros.forEach((n) => nums.add(n));
  }
  return [...nums].sort((a, b) => a - b);
}

/** Casillas de "Baños limpiados": todas marcadas al empezar. */
function renderBanosLimpieza() {
  const grupo = $('#grupo-banos');
  const aviso = $('#aviso-banos');
  if (!grupo) return;
  const ubic = $('#f-ubicacion-parque').value;
  const fecha = $('#f-fecha').value || hoyISO();
  const nums = esLimpieza() && ubic ? banosEn(ubic, fecha) : [];
  grupo.classList.toggle('hidden', !nums.length);
  aviso.textContent = esLimpieza() && ubic && !nums.length
    ? `Los baños de ${ubic} no tienen número cargado. Se pueden numerar en la pestaña Parque de baños.`
    : '';
  $('#lista-banos').innerHTML = nums.map((n) => `
    <label class="flex min-w-[3.25rem] cursor-pointer items-center justify-center gap-1.5 rounded-md border border-linea bg-white px-3 py-2 font-mono text-sm has-[:checked]:border-azurita has-[:checked]:bg-azurita-claro has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-azurita/30">
      <input type="checkbox" name="bano" value="${n}" class="accent-azurita" checked>${n}
    </label>`).join('');
  $('#btn-todos-banos').textContent = 'Desmarcar todos';
}

/** Comprime la foto apenas se elige, para detectar errores antes de guardar. */
async function manejarFoto(e) {
  const input = e.target;
  const slot = input.dataset.slot;
  const archivo = input.files?.[0];
  input.value = ''; // permite volver a elegir el mismo archivo
  if (!archivo) return;
  const huella = await huellaDe(archivo);

  const caja = $(`.foto-slot[data-foto="${slot}"]`);
  const estadoTxt = $('.foto-estado', caja);
  const img = $('.foto-preview', caja);
  const vacia = $('.foto-vacia', caja);
  try {
    // PDF del escáner del celular: se guarda tal cual
    if (archivo.type === 'application/pdf') {
      if (archivo.size > 10 * 1024 * 1024) throw new Error('El PDF pesa más de 10 MB. Escanearlo de nuevo con menos páginas o menor calidad.');
      if (estado.previews[slot]) URL.revokeObjectURL(estado.previews[slot]);
      estado.fotos[slot] = archivo;
      estado.previews[slot] = null;
      img.removeAttribute('src');
      ocultar(img);
      mostrar(vacia);
      vacia.textContent = `PDF: ${archivo.name}`;
      estadoTxt.textContent = `Listo para subir (${Math.round(archivo.size / 1024)} KB)`;
      estado.huellas[slot] = huella;
      await revisarArchivoRepetido(slot);
      return;
    }
    // Foto: se abre el escáner para recortar y enderezar la hoja
    estadoTxt.textContent = 'Abriendo escáner…';
    const blob = await escanearDocumento(archivo);
    if (!blob) { estadoTxt.textContent = estado.fotos[slot] ? estadoTxt.textContent : ''; return; }
    if (estado.previews[slot]) URL.revokeObjectURL(estado.previews[slot]);
    estado.fotos[slot] = blob;
    estado.previews[slot] = URL.createObjectURL(blob);
    img.src = estado.previews[slot];
    mostrar(img);
    ocultar(vacia);
    estadoTxt.textContent = `Escaneo listo (${Math.round(blob.size / 1024)} KB)`;
    estado.huellas[slot] = huella;
    await revisarArchivoRepetido(slot);
  } catch (err) {
    estadoTxt.textContent = '';
    toast(err.message, 'error');
  }
}

function limpiarFotos() {
  for (const slot of ['remito', 'osse']) {
    if (estado.previews[slot]) URL.revokeObjectURL(estado.previews[slot]);
    estado.fotos[slot] = null;
    estado.previews[slot] = null;
    const caja = $(`.foto-slot[data-foto="${slot}"]`);
    const img = $('.foto-preview', caja);
    img.removeAttribute('src');
    ocultar(img);
    mostrar($('.foto-vacia', caja));
    $('.foto-vacia', caja).textContent = 'Sin escaneo';
    $('.foto-estado', caja).textContent = '';
    estado.huellas[slot] = null;
    estado.avisos[slot] = '';
  }
  mostrarAvisosArchivo();
}

// ---------- Documentos ya cargados ----------
/** Huella del archivo original (SHA-256): el mismo archivo elegido dos veces da la misma huella. */
async function huellaDe(archivo) {
  try {
    const h = await crypto.subtle.digest('SHA-256', await archivo.arrayBuffer());
    return [...new Uint8Array(h)].map((b) => b.toString(16).padStart(2, '0')).join('');
  } catch { return null; }
}

/** ¿La base ya tiene las columnas remito_huella / osse_huella? (sql/08) */
async function hayHuellas() {
  if (estado.conHuellas === null) {
    const { error } = await sb.from('servicios').select('remito_huella').limit(1);
    estado.conHuellas = !error;
  }
  return estado.conHuellas;
}

const NOMBRE_SLOT = { remito: 'remito', osse: 'certificado OSSE' };

/** Avisa si el archivo elegido ya se usó en otro remito u OSSE, o en el otro casillero. */
async function revisarArchivoRepetido(slot) {
  const h = estado.huellas[slot];
  const otro = slot === 'remito' ? 'osse' : 'remito';
  let aviso = '';
  if (h && h === estado.huellas[otro]) {
    aviso = `Es el mismo archivo que elegiste para el ${NOMBRE_SLOT[otro]}. Revisar que cada escaneo sea el que corresponde.`;
  } else if (h && await hayHuellas()) {
    const { data } = await sb.from('servicios')
      .select('id, tipo, fecha_servicio, fecha, ubicacion, remito_numero, osse_numero, remito_huella, osse_huella, tarifa:tarifas(destino)')
      .or(`remito_huella.eq.${h},osse_huella.eq.${h}`).limit(1);
    const r = data?.[0];
    if (r && estado.huellas[slot] === h) {
      const como = r.remito_huella === h ? `remito N° ${r.remito_numero}` : `certificado OSSE N° ${r.osse_numero}`;
      const mismoOsse = slot === 'osse' && r.osse_huella === h && String(r.osse_numero) === $('#f-osse').value.trim();
      aviso = mismoOsse
        ? ''
        : `Este archivo ya está cargado como ${como} (${describirRemito(r)}). ¿Seguro que es el ${NOMBRE_SLOT[slot]} de este servicio?`;
    }
  }
  if (estado.huellas[slot] !== h) return; // se eligió otro archivo mientras tanto
  estado.avisos[slot] = aviso;
  mostrarAvisosArchivo();
}

function mostrarAvisosArchivo() {
  $('.foto-slot[data-foto="remito"] .foto-aviso').textContent = estado.avisos.remito;
  $('.foto-slot[data-foto="osse"] .foto-aviso').textContent = [estado.avisos.osseFecha, estado.avisos.osse].filter(Boolean).join(' ');
}

function validarServicio(datos) {
  const faltantes = [];
  if (!datos.contrato_id) faltantes.push('contrato');
  if (!datos.fecha) faltantes.push(datos.tipo === 'desagote_camara' ? 'fecha del desagote' : 'fecha de la limpieza');
  if (datos.tipo === 'alquiler_sanitario' && !datos.ubicacion) faltantes.push('ubicación de los baños');
  if (datos.tipo === 'alquiler_sanitario' && $$('#lista-banos input').length && !datos.banos?.length) faltantes.push('baños limpiados');
  if (datos.tipo === 'desagote_camara' && !datos.tarifa_id) faltantes.push('destino');
  if (!(datos.cantidad >= 1)) faltantes.push('cantidad');
  if (!datos.remito_numero) faltantes.push('N° de remito');
  if (!datos.osse_numero) faltantes.push('N° de disposición OSSE');
  if (!datos.osse_fecha) faltantes.push('fecha de disposición');
  if (!estado.fotos.remito) faltantes.push('escaneo del remito');
  if (!estado.fotos.osse && !estado.osseExistente) faltantes.push('escaneo del certificado OSSE');
  return faltantes.length ? `Falta completar: ${faltantes.join(', ')}.` : null;
}

async function guardarServicio(e) {
  e.preventDefault();
  const fd = new FormData(e.target);
  const texto = (k) => (fd.get(k) || '').toString().trim();
  const tipo = fd.get('tipo');
  const limpieza = tipo === 'alquiler_sanitario';
  const contrato = contratoPorId(texto('contrato_id'));

  if (limpieza && !tarifaSanitario(contrato)) {
    toast('El contrato no tiene tarifa de alquiler de sanitarios cargada.', 'error');
    return;
  }

  const datos = {
    id: crypto.randomUUID(),
    contrato_id: texto('contrato_id'),
    tarifa_id: limpieza ? tarifaSanitario(contrato).id : texto('tarifa_id'),
    tipo,
    fecha: texto('fecha'),
    fecha_servicio: texto('fecha'), // un remito por servicio: misma fecha
    fecha_desde: null,
    fecha_hasta: null,
    cantidad: limpieza ? 1 : Number(fd.get('cantidad')),
    ubicacion: limpieza ? (texto('ubicacion_parque') || null) : null, // en desagotes manda el destino
    banos: limpieza && fd.getAll('bano').length ? fd.getAll('bano').map(Number) : null,
    remito_numero: texto('remito_numero'),
    osse_numero: texto('osse_numero'),
    osse_fecha: texto('osse_fecha'),
    observaciones: texto('observaciones') || null,
  };

  if (mesCerrado(datos.fecha_servicio)) { toast(avisoMesCerrado(datos.fecha_servicio, 'cargar remitos con esa fecha'), 'error'); return; }
  const problema = validarServicio(datos);
  if (problema) { toast(problema, 'error'); return; }
  const repetido = await buscarRemito(datos.remito_numero, datos.contrato_id);
  if (repetido && !confirm(`El remito ${datos.remito_numero} ya está cargado (${describirRemito(repetido)}).\n\n¿Guardarlo igual?`)) return;
  const avisosDoc = [estado.avisos.remito, estado.avisos.osseFecha, estado.avisos.osse].filter(Boolean);
  if (avisosDoc.length && !confirm(`Atención:\n\n• ${avisosDoc.join('\n\n• ')}\n\n¿Guardar igual?`)) return;
  if (await hayHuellas()) {
    datos.remito_huella = estado.huellas.remito;
    datos.osse_huella = estado.huellas.osse || (estado.fotos.osse ? null : estado.osseExistente?.osse_huella) || null;
  }
  if (!datos.banos) delete datos.banos; // sin números no se envía la columna

  const base = `${datos.contrato_id}/${datos.fecha_servicio.slice(0, 7)}/${datos.id}`;
  const ext = (b) => (b?.type === 'application/pdf' ? 'pdf' : 'jpg');
  datos.remito_foto_path = `${base}/remito.${ext(estado.fotos.remito)}`;
  // Si el certificado OSSE ya se cargó con otro remito y no se eligió uno nuevo, se reutiliza
  datos.osse_foto_path = !estado.fotos.osse && estado.osseExistente ? estado.osseExistente.osse_foto_path : `${base}/osse.${ext(estado.fotos.osse)}`;

  const boton = $('#btn-guardar');
  const subidas = [];
  try {
    estadoBoton(boton, 'Subiendo foto del remito…');
    subidas.push(await subirArchivo(datos.remito_foto_path, estado.fotos.remito, { contentType: estado.fotos.remito.type || 'image/jpeg' }));
    estadoBoton(boton, 'Subiendo certificado OSSE…');
    if (estado.fotos.osse) subidas.push(await subirArchivo(datos.osse_foto_path, estado.fotos.osse, { contentType: estado.fotos.osse.type || 'image/jpeg' }));

    estadoBoton(boton, 'Guardando registro…');
    const { error } = await sb.from('servicios').insert(datos);
    if (error) throw error;

    // Copia en Drive: si falla, el servicio queda guardado y se sube después desde el cierre
    let avisoDrive = '';
    if (estado.driveUrl) {
      estadoBoton(boton, 'Subiendo a Drive…');
      try {
        const tarifa = (contrato?.tarifas || []).find((t) => t.id === datos.tarifa_id);
        await subirServicioADrive({ ...datos, tarifa }, { remito: estado.fotos.remito, osse: estado.fotos.osse });
        avisoDrive = ' Copiado en Drive.';
      } catch (err) {
        avisoDrive = ' Drive pendiente: se sube desde Cierre mensual.';
        console.warn('Drive:', err.message);
      }
    }
    toast(`${limpieza ? 'Limpieza' : 'Desagote'} guardado. Remito N° ${datos.remito_numero}.${avisoDrive}`, avisoDrive.includes('pendiente') ? 'info' : 'ok');
    // Se conserva el N° y la fecha OSSE: varios remitos seguidos suelen compartir certificado
    ['#f-remito', '#f-obs'].forEach((s) => { $(s).value = ''; });
    $('#aviso-remito').textContent = '';
    estado.remitoRepetido = null;
    $('#f-tarifa').value = ''; // el próximo desagote obliga a elegir el destino otra vez
    limpiarFotos();
    renderBanosLimpieza(); // el próximo remito arranca con todos los baños marcados
    await buscarOsseExistente(); // el N° OSSE quedó cargado: ofrece reutilizarlo
    $('#f-remito').focus();
    cargarRecientes();
  } catch (err) {
    await borrarArchivos(subidas);
    toast(`No se guardó el servicio: ${mensajeError(err)}`, 'error');
  } finally {
    estadoBoton(boton);
  }
}

// ---------- Últimos registros ----------
const DIAS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
const diaSemana = (iso) => { const [y, m, d] = iso.split('-').map(Number); return DIAS[new Date(y, m - 1, d).getDay()]; };

function itemRegistro(s) {
  const esLimp = s.tipo === 'alquiler_sanitario';
  const que = esLimp ? `Limpieza${s.banos?.length ? ` (baños ${rangos(s.banos)})` : ''}` : `Desagote, ${s.tarifa?.destino ?? ''}`;
  return `
    <li class="py-3" data-remito="${esc(String(s.remito_numero).toLowerCase())}" data-osse="${esc(String(s.osse_numero).toLowerCase())}">
      <div class="flex items-baseline justify-between gap-2">
        <span class="font-medium">Remito <span class="font-mono">${esc(s.remito_numero)}</span></span>
        <span class="tabular-nums text-xs text-tenue">${fmtF(s.fecha_servicio || s.fecha)}</span>
      </div>
      <p class="text-tenue">${esc(que)}${esLimp && s.ubicacion ? `, ${esc(s.ubicacion)}` : ''}${s.drive_subido_at ? ' · en Drive' : ''}</p>
      <div class="mt-1 flex flex-wrap gap-x-3">
        <button class="btn-texto px-0" data-ver="${esc(s.remito_foto_path)}">Ver remito</button>
        <button class="btn-texto px-0" data-ver="${esc(s.osse_foto_path)}">Ver OSSE ${esc(s.osse_numero)}</button>
        ${mesCerrado(s.fecha_servicio || s.fecha)
          ? '<span class="py-1 text-sm text-tenue">Mes cerrado</span>'
          : `<button class="btn-texto px-0" data-editar="${s.id}">Editar</button>
        <button class="btn-texto px-0 text-alerta" data-borrar="${s.id}">Eliminar</button>`}
      </div>
    </li>`;
}

/** Últimos 12 cargados, o todos los registros de un mes agrupados por día (desplegables). */
async function cargarRecientes() {
  const lista = $('#lista-recientes');
  const resumen = $('#r-resumen');
  const periodo = $('#r-periodo').value || 'ultimos';
  // Recordar qué días estaban abiertos para no cerrarlos al recargar (por ejemplo, después de eliminar)
  const abiertos = new Set($$('#lista-recientes details[open]').map((d) => d.dataset.dia));

  let q = sb.from('servicios')
    .select('id, tipo, fecha, fecha_servicio, cantidad, ubicacion, banos, remito_numero, osse_numero, remito_foto_path, osse_foto_path, drive_subido_at, tarifa:tarifas(descripcion, destino)');
  if (periodo === 'ultimos') {
    q = q.order('created_at', { ascending: false }).limit(12);
  } else {
    const [y, m] = periodo.split('-').map(Number);
    const { inicio, fin } = rangoMes(y, m);
    q = q.gte('fecha_servicio', inicio).lte('fecha_servicio', fin)
      .order('fecha_servicio', { ascending: true }).order('remito_numero', { ascending: true });
  }
  const { data, error } = await q;
  if (error) { lista.innerHTML = `<p class="py-3 text-alerta">${esc(error.message)}</p>`; resumen.textContent = ''; return; }
  if (!data.length) {
    lista.innerHTML = `<p class="py-6 text-center text-tenue">${periodo === 'ultimos' ? 'Todavía no hay servicios cargados.' : 'No hay registros en ese mes.'}</p>`;
    resumen.textContent = '';
    return;
  }

  if (periodo === 'ultimos') {
    resumen.textContent = 'Los 12 últimos cargados. Para ver un mes completo, elegirlo en "Mostrar".';
    lista.innerHTML = `<ul class="divide-y divide-linea">${data.map(itemRegistro).join('')}</ul>`;
  } else {
    const porDia = new Map();
    for (const s of data) {
      const dia = s.fecha_servicio || s.fecha;
      if (!porDia.has(dia)) porDia.set(dia, []);
      porDia.get(dia).push(s);
    }
    const limp = data.filter((s) => s.tipo === 'alquiler_sanitario').length;
    resumen.textContent = `${data.length} remitos en ${porDia.size} días: ${limp} limpiezas y ${data.length - limp} desagotes. Tocar un día para ver sus remitos.`;
    lista.innerHTML = [...porDia.entries()].map(([dia, regs]) => {
      const l = regs.filter((s) => s.tipo === 'alquiler_sanitario').length;
      const partes = [l && `${l} ${l === 1 ? 'limpieza' : 'limpiezas'}`, regs.length - l && `${regs.length - l} ${regs.length - l === 1 ? 'desagote' : 'desagotes'}`].filter(Boolean).join(', ');
      return `
      <details class="group border-b border-linea" data-dia="${dia}" ${abiertos.has(dia) ? 'open' : ''}>
        <summary class="flex cursor-pointer list-none items-center justify-between gap-2 py-2.5 [&::-webkit-details-marker]:hidden">
          <span><span class="font-semibold">${diaSemana(dia)} ${fmtF(dia)}</span> <span class="text-tenue">· ${partes}</span></span>
          <span class="text-tenue transition-transform group-open:rotate-90" aria-hidden="true">›</span>
        </summary>
        <ul class="divide-y divide-linea border-t border-linea pl-2">${regs.map(itemRegistro).join('')}</ul>
      </details>`;
    }).join('');
  }
  filtrarRegistros();
}

/** Filtra por N° de remito u OSSE y abre los días donde hay coincidencias. */
function filtrarRegistros() {
  const t = $('#r-buscar').value.trim().toLowerCase();
  $$('#lista-recientes li[data-remito]').forEach((li) => {
    li.hidden = Boolean(t) && !li.dataset.remito.includes(t) && !li.dataset.osse.includes(t);
  });
  $$('#lista-recientes details').forEach((d) => {
    const visibles = [...d.querySelectorAll('li[data-remito]')].some((li) => !li.hidden);
    d.hidden = Boolean(t) && !visibles;
    if (t && visibles) d.open = true;
  });
}

/** Devuelve el remito ya cargado con ese número (o null). excluirId: el que se está editando. */
async function buscarRemito(numero, contratoId, excluirId = null) {
  if (!numero) return null;
  let q = sb.from('servicios')
    .select('id, tipo, fecha_servicio, fecha, ubicacion, tarifa:tarifas(destino)')
    .eq('contrato_id', contratoId).eq('remito_numero', numero).limit(2);
  const { data } = await q;
  return (data || []).find((r) => r.id !== excluirId) || null;
}
const describirRemito = (r) =>
  `${fmtF(r.fecha_servicio || r.fecha)}, ${r.tipo === 'alquiler_sanitario' ? `limpieza ${r.ubicacion || ''}` : `desagote ${r.tarifa?.destino || ''}`}`.trim();

async function revisarRemitoRepetido() {
  const numero = $('#f-remito').value.trim();
  const r = await buscarRemito(numero, $('#f-contrato').value);
  if ($('#f-remito').value.trim() !== numero) return; // se siguió escribiendo
  estado.remitoRepetido = r;
  $('#aviso-remito').textContent = r ? `El remito ${numero} ya está cargado (${describirRemito(r)}). Revisar el número antes de guardar.` : '';
}

const DIAS_OSSE = 4; // tolerancia entre la fecha del OSSE y la del servicio

/** Busca si el N° OSSE ya fue cargado con otro remito para no pedir la foto otra vez. */
async function buscarOsseExistente() {
  estado.osseExistente = null;
  estado.avisos.osseFecha = '';
  mostrarAvisosArchivo();
  const numero = $('#f-osse').value.trim();
  const caja = $('.foto-slot[data-foto="osse"]');
  const aviso = $('.foto-estado', caja);
  if (!numero) { if (!estado.fotos.osse) aviso.textContent = ''; return; }
  const { data } = await sb.from('servicios')
    .select('osse_fecha, osse_foto_path, remito_numero, fecha_servicio, fecha')
    .eq('contrato_id', $('#f-contrato').value)
    .eq('osse_numero', numero)
    .order('created_at').limit(1);
  if (!data?.length) { if (!estado.fotos.osse) aviso.textContent = ''; return; }
  estado.osseExistente = data[0];
  $('#f-osse-fecha').value = data[0].osse_fecha;
  // Un mismo OSSE suele cubrir remitos de días seguidos; si está lejos de la fecha del servicio, se avisa
  const fecha = $('#f-fecha').value;
  const desde = data[0].osse_fecha || data[0].fecha_servicio || data[0].fecha;
  const dias = fecha && desde ? Math.round((new Date(fecha) - new Date(desde)) / 86_400_000) : 0;
  if (Math.abs(dias) > DIAS_OSSE) {
    estado.avisos.osseFecha = `El OSSE ${numero} ya está cargado con el remito ${data[0].remito_numero} y es del ${fmtF(desde)}, ${Math.abs(dias)} días ${dias > 0 ? 'antes' : 'después'} de este servicio. ¿Es el número correcto?`;
    mostrarAvisosArchivo();
  }
  if (!estado.fotos.osse) {
    aviso.textContent = `Certificado OSSE ${numero} ya cargado con el remito ${data[0].remito_numero}. No hace falta volver a fotografiarlo.`;
  }
}

/** Devuelve solo las rutas que ya no usa ningún otro servicio (fotos OSSE compartidas). */
async function rutasSinUso(rutas) {
  const libres = [];
  for (const r of rutas.filter(Boolean)) {
    const { count } = await sb.from('servicios').select('id', { count: 'exact', head: true })
      .or(`remito_foto_path.eq.${r},osse_foto_path.eq.${r}`);
    if (!count) libres.push(r);
  }
  return libres;
}

async function accionReciente(e) {
  const ver = e.target.closest('[data-ver]');
  const borrar = e.target.closest('[data-borrar]');
  if (ver) {
    const ventana = window.open('', '_blank'); // se abre en el click para evitar bloqueo de pop-ups
    try { ventana.location = await urlFirmada(ver.dataset.ver); }
    catch (err) { ventana.close(); toast(err.message, 'error'); }
  }
  if (e.target.closest('[data-editar]')) editarRemito(e.target.closest('[data-editar]').dataset.editar);
  if (borrar) {
    const { data: s, error: e1 } = await sb.from('servicios').select('*').eq('id', borrar.dataset.borrar).single();
    if (e1 || !s) { toast(e1 ? mensajeError(e1) : 'No se encontró el remito.', 'error'); return; }
    const fecha = s.fecha_servicio || s.fecha;
    if (mesCerrado(fecha)) { toast(avisoMesCerrado(fecha, 'eliminar remitos'), 'error'); return; }
    const enDrive = Boolean(s.drive_remito_url || s.drive_osse_url);
    const aviso = `¿Eliminar el remito ${s.remito_numero} (${fmtF(fecha)})?`
      + (enDrive && estado.driveUrl ? '\n\nTambién se manda a la papelera su copia en Drive.' : '')
      + (enDrive && !estado.driveUrl ? '\n\nLa copia en Drive no se puede borrar porque la conexión no está configurada.' : '');
    if (!confirm(aviso)) return;
    const { error } = await sb.from('servicios').delete().eq('id', s.id);
    if (error) { toast(`No se eliminó: ${mensajeError(error)}`, 'error'); return; }
    await borrarArchivos(await rutasSinUso([s.remito_foto_path, s.osse_foto_path]));
    const avisoDrive = enDrive ? await quitarDeDrive(s) : '';
    toast(`Remito ${s.remito_numero} eliminado.${avisoDrive}`, avisoDrive.includes('No se pudo') ? 'info' : 'ok');
    cargarRecientes();
  }
}

// ---------- Edición de un remito ----------
/** Escaneo o PDF elegido por el usuario (null si cancela el escáner). */
async function leerEscaneo(archivo) {
  if (archivo.type === 'application/pdf') {
    if (archivo.size > 10 * 1024 * 1024) throw new Error('El PDF pesa más de 10 MB.');
    return archivo;
  }
  return escanearDocumento(archivo);
}

async function editarRemito(id) {
  const { data: leido, error } = await sb.from('servicios').select('*, tarifa:tarifas(id, descripcion, destino)').eq('id', id).single();
  if (error || !leido) { toast(error ? mensajeError(error) : 'No se encontró el remito.', 'error'); return; }
  const s = { ...leido }; // copia fija del remito antes de editar (enlaces de Drive incluidos)
  const fechaOriginal = s.fecha_servicio || s.fecha;
  if (mesCerrado(fechaOriginal)) { toast(avisoMesCerrado(fechaOriginal, 'editar remitos'), 'error'); return; }

  const limpieza = s.tipo === 'alquiler_sanitario';
  const contrato = contratoPorId(s.contrato_id);
  const destinos = (contrato?.tarifas || []).filter((t) => t.activo && t.tipo === 'desagote_camara');
  const ubicaciones = [...new Map(estado.parque.map((p) => [normalizar(p.ubicacion), p.ubicacion])).values()].sort();
  if (limpieza && s.ubicacion && !ubicaciones.some((u) => normalizar(u) === normalizar(s.ubicacion))) ubicaciones.unshift(s.ubicacion);
  const nuevos = { remito: null, osse: null };

  const capa = document.createElement('div');
  capa.className = 'fixed inset-0 z-[55] overflow-y-auto bg-black/50 p-4';
  capa.setAttribute('role', 'dialog');
  capa.setAttribute('aria-label', `Editar remito ${s.remito_numero}`);
  const slot = (k, titulo) => `
    <div class="rounded-md border border-linea p-3">
      <p class="text-sm font-medium">${titulo}</p>
      <p data-estado="${k}" class="ayuda">Se mantiene el escaneo actual.</p>
      <div class="mt-2 flex gap-2">
        <label class="btn btn-secundario flex-1 cursor-pointer py-2 text-xs">Escanear<input type="file" accept="image/*" capture="environment" class="sr-only" data-nuevo="${k}"></label>
        <label class="btn btn-secundario flex-1 cursor-pointer py-2 text-xs">Subir archivo<input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only" data-nuevo="${k}"></label>
      </div>
    </div>`;
  capa.innerHTML = `
    <form class="tarjeta mx-auto my-6 w-full max-w-lg p-5 shadow-xl" novalidate>
      <h2 class="grupo-titulo">Editar remito</h2>
      <p class="ayuda">${limpieza ? 'Limpieza de sanitarios' : 'Desagote de cámara'}. Para cambiar el tipo de servicio, eliminarlo y cargarlo de nuevo.</p>
      <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <div>
          <label class="etiqueta" for="e-fecha">Fecha</label>
          <input id="e-fecha" type="date" class="campo" value="${esc(fechaOriginal)}">
        </div>
        <div>
          <label class="etiqueta" for="e-remito">N° de remito</label>
          <input id="e-remito" type="text" class="campo font-mono" value="${esc(s.remito_numero)}" autocomplete="off">
          <p data-aviso-remito class="ayuda text-alerta"></p>
        </div>
        ${limpieza ? `
        <div class="sm:col-span-2">
          <label class="etiqueta" for="e-ubicacion">Ubicación de los baños</label>
          <select id="e-ubicacion" class="campo">${ubicaciones.map((u) => `<option value="${esc(u)}" ${normalizar(u) === normalizar(s.ubicacion) ? 'selected' : ''}>${esc(u)}</option>`).join('')}</select>
          <div data-banos class="mt-3"></div>
        </div>` : `
        <div>
          <label class="etiqueta" for="e-destino">Destino</label>
          <select id="e-destino" class="campo">${destinos.map((t) => `<option value="${t.id}" ${t.id === s.tarifa_id ? 'selected' : ''}>${esc(t.destino || t.descripcion)}</option>`).join('')}</select>
        </div>
        <div>
          <label class="etiqueta" for="e-cantidad">Cantidad</label>
          <input id="e-cantidad" type="number" min="1" step="1" class="campo" value="${Number(s.cantidad) || 1}">
        </div>`}
        <div>
          <label class="etiqueta" for="e-osse">N° de disposición OSSE</label>
          <input id="e-osse" type="text" class="campo font-mono" value="${esc(s.osse_numero)}" autocomplete="off">
        </div>
        <div>
          <label class="etiqueta" for="e-osse-fecha">Fecha de disposición</label>
          <input id="e-osse-fecha" type="date" class="campo" value="${esc(s.osse_fecha)}">
        </div>
        <div class="sm:col-span-2">
          <label class="etiqueta" for="e-obs">Observaciones</label>
          <textarea id="e-obs" rows="2" class="campo">${esc(s.observaciones || '')}</textarea>
        </div>
        <div class="sm:col-span-2 grid gap-3 sm:grid-cols-2">
          ${slot('remito', 'Escaneo del remito')}
          ${slot('osse', 'Escaneo del OSSE')}
        </div>
      </div>
      <p data-drive class="ayuda mt-3"></p>
      <div class="mt-5 flex justify-end gap-3">
        <button type="button" data-cancelar class="btn btn-secundario">Cancelar</button>
        <button type="submit" class="btn btn-primario">Guardar cambios</button>
      </div>
    </form>`;
  document.body.append(capa);
  document.body.style.overflow = 'hidden';
  const $c = (sel) => capa.querySelector(sel);
  const cerrar = () => { capa.remove(); document.body.style.overflow = ''; };

  // Baños de la ubicación en la fecha elegida (marcados los que se limpiaron)
  const pintarBanos = (inicial) => {
    if (!limpieza) return;
    const nums = banosEn($c('#e-ubicacion').value, $c('#e-fecha').value || fechaOriginal);
    const marcados = inicial && s.banos?.length ? new Set(s.banos) : new Set(nums);
    $c('[data-banos]').innerHTML = nums.length ? `
      <p class="etiqueta">Baños limpiados</p>
      <div class="flex flex-wrap gap-2">${nums.map((n) => `
        <label class="flex min-w-[3.25rem] cursor-pointer items-center justify-center gap-1.5 rounded-md border border-linea bg-white px-3 py-2 font-mono text-sm has-[:checked]:border-azurita has-[:checked]:bg-azurita-claro">
          <input type="checkbox" value="${n}" class="accent-azurita" ${marcados.has(n) ? 'checked' : ''}>${n}
        </label>`).join('')}</div>` : '';
  };
  pintarBanos(true);
  $c('#e-ubicacion')?.addEventListener('change', () => pintarBanos(false));
  $c('#e-fecha').addEventListener('change', () => pintarBanos(false));

  let esperaE;
  $c('#e-remito').addEventListener('input', () => {
    clearTimeout(esperaE);
    esperaE = setTimeout(async () => {
      const r = await buscarRemito($c('#e-remito').value.trim(), s.contrato_id, s.id);
      $c('[data-aviso-remito]').textContent = r ? `Ya existe otro remito con ese número (${describirRemito(r)}).` : '';
    }, 400);
  });

  capa.querySelectorAll('[data-nuevo]').forEach((input) => input.addEventListener('change', async () => {
    const archivo = input.files?.[0];
    input.value = '';
    if (!archivo) return;
    try {
      const blob = await leerEscaneo(archivo);
      if (!blob) return;
      nuevos[input.dataset.nuevo] = blob;
      $c(`[data-estado="${input.dataset.nuevo}"]`).textContent = `Nuevo escaneo listo (${Math.round(blob.size / 1024)} KB). Reemplaza al actual al guardar.`;
    } catch (err) { toast(err.message, 'error'); }
  }));

  if (s.drive_subido_at) $c('[data-drive]').textContent = 'Si cambiás la fecha, el lugar, los números o un escaneo, la copia en Drive se reemplaza por la corregida.';
  $c('[data-cancelar]').addEventListener('click', cerrar);

  $c('form').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const fecha = $c('#e-fecha').value;
    const cambios = {
      fecha, fecha_servicio: fecha,
      remito_numero: $c('#e-remito').value.trim(),
      osse_numero: $c('#e-osse').value.trim(),
      osse_fecha: $c('#e-osse-fecha').value,
      observaciones: $c('#e-obs').value.trim() || null,
    };
    if (limpieza) {
      cambios.ubicacion = $c('#e-ubicacion').value || null;
      const banos = [...capa.querySelectorAll('[data-banos] input:checked')].map((c) => Number(c.value));
      if ('banos' in s) cambios.banos = banos.length ? banos : null;
      if (capa.querySelectorAll('[data-banos] input').length && !banos.length) { toast('Marcar al menos un baño limpiado.', 'error'); return; }
    } else {
      cambios.tarifa_id = $c('#e-destino').value;
      cambios.cantidad = Number($c('#e-cantidad').value);
      if (!(cambios.cantidad >= 1)) { toast('La cantidad tiene que ser 1 o más.', 'error'); return; }
    }
    const faltan = [!fecha && 'fecha', !cambios.remito_numero && 'N° de remito', !cambios.osse_numero && 'N° OSSE', !cambios.osse_fecha && 'fecha OSSE', limpieza && !cambios.ubicacion && 'ubicación'].filter(Boolean);
    if (faltan.length) { toast(`Falta completar: ${faltan.join(', ')}.`, 'error'); return; }
    if (mesCerrado(fecha)) { toast(avisoMesCerrado(fecha, 'pasar el remito a esa fecha'), 'error'); return; }
    if (cambios.remito_numero !== s.remito_numero) {
      const r = await buscarRemito(cambios.remito_numero, s.contrato_id, s.id);
      if (r && !confirm(`Ya existe otro remito ${cambios.remito_numero} (${describirRemito(r)}).\n\n¿Guardar igual?`)) return;
    }

    const boton = capa.querySelector('button[type=submit]');
    estadoBoton(boton, 'Guardando…');
    const subidas = [];
    try {
      // Escaneos nuevos: rutas nuevas, así no quedan copias viejas en la memoria del navegador
      const marca = Date.now();
      const base = `${s.contrato_id}/${fecha.slice(0, 7)}/${s.id}`;
      const ext = (b) => (b.type === 'application/pdf' ? 'pdf' : 'jpg');
      for (const k of ['remito', 'osse']) {
        if (!nuevos[k]) continue;
        const ruta = `${base}/${k}-${marca}.${ext(nuevos[k])}`;
        subidas.push(await subirArchivo(ruta, nuevos[k], { contentType: nuevos[k].type || 'image/jpeg' }));
        cambios[`${k}_foto_path`] = ruta;
      }

      // ¿Cambió algo que define el archivo en Drive?
      const destinoNuevo = limpieza ? null : destinos.find((t) => t.id === cambios.tarifa_id)?.destino;
      const tocaDrive = Boolean(s.drive_subido_at) && (
        fecha !== fechaOriginal || cambios.remito_numero !== s.remito_numero || cambios.osse_numero !== s.osse_numero
        || (limpieza ? normalizar(cambios.ubicacion) !== normalizar(s.ubicacion) : cambios.tarifa_id !== s.tarifa_id)
        || nuevos.remito || nuevos.osse);
      if (tocaDrive) Object.assign(cambios, { drive_remito_url: null, drive_osse_url: null, drive_subido_at: null });

      const { error: eUpd } = await sb.from('servicios').update(cambios).eq('id', s.id);
      if (eUpd) throw eUpd;

      // Escaneos reemplazados: se borran de la app si nadie más los usa
      const viejos = ['remito', 'osse'].filter((k) => nuevos[k]).map((k) => s[`${k}_foto_path`]);
      if (viejos.length) await borrarArchivos(await rutasSinUso(viejos));

      // Drive: la copia vieja a la papelera y la corregida arriba
      let avisoDrive = '';
      if (tocaDrive) {
        const quitado = await quitarDeDrive(s);
        if (estado.driveUrl) {
          try {
            await subirServicioADrive({ ...s, ...cambios, tarifa: limpieza ? s.tarifa : { destino: destinoNuevo } }, nuevos);
            avisoDrive = quitado.includes('No se pudo') ? quitado : ' Drive actualizado.';
          } catch {
            avisoDrive = ' Drive pendiente: se sube desde Cierre mensual.';
          }
        } else avisoDrive = quitado;
      }
      cerrar();
      toast(`Remito ${cambios.remito_numero} actualizado.${avisoDrive}`, avisoDrive.includes('No se pudo') || avisoDrive.includes('pendiente') ? 'info' : 'ok');
      cargarRecientes();
    } catch (err) {
      await borrarArchivos(subidas);
      toast(`No se guardaron los cambios: ${mensajeError(err)}`, 'error');
      estadoBoton(boton);
    }
  });
  $c('#e-fecha').focus();
}

// =====================================================================
// 2b. Parque de baños instalados (base del cobro mensual)
// =====================================================================
let parqueListo = false;
function prepararParque() {
  if (parqueListo) return;
  parqueListo = true;
  $('#p-desde').value = hoyISO();
  $('#p-contrato').addEventListener('change', () => cargarParque($('#p-contrato').value));
  // Con números cargados, la cantidad se calcula sola
  $('#p-numeros').addEventListener('input', () => {
    const cant = $('#p-cantidad');
    try {
      const nums = leerNumeros($('#p-numeros').value);
      cant.readOnly = nums.length > 0;
      if (nums.length) cant.value = String(nums.length);
    } catch { cant.readOnly = false; }
  });
  $('#form-parque').addEventListener('submit', agregarParque);
  $('#parque-lista').addEventListener('click', accionParque);
}

async function cargarParque(contratoId) {
  if (!contratoId) return;
  const { data, error } = await sb
    .from('parque_sanitarios')
    .select('*, tarifa:tarifas(descripcion, precio_unitario)')
    .eq('contrato_id', contratoId)
    .order('ubicacion')
    .order('fecha_desde');
  if (error) {
    toast(/parque_sanitarios/.test(error.message)
      ? 'Falta ejecutar sql/03-parque-sanitarios.sql en Supabase.'
      : `No se pudo leer el parque: ${error.message}`, 'error');
    return;
  }
  estado.parque = data;
  renderParque();
}

function renderParque() {
  const hoy = hoyISO();
  const activo = (p) => p.fecha_desde <= hoy && (!p.fecha_hasta || p.fecha_hasta >= hoy);
  const filas = estado.parque;

  $('#parque-lista').innerHTML = filas.length
    ? filas.map((p) => `
      <tr class="${activo(p) ? '' : 'text-tenue'}">
        <td>${esc(p.ubicacion)}</td>
        <td class="num">${p.cantidad}</td>
        <td class="font-mono text-xs">${p.numeros?.length ? esc(rangos(p.numeros)) : '<span class="font-sans text-tenue">Sin numerar</span>'}</td>
        <td class="whitespace-nowrap">${fmtF(p.fecha_desde)}</td>
        <td class="whitespace-nowrap">${p.fecha_hasta ? fmtF(p.fecha_hasta) : 'Instalado'}</td>
        <td class="whitespace-nowrap text-right">
          <button class="btn-texto" data-numerar="${p.id}">${p.numeros?.length ? 'Números' : 'Numerar'}</button>
          ${p.fecha_hasta ? '' : `<button class="btn-texto" data-retirar="${p.id}">Retirar</button>`}
          <button class="btn-texto text-alerta" data-quitar="${p.id}">Eliminar</button>
        </td>
      </tr>`).join('')
    : '<tr><td colspan="6" class="py-6 text-center text-tenue">Todavía no hay baños cargados en el parque.</td></tr>';

  const activos = filas.filter(activo);
  const banos = activos.reduce((t, p) => t + p.cantidad, 0);
  const abono = activos.reduce((t, p) => t + p.cantidad * Number(p.tarifa?.precio_unitario || 0), 0);
  $('#parque-resumen').textContent = `${banos} baños instalados hoy. Abono mensual: ${fmt$(abono)} + IVA`;

  // Ubicaciones para el formulario de limpieza y sugerencias del parque
  const ubicaciones = [...new Map(filas.map((p) => [normalizar(p.ubicacion), p.ubicacion])).values()].sort();
  $('#f-ubicacion-parque').innerHTML = ubicaciones.length
    ? ubicaciones.map((u) => `<option value="${esc(u)}">${esc(u)}</option>`).join('')
    : '<option value="">Primero cargar el parque de baños</option>';
  $('#p-ubicaciones').innerHTML = ubicaciones.map((u) => `<option value="${esc(u)}">`).join('');
  renderBanosLimpieza();
}

const diaSiguiente = (iso) => {
  const [y, m, d] = iso.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, d + 1)).toISOString().slice(0, 10);
};

/**
 * Ventana para retirar todos o algunos baños de una fila del parque.
 * Devuelve { fecha, retirados: [números] | null, cantidad } o null si se cancela.
 */
function pedirRetiro(p) {
  return new Promise((resolver) => {
    const numerados = p.numeros?.length > 0;
    const capa = document.createElement('div');
    capa.className = 'fixed inset-0 z-[60] grid place-items-center bg-black/50 p-4';
    capa.setAttribute('role', 'dialog');
    capa.setAttribute('aria-label', `Retirar baños de ${p.ubicacion}`);
    capa.innerHTML = `
      <form class="tarjeta w-full max-w-md p-5 shadow-xl" novalidate>
        <h2 class="grupo-titulo">Retirar baños</h2>
        <p class="ayuda">${esc(p.ubicacion)}: ${p.cantidad} baños instalados${numerados ? ` (N° ${esc(rangos(p.numeros))})` : ''}.</p>
        <div class="mt-4">
          <label class="etiqueta" for="r-fecha">Fecha de retiro</label>
          <input id="r-fecha" type="date" class="campo" value="${hoyISO()}" min="${p.fecha_desde}" required>
          <p class="ayuda">Los baños retirados se cobran hasta ese día inclusive.</p>
        </div>
        ${numerados ? `
        <div class="mt-4">
          <div class="flex items-center justify-between gap-3">
            <p class="etiqueta mb-0">Baños que se retiran</p>
            <button type="button" data-todos class="btn-texto px-0">Marcar todos</button>
          </div>
          <div class="mt-2 flex flex-wrap gap-2">
            ${p.numeros.map((n) => `
            <label class="flex min-w-[3.25rem] cursor-pointer items-center justify-center gap-1.5 rounded-md border border-linea bg-white px-3 py-2 font-mono text-sm has-[:checked]:border-alerta has-[:checked]:bg-alerta/10">
              <input type="checkbox" value="${n}" class="accent-alerta">${n}
            </label>`).join('')}
          </div>
        </div>` : `
        <div class="mt-4">
          <label class="etiqueta" for="r-cantidad">Cantidad de baños a retirar</label>
          <input id="r-cantidad" type="number" min="1" max="${p.cantidad}" step="1" value="${p.cantidad}" inputmode="numeric" class="campo">
        </div>`}
        <p data-resumen class="mt-4 rounded-md bg-papel p-3 text-sm"></p>
        <div class="mt-5 flex justify-end gap-3">
          <button type="button" data-cancelar class="btn btn-secundario">Cancelar</button>
          <button type="submit" class="btn btn-primario">Confirmar retiro</button>
        </div>
      </form>`;
    document.body.append(capa);
    const form = capa.querySelector('form');
    const resumen = capa.querySelector('[data-resumen]');

    const leer = () => {
      const fecha = capa.querySelector('#r-fecha').value;
      const retirados = numerados ? [...capa.querySelectorAll('input[type=checkbox]:checked')].map((c) => Number(c.value)) : null;
      const cantidad = numerados ? retirados.length : Number(capa.querySelector('#r-cantidad').value);
      return { fecha, retirados, cantidad };
    };
    const actualizar = () => {
      const { fecha, retirados, cantidad } = leer();
      const quedan = p.cantidad - cantidad;
      if (!(cantidad >= 1 && cantidad <= p.cantidad)) {
        resumen.textContent = numerados ? 'Marcar los baños que se retiran.' : `Indicar entre 1 y ${p.cantidad} baños.`;
        return;
      }
      const cuales = retirados ? ` (N° ${rangos(retirados)})` : '';
      resumen.innerHTML = quedan
        ? `Se ${cantidad === 1 ? 'retira 1 baño' : `retiran ${cantidad} baños`}${esc(cuales)} el ${fmtF(fecha)}. <b>Quedan ${quedan}</b> en ${esc(p.ubicacion)} desde el ${fmtF(diaSiguiente(fecha))}.`
        : `Se retiran <b>todos</b> los baños de ${esc(p.ubicacion)} el ${fmtF(fecha)}.`;
    };
    const cerrar = (valor) => { capa.remove(); resolver(valor); };

    form.addEventListener('input', actualizar);
    capa.querySelector('[data-cancelar]').addEventListener('click', () => cerrar(null));
    capa.addEventListener('click', (e) => { if (e.target === capa) cerrar(null); });
    capa.querySelector('[data-todos]')?.addEventListener('click', (e) => {
      const cajas = [...capa.querySelectorAll('input[type=checkbox]')];
      const todas = cajas.every((c) => c.checked);
      cajas.forEach((c) => { c.checked = !todas; });
      e.target.textContent = todas ? 'Marcar todos' : 'Desmarcar todos';
      actualizar();
    });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const pedido = leer();
      if (!pedido.fecha) { toast('Indicar la fecha de retiro.', 'error'); return; }
      if (pedido.fecha < p.fecha_desde) { toast('La fecha de retiro no puede ser anterior a la instalación.', 'error'); return; }
      if (!(pedido.cantidad >= 1 && pedido.cantidad <= p.cantidad)) {
        toast(numerados ? 'Marcar al menos un baño.' : `La cantidad tiene que estar entre 1 y ${p.cantidad}.`, 'error');
        return;
      }
      cerrar(pedido);
    });
    actualizar();
    capa.querySelector('#r-fecha').focus();
  });
}

/**
 * Registra el retiro. Si se retiran todos, la fila se cierra en la fecha.
 * Si se retiran algunos, la fila se cierra en la fecha (se cobra completa hasta ese día)
 * y se crea una fila nueva con los que quedan desde el día siguiente.
 */
async function registrarRetiro(p, { fecha, retirados, cantidad }) {
  const quedan = p.cantidad - cantidad;
  let nuevaId = null;
  if (quedan > 0) {
    const fila = {
      contrato_id: p.contrato_id, tarifa_id: p.tarifa_id, ubicacion: p.ubicacion,
      cantidad: quedan, fecha_desde: diaSiguiente(fecha), fecha_hasta: null,
    };
    if (p.numeros?.length) fila.numeros = p.numeros.filter((n) => !retirados.includes(n));
    const { data, error } = await sb.from('parque_sanitarios').insert(fila).select('id').single();
    if (error) throw error;
    nuevaId = data?.id;
  }
  const { error } = await sb.from('parque_sanitarios').update({ fecha_hasta: fecha }).eq('id', p.id);
  if (error) {
    if (nuevaId) await sb.from('parque_sanitarios').delete().eq('id', nuevaId); // deshace la fila nueva
    throw error;
  }
  toast(quedan
    ? `Retiro registrado: ${cantidad} ${cantidad === 1 ? 'baño' : 'baños'}${retirados ? ` (N° ${rangos(retirados)})` : ''}. Quedan ${quedan} en ${p.ubicacion}.`
    : `Retiro registrado: todos los baños de ${p.ubicacion}.`, 'ok');
}

/** Un mismo baño no puede estar en dos filas del parque en fechas que se superponen. */
function conflictoNumeros(nums, desde, hasta, excluirId) {
  const fin = hasta || '9999-12-31';
  for (const p of estado.parque) {
    if (p.id === excluirId || !p.numeros?.length) continue;
    if (p.fecha_desde <= fin && desde <= (p.fecha_hasta || '9999-12-31')) {
      const rep = nums.filter((n) => p.numeros.includes(n));
      if (rep.length) return `${rep.length === 1 ? 'El baño N°' : 'Los baños N°'} ${rangos(rep)} ya ${rep.length === 1 ? 'está' : 'están'} en ${p.ubicacion} en esas fechas.`;
    }
  }
  return null;
}

async function agregarParque(e) {
  e.preventDefault();
  const contrato = contratoPorId($('#p-contrato').value);
  const tarifa = tarifaSanitario(contrato);
  const fila = {
    contrato_id: contrato?.id,
    tarifa_id: tarifa?.id,
    ubicacion: $('#p-ubicacion').value.trim(),
    cantidad: Number($('#p-cantidad').value),
    fecha_desde: $('#p-desde').value,
    fecha_hasta: $('#p-hasta').value || null,
  };
  try {
    const nums = leerNumeros($('#p-numeros').value);
    if (nums.length) { fila.numeros = nums; fila.cantidad = nums.length; }
  } catch (err) { toast(err.message, 'error'); return; }
  if (!tarifa) { toast('El contrato no tiene tarifa de alquiler de sanitarios.', 'error'); return; }
  if (!fila.ubicacion || !(fila.cantidad >= 1) || !fila.fecha_desde) {
    toast('Completar ubicación, cantidad de baños y fecha de instalación.', 'error'); return;
  }
  if (fila.fecha_hasta && fila.fecha_hasta < fila.fecha_desde) {
    toast('La fecha de retiro no puede ser anterior a la de instalación.', 'error'); return;
  }
  const cerradoAlta = rangoTocaMesCerrado(fila.fecha_desde, fila.fecha_hasta);
  if (cerradoAlta) { toast(avisoMesCerrado(`${cerradoAlta}-01`, 'agregar baños en esas fechas'), 'error'); return; }
  if (fila.numeros) {
    const choque = conflictoNumeros(fila.numeros, fila.fecha_desde, fila.fecha_hasta, null);
    if (choque) { toast(choque, 'error'); return; }
  }
  // Reutiliza la forma exacta de una ubicación existente (evita "KM 22" vs "km22 ")
  const existente = estado.parque.find((p) => normalizar(p.ubicacion) === normalizar(fila.ubicacion));
  if (existente) fila.ubicacion = existente.ubicacion;

  const boton = $('#btn-parque');
  estadoBoton(boton, 'Guardando…');
  const { error } = await sb.from('parque_sanitarios').insert(fila);
  estadoBoton(boton);
  if (error) {
    toast(/numeros/.test(error.message) ? 'Falta ejecutar en Supabase el SQL 06 (números de baños).' : `No se pudo guardar: ${error.message}`, 'error');
    return;
  }
  toast(`${fila.cantidad} baño(s) agregados en ${fila.ubicacion}${fila.numeros ? ` (N° ${rangos(fila.numeros)})` : ''}.`, 'ok');
  $('#p-ubicacion').value = '';
  $('#p-numeros').value = '';
  $('#p-cantidad').readOnly = false;
  $('#p-cantidad').value = '1';
  $('#p-hasta').value = '';
  cargarParque(contrato.id);
}

async function accionParque(e) {
  const retirar = e.target.closest('[data-retirar]');
  const quitar = e.target.closest('[data-quitar]');
  const numerar = e.target.closest('[data-numerar]');
  if (numerar) {
    const p = estado.parque.find((x) => x.id === numerar.dataset.numerar);
    const texto = prompt(`Números de los ${p.cantidad} baños de ${p.ubicacion} (ej.: 1-5, 8, 12):`, p.numeros?.length ? rangos(p.numeros).replace(/–/g, '-') : '');
    if (texto === null) return;
    let nums;
    try { nums = leerNumeros(texto); } catch (err) { toast(err.message, 'error'); return; }
    if (nums.length !== p.cantidad) {
      toast(`Hay que cargar ${p.cantidad} números (escribiste ${nums.length}). Si cambió la cantidad de baños, usar Retirar y agregar una fila nueva.`, 'error');
      return;
    }
    const choque = conflictoNumeros(nums, p.fecha_desde, p.fecha_hasta, p.id);
    if (choque) { toast(choque, 'error'); return; }
    const { error } = await sb.from('parque_sanitarios').update({ numeros: nums }).eq('id', p.id);
    if (error) { toast(/numeros/.test(error.message) ? 'Falta ejecutar en Supabase el SQL 06 (números de baños).' : error.message, 'error'); return; }
    toast(`Baños de ${p.ubicacion}: N° ${rangos(nums)}.`, 'ok');
    cargarParque($('#p-contrato').value);
    return;
  }
  if (retirar) {
    const p = estado.parque.find((x) => x.id === retirar.dataset.retirar);
    const pedido = await pedirRetiro(p);
    if (!pedido) return;
    // El retiro cambia el cobro desde el día siguiente: no puede caer antes de un mes cerrado
    const cerradoRet = rangoTocaMesCerrado(diaSiguiente(pedido.fecha), null);
    if (cerradoRet) { toast(avisoMesCerrado(`${cerradoRet}-01`, 'registrar un retiro con esa fecha'), 'error'); return; }
    try {
      await registrarRetiro(p, pedido);
    } catch (err) {
      toast(`No se pudo registrar el retiro: ${err.message}`, 'error');
      return;
    }
  }
  if (quitar) {
    const pq = estado.parque.find((x) => x.id === quitar.dataset.quitar);
    const cerradoQ = pq && rangoTocaMesCerrado(pq.fecha_desde, pq.fecha_hasta);
    if (cerradoQ) { toast(`Esta fila se cobró en ${nombreMes(`${cerradoQ}-01`)}, que ya está certificado. Usar "Retirar" en lugar de eliminar.`, 'error'); return; }
    if (!confirm('¿Eliminar esta fila del parque? Usar "Retirar" si los baños se sacaron: eliminar borra también su historial de cobro.')) return;
    const { error } = await sb.from('parque_sanitarios').delete().eq('id', quitar.dataset.quitar);
    if (error) { toast(error.message, 'error'); return; }
    toast('Fila eliminada.', 'ok');
  }
  if (retirar || quitar) cargarParque($('#p-contrato').value);
}

// =====================================================================
// 3. Cierre mensual
// =====================================================================
let cierreListo = false;
function prepararCierre() {
  if (cierreListo) return;
  cierreListo = true;
  const hoy = new Date();
  $('#c-mes').innerHTML = MESES.map((m, i) => `<option value="${i + 1}">${m}</option>`).join('');
  $('#c-mes').value = String(hoy.getMonth() + 1);
  $('#c-anio').value = String(hoy.getFullYear());
  $('#form-cierre').addEventListener('submit', (e) => { e.preventDefault(); calcularCierreUI(); });
  $('#cierre-resultado').addEventListener('click', (e) => {
    if (e.target.closest('#btn-borrador')) generarPDF(true);
    if (e.target.closest('#btn-emitir')) generarPDF(false);
    if (e.target.closest('#btn-zip')) descargarRespaldo();
    if (e.target.closest('#btn-sync')) sincronizarDrive();
    if (e.target.closest('#btn-revisar')) sincronizarDrive({ todo: true });
    if (e.target.closest('#btn-reabrir')) reabrirMes();
  });
}

async function calcularCierreUI() {
  const contrato = contratoPorId($('#c-contrato').value);
  const anio = Number($('#c-anio').value);
  const mes = Number($('#c-mes').value);
  if (!contrato || !anio) { toast('Elegir contrato y año.', 'error'); return; }

  const boton = $('#btn-calcular');
  estadoBoton(boton, 'Agrupando…');
  try {
    const { inicio, fin } = rangoMes(anio, mes);
    const [servicios, parque, certificados] = await Promise.all([
      sb.from('servicios')
        .select('*, tarifa:tarifas(descripcion, destino, unidad, precio_unitario)')
        .eq('contrato_id', contrato.id)
        .gte('fecha_servicio', inicio)
        .lte('fecha_servicio', fin),
      sb.from('parque_sanitarios')
        .select('*, tarifa:tarifas(descripcion, precio_unitario)')
        .eq('contrato_id', contrato.id)
        .lte('fecha_desde', fin)
        .or(`fecha_hasta.is.null,fecha_hasta.gte.${inicio}`),
      sb.from('certificados').select('*').eq('contrato_id', contrato.id),
    ]);
    if (servicios.error) throw servicios.error;
    if (parque.error) throw parque.error;
    if (certificados.error) throw certificados.error;

    const cierre = calcularCierre({ servicios: servicios.data, parque: parque.data, anio, mes, iva: CONFIG.IVA });
    const existente = certificados.data.find((c) => c.anio === anio && c.mes === mes);
    const numero = existente?.numero ?? Math.max(0, ...certificados.data.map((c) => c.numero)) + 1;
    const control = controlFinanciero({
      montoContrato: Number(contrato.monto_total),
      historicos: certificados.data,
      anio, mes, numeroActual: numero, subtotalActual: cierre.subtotal,
    });

    const mismoMes = estado.cierre && estado.cierre.anio === anio && estado.cierre.mes === mes && estado.cierre.contrato.id === contrato.id;
    if (!mismoMes) estado.respaldoSugerido = '';
    estado.cierre = { contrato, anio, mes, cierre, control, numero, existente };
    renderCierre();
  } catch (err) {
    toast(`No se pudo agrupar el mes: ${err.message}`, 'error');
  } finally {
    estadoBoton(boton);
  }
}

/** Reabre un mes emitido para poder corregir remitos. Se vuelve a cerrar al emitir. */
async function reabrirMes() {
  const c = estado.cierre;
  if (!c?.existente) return;
  const nombre = `${MESES[c.mes - 1]} ${c.anio}`;
  if (!confirm(`¿Reabrir ${nombre}?\n\nSe van a poder agregar, editar y eliminar remitos de ese mes. Después de corregir, hay que volver a emitir el certificado para cerrarlo.`)) return;
  const { error } = await sb.from('certificados').update({ reabierto_at: new Date().toISOString() }).eq('id', c.existente.id);
  if (error) {
    toast(/reabierto_at/.test(error.message) ? 'Falta ejecutar en Supabase el SQL 07 (cierre de meses).' : mensajeError(error), 'error');
    return;
  }
  await cargarMesesCerrados();
  toast(`${nombre} reabierto.`, 'ok');
  await calcularCierreUI();
  cargarRecientes();
}

function renderCierre() {
  const { contrato, cierre, control, numero, existente, anio, mes } = estado.cierre;
  const n = String(numero).padStart(3, '0');
  const vacio = !cierre.respaldo.length;

  const filasAlq = cierre.alquiler.map((r) => `
    <tr><td>${esc(r.ubicacion)}<div class="text-xs text-tenue">${r.numeros ? `Baños N° ${esc(rangos(r.numeros))}` : esc(r.descripcion)}</div></td>
      <td class="whitespace-nowrap">${fmtF(r.desde)} al ${fmtF(r.hasta)}</td>
      <td class="num">${r.dias}</td><td class="num">${r.cantidad}</td><td class="num">${r.limpiezas}</td>
      <td class="num">${fmt$(r.precio)}</td><td class="num">${r.completo ? '1' : `${r.dias}/${cierre.diasMes}`}</td>
      <td class="num">${fmt$(r.importe)}</td></tr>`).join('')
    || '<tr><td colspan="8" class="text-center text-tenue">No hay baños en el parque para este período. Cargarlos en la pestaña Parque de baños.</td></tr>';

  const avisoSinParque = cierre.limpiezasSinParque.length
    ? `<p class="mt-2 rounded-md bg-papel p-3 text-xs text-alerta">Hay ${cierre.limpiezasSinParque.length} limpiezas en ubicaciones que no están en el parque (${[...new Set(cierre.limpiezasSinParque.map((l) => l.ubicacion || 'sin ubicación'))].map(esc).join(', ')}). Figuran en el respaldo pero no suman baños al cobro.</p>`
    : '';

  const filasDes = cierre.desagote.map((r) => `
    <tr><td class="whitespace-nowrap">${fmtF(r.fecha)}</td>
      <td>${esc(r.descripcion)}${r.ubicacion ? `<div class="text-xs text-tenue">${esc(r.ubicacion)}</div>` : ''}</td>
      <td>${esc(r.destino)}</td><td class="num">${r.cantidad}</td>
      <td class="num">${fmt$(r.precio)}</td><td class="num">${fmt$(r.importe)}</td></tr>`).join('')
    || '<tr><td colspan="6" class="text-center text-tenue">Sin desagotes en el período.</td></tr>';

  const enlaceDoc = (url, texto) => (url
    ? `<a class="font-mono text-azurita underline-offset-2 hover:underline" href="${esc(url)}" target="_blank" rel="noopener">${esc(texto)}</a>`
    : `<span class="font-mono">${esc(texto)}</span>`);
  const filasResp = cierre.respaldo.map((r) => `
    <tr><td>${esc(r.detalle)}</td><td class="whitespace-nowrap">${enlaceDoc(r.driveRemito, r.remito)}</td><td>${fmtF(r.fechaRemito)}</td>
      <td class="whitespace-nowrap">${enlaceDoc(r.driveOsse, r.osse)}</td><td>${fmtF(r.fechaOsse)}</td></tr>`).join('')
    || '<tr><td colspan="5" class="text-center text-tenue">Sin remitos en el período.</td></tr>';
  const enDrive = cierre.respaldo.filter((r) => r.driveRemito).length;
  const faltanDrive = cierre.respaldo.length - enDrive;
  const enlaceCarpeta = existente?.respaldo_url || estado.respaldoSugerido || '';

  const filasHist = control.filas.map((f) => `
    <tr class="${f.actual ? 'subtotal' : ''}"><td>N° ${String(f.numero).padStart(3, '0')}${f.actual ? ' (este)' : ''}</td>
      <td>${MESES[f.mes - 1]} ${f.anio}</td><td class="num">${fmt$(f.monto)}</td>
      <td class="num">${fmt$(f.acumulado)}</td><td class="num">${fmtPct(f.porcentaje)}</td></tr>`).join('');

  const pct = Math.max(0, Math.min(100, control.porcentaje));

  $('#cierre-resultado').innerHTML = `
    <div class="mx-auto max-w-[860px] rounded-lg border border-linea bg-white shadow-[0_1px_0_#DCE2E9,0_12px_32px_-18px_rgba(23,33,43,.35)]">
      <div class="flex flex-wrap items-end justify-between gap-3 border-b-[3px] border-bosque px-5 py-5 sm:px-8">
        <div>
          <p class="text-sm text-tenue">${esc(contrato.cliente.razon_social)}, ${esc(contrato.cliente.proyecto || '')}</p>
          <h2 class="titulo-marca text-[30px] text-bosque">Certificado N° ${n}, ${MESES[mes - 1]} ${anio}</h2>
          <p class="text-sm text-tenue">Contrato ${esc(contrato.numero)}. ${existente ? `Emitido el ${fmtF(existente.emitido_at)}; al emitir de nuevo se reemplaza.` : 'Aún no emitido.'}</p>
        </div>
        <div class="text-right">
          <p class="text-sm text-tenue">Total con IVA</p>
          <p class="text-2xl font-bold tabular-nums text-bosque">${fmt$(cierre.total)}</p>
        </div>
      </div>

      ${existente ? (existente.reabierto_at ? `
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-linea bg-terracota/10 px-5 py-3 sm:px-8">
        <p class="text-sm"><b class="text-bosque">Mes reabierto</b> el ${fmtF(existente.reabierto_at)}: se pueden corregir remitos. Al volver a emitir el certificado, el mes se cierra otra vez.</p>
      </div>` : `
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-linea bg-azurita-claro px-5 py-3 sm:px-8">
        <p class="text-sm"><b class="text-bosque">Mes cerrado.</b> El certificado ya fue emitido: no se pueden agregar, editar ni eliminar remitos de este mes.</p>
        <button id="btn-reabrir" type="button" class="btn btn-secundario py-2">Reabrir mes</button>
      </div>`) : ''}

      <div class="space-y-8 px-5 py-6 sm:px-8">
        ${vacio ? '<p class="rounded-md bg-papel p-4 text-sm text-tenue">No hay servicios cargados para este período. Se puede emitir igual un certificado en cero, pero conviene revisar la carga diaria.</p>' : ''}

        <div>
          <h3 class="titulo-marca mb-2 text-lg text-bosque">1. Alquiler de sanitarios portátiles</h3>
          <div class="overflow-x-auto"><table class="tabla">
            <thead><tr><th>Ubicación</th><th>Período instalado</th><th class="num">Días</th><th class="num">Baños</th><th class="num">Limpiezas</th><th class="num">Precio mensual</th><th class="num">Factor</th><th class="num">Importe</th></tr></thead>
            <tbody>${filasAlq}<tr class="subtotal"><td colspan="7" class="text-right">Subtotal (${cierre.totalBanos} baños)</td><td class="num">${fmt$(cierre.subtotalAlquiler)}</td></tr></tbody>
          </table></div>${avisoSinParque}
        </div>

        <div>
          <h3 class="titulo-marca mb-2 text-lg text-bosque">2. Desagote de cámaras</h3>
          <div class="overflow-x-auto"><table class="tabla">
            <thead><tr><th>Fecha</th><th>Detalle</th><th>Destino</th><th class="num">Cant.</th><th class="num">Precio por evento</th><th class="num">Importe</th></tr></thead>
            <tbody>${filasDes}<tr class="subtotal"><td colspan="5" class="text-right">Subtotal</td><td class="num">${fmt$(cierre.subtotalDesagote)}</td></tr></tbody>
          </table></div>
        </div>

        <div>
          <h3 class="titulo-marca mb-2 text-lg text-bosque">3. Respaldo documental</h3>
          <div class="overflow-x-auto"><table class="tabla">
            <thead><tr><th>Detalle</th><th>N° remito</th><th>Fecha</th><th>N° disp. final</th><th>Fecha</th></tr></thead>
            <tbody>${filasResp}</tbody>
          </table></div>

          <div class="mt-4 rounded-[8px] border border-linea bg-papel p-4">
            <p class="text-sm font-semibold text-bosque">Escaneos en Drive: ${enDrive} de ${cierre.respaldo.length} remitos${faltanDrive ? ` (faltan ${faltanDrive})` : ''}</p>
            <p class="ayuda">${estado.driveUrl
              ? 'Los números de remito y OSSE con enlace ya están en Drive. “Subir pendientes” copia los que faltan y trae el enlace de la carpeta del mes.'
              : 'La conexión con Drive no está configurada (pestaña Drive). Mientras tanto se puede descargar el respaldo en un ZIP con las mismas carpetas y subirlo a mano.'}</p>
            <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end">
              ${estado.driveUrl ? `<button id="btn-sync" type="button" class="btn btn-secundario" ${faltanDrive || !enlaceCarpeta ? '' : 'disabled'}>${faltanDrive ? `Subir pendientes a Drive (${faltanDrive})` : (enlaceCarpeta ? 'Todo en Drive' : 'Obtener enlace de la carpeta')}</button>` : ''}
              <button id="btn-zip" type="button" class="btn btn-secundario" ${cierre.respaldo.length ? '' : 'disabled'}>Descargar respaldo (.zip)</button>
              <div class="flex-1">
                <label class="etiqueta" for="c-drive">Enlace de la carpeta del mes</label>
                <input id="c-drive" type="url" class="campo" placeholder="https://drive.google.com/drive/folders/…" value="${esc(enlaceCarpeta)}">
              </div>
            </div>
            <p id="progreso-zip" class="ayuda" aria-live="polite"></p>
            ${estado.driveUrl && enDrive ? `<p class="ayuda mt-2"><button id="btn-revisar" type="button" class="btn-texto px-0">Rehacer el mes en Drive (PDF)</button>: vuelve a subir cada remito y OSSE del mes como PDF en su carpeta del día y manda a la papelera las copias anteriores. No duplica lo que ya está. Conviene hacerlo con wifi.</p>` : ''}
          </div>
        </div>

        <div>
          <h3 class="titulo-marca mb-2 text-lg text-bosque">4. Control financiero del contrato</h3>
          <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
            <div><dt class="text-tenue">Monto del contrato</dt><dd class="font-semibold tabular-nums">${fmt$(control.montoContrato)}</dd></div>
            <div><dt class="text-tenue">Acumulado</dt><dd class="font-semibold tabular-nums">${fmt$(control.acumulado)}</dd></div>
            <div><dt class="text-tenue">Saldo disponible</dt><dd class="font-semibold tabular-nums ${control.excedido ? 'text-alerta' : ''}">${fmt$(control.saldo)}</dd></div>
            <div><dt class="text-tenue">Consumido</dt><dd class="font-semibold tabular-nums">${fmtPct(control.porcentaje)}</dd></div>
          </dl>
          <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-papel" role="progressbar" aria-valuenow="${pct.toFixed(0)}" aria-valuemin="0" aria-valuemax="100">
            <div class="h-full ${control.excedido ? 'bg-alerta' : 'bg-azurita'}" style="width:${pct}%"></div>
          </div>
          ${control.montoContrato === 0 ? '<p class="ayuda">El contrato tiene monto 0: cargar el monto real en la tabla contratos.</p>' : ''}
          <div class="mt-4 overflow-x-auto"><table class="tabla">
            <thead><tr><th>Certificado</th><th>Período</th><th class="num">Monto</th><th class="num">Acumulado</th><th class="num">% del contrato</th></tr></thead>
            <tbody>${filasHist}</tbody>
          </table></div>
        </div>

        <div class="ml-auto max-w-sm">
          <h3 class="titulo-marca mb-2 text-lg text-bosque">5. Resumen de certificación</h3>
          <table class="tabla">
            <tbody>
              <tr><td>Alquiler de sanitarios</td><td class="num">${fmt$(cierre.subtotalAlquiler)}</td></tr>
              <tr><td>Desagote de cámaras</td><td class="num">${fmt$(cierre.subtotalDesagote)}</td></tr>
              <tr><td class="font-semibold">Subtotal neto</td><td class="num font-semibold">${fmt$(cierre.subtotal)}</td></tr>
              <tr><td>IVA ${Math.round(CONFIG.IVA * 100)} %</td><td class="num">${fmt$(cierre.montoIva)}</td></tr>
              <tr class="subtotal"><td>Total con IVA</td><td class="num text-azurita">${fmt$(cierre.total)}</td></tr>
            </tbody>
          </table>
        </div>

      </div>

      <div class="flex flex-col gap-3 border-t border-linea bg-papel px-5 py-4 sm:flex-row sm:items-center sm:justify-end sm:px-8">
        ${existente ? '' : '<p class="mr-auto text-xs text-tenue">Al emitir, el mes queda cerrado: sus remitos ya no se pueden modificar salvo que se lo reabra.</p>'}
        <p id="progreso-pdf" class="mr-auto text-sm text-tenue" aria-live="polite"></p>
        <button id="btn-borrador" class="btn btn-secundario">Ver borrador PDF</button>
        <button id="btn-emitir" class="btn btn-primario">${existente ? `Reemitir certificado N° ${n}` : `Emitir certificado N° ${n}`}</button>
      </div>
    </div>`;
}

// ---------- Fuentes de marca CAMCA para el PDF ----------
let fuentesListas = null; // promesa compartida: se cargan una sola vez por sesión
function cargarFuentesMarca() {
  if (fuentesListas) return fuentesListas;
  const archivos = ['BigShoulders-700', 'BigShoulders-800', 'Inter-400', 'Inter-600', 'Inter-700', 'JetBrainsMono-400', 'JetBrainsMono-500'];
  fuentesListas = (async () => {
    try {
      const datos = await Promise.all(archivos.map(async (n) => {
        const r = await fetch(`./assets/fuentes/${n}.ttf`);
        if (!r.ok) throw new Error(n);
        const b64 = (await blobADataURL(await r.blob())).split(',')[1];
        return [`${n}.ttf`, b64];
      }));
      const pm = window.pdfMake;
      pm.vfs = { ...(pm.vfs || {}), ...Object.fromEntries(datos) };
      pm.fonts = {
        Roboto: { normal: 'Roboto-Regular.ttf', bold: 'Roboto-Medium.ttf', italics: 'Roboto-Italic.ttf', bolditalics: 'Roboto-MediumItalic.ttf' },
        Inter: { normal: 'Inter-400.ttf', bold: 'Inter-700.ttf', italics: 'Inter-400.ttf', bolditalics: 'Inter-700.ttf' },
        InterSemi: { normal: 'Inter-600.ttf', bold: 'Inter-700.ttf', italics: 'Inter-600.ttf', bolditalics: 'Inter-700.ttf' },
        BigShoulders: { normal: 'BigShoulders-700.ttf', bold: 'BigShoulders-800.ttf', italics: 'BigShoulders-700.ttf', bolditalics: 'BigShoulders-800.ttf' },
        Mono: { normal: 'JetBrainsMono-400.ttf', bold: 'JetBrainsMono-500.ttf', italics: 'JetBrainsMono-400.ttf', bolditalics: 'JetBrainsMono-500.ttf' },
      };
      return true;
    } catch (e) {
      console.warn('Fuentes de marca no disponibles, se usa Roboto:', e.message);
      fuentesListas = null; // permite reintentar en el próximo PDF
      return false;
    }
  })();
  return fuentesListas;
}

// =====================================================================
// 4. Google Drive: copia directa de cada escaneo
//    La app manda cada archivo a un script de Google (drive/Codigo.gs) que
//    corre con la cuenta de CAMCA y lo guarda en Mes / Servicio / Día.
// =====================================================================
const SERVICIO_DRIVE = { alquiler_sanitario: 'Limpieza de sanitarios', desagote_camara: 'Desagote de cámaras' };

async function cargarAjustesDrive() {
  const { data, error } = await sb.from('ajustes').select('valor').eq('clave', 'drive_url').maybeSingle();
  if (error) { console.warn('Ajustes:', error.message); return; }
  estado.driveUrl = data?.valor || '';
  $('#d-url').value = estado.driveUrl;
  $('#d-estado').textContent = estado.driveUrl ? 'Conexión configurada.' : 'Sin conexión: los escaneos quedan solo en la app.';
}

let driveListo = false;
function prepararDrive() {
  if (driveListo) return;
  driveListo = true;
  $('#form-drive').addEventListener('submit', async (e) => {
    e.preventDefault();
    const url = $('#d-url').value.trim();
    const est = $('#d-estado');
    if (!/^https:\/\/script\.google\.com\/macros\/s\/[\w-]+\/exec$/.test(url)) {
      est.textContent = 'La dirección tiene que empezar con https://script.google.com/macros/s/ y terminar en /exec.';
      return;
    }
    const boton = $('#btn-drive');
    estadoBoton(boton, 'Probando…');
    try {
      const r = await llamarDrive({ accion: 'probar' }, url);
      const { error } = await sb.from('ajustes').upsert({ clave: 'drive_url', valor: url, updated_at: new Date().toISOString() });
      if (error) throw new Error(/ajustes/.test(error.message) ? 'falta ejecutar en Supabase el SQL 04.' : error.message);
      estado.driveUrl = url;
      est.innerHTML = `Conectado. <a class="btn-texto px-0" href="${esc(r.url)}" target="_blank" rel="noopener">Abrir la carpeta en Drive</a>`;
      toast('Conexión con Drive guardada.', 'ok');
    } catch (err) {
      est.textContent = `No se pudo conectar: ${err.message}`;
    } finally {
      estadoBoton(boton);
    }
  });
}

/** Envía un pedido al puente de Drive con la sesión del usuario. */
async function llamarDrive(datos, url = estado.driveUrl) {
  if (!url) throw new Error('La conexión con Drive no está configurada (pestaña Drive).');
  const { data: { session } } = await sb.auth.getSession();
  if (!session) throw new Error('La sesión venció. Volver a ingresar.');
  let r;
  try {
    r = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain;charset=utf-8' }, // evita la consulta previa que Google no acepta
      body: JSON.stringify({ ...datos, token: session.access_token, apikey: CONFIG.SUPABASE_ANON_KEY }),
    });
  } catch {
    throw new Error('No hay respuesta del puente de Drive. Revisar la dirección y que esté publicado para "Cualquier usuario".');
  }
  let json;
  try { json = await r.json(); } catch { throw new Error('El puente de Drive respondió algo inesperado. Revisar que la dirección termine en /exec.'); }
  if (!json.ok) throw new Error(json.error || 'Error en Drive.');
  return json;
}

const base64DeBlob = async (blob) => (await blobADataURL(blob)).split(',')[1];
async function blobDeRuta(ruta) {
  const r = await fetch(await urlFirmada(ruta, 300));
  if (!r.ok) throw new Error(`No se pudo leer ${ruta} (${r.status}).`);
  return r.blob();
}

/**
 * Sube el remito y el OSSE de un servicio a Drive, cada uno como PDF, y guarda los enlaces.
 * blobs: { remito, osse } si están en memoria; si no, se leen de Storage.
 * cache: Map ruta -> PDF, para no convertir dos veces el mismo OSSE en una revisión del mes.
 */
async function subirServicioADrive(s, blobs = {}, cache = null) {
  const dia = s.fecha_servicio || s.fecha;
  const servicio = SERVICIO_DRIVE[s.tipo];
  const lugar = s.tipo === 'desagote_camara' ? (s.tarifa?.destino || 'Sin destino') : (s.ubicacion || 'Sin ubicación');
  const base = { accion: 'subir', mes: dia.slice(0, 7), servicio, dia, mime: 'application/pdf' };
  const comoPDF = async (ruta, enMemoria) => {
    if (cache?.has(ruta)) return cache.get(ruta);
    const pdf = await aPDF(enMemoria || await blobDeRuta(ruta));
    cache?.set(ruta, pdf);
    return pdf;
  };

  const remito = await llamarDrive({
    ...base,
    nombre: `Remito ${nombreSeguro(s.remito_numero)} - ${nombreSeguro(lugar)}.pdf`,
    base64: await base64DeBlob(await comoPDF(s.remito_foto_path, blobs.remito)),
  });
  const osse = await llamarDrive({
    ...base,
    nombre: `OSSE ${nombreSeguro(s.osse_numero)}.pdf`,
    base64: await base64DeBlob(await comoPDF(s.osse_foto_path, blobs.osse)),
  });
  const { error } = await sb.from('servicios').update({
    drive_remito_url: remito.url, drive_osse_url: osse.url, drive_subido_at: new Date().toISOString(),
  }).eq('id', s.id);
  if (error) throw error;
  return { remito: remito.url, osse: osse.url };
}

const idDeDrive = (url) => String(url || '').match(/\/d\/([\w-]+)|[?&]id=([\w-]+)/)?.slice(1).find(Boolean) || null;

/**
 * Manda a la papelera de Drive la copia de un remito ya eliminado o corregido.
 * El OSSE solo se borra si ningún otro remito usa ese mismo archivo.
 * Devuelve un texto para agregar al aviso.
 */
async function quitarDeDrive(s) {
  if (!estado.driveUrl) return ' La copia en Drive quedó: borrarla a mano.';
  const ids = [];
  if (s.drive_remito_url) ids.push(idDeDrive(s.drive_remito_url));
  if (s.drive_osse_url) {
    const { count } = await sb.from('servicios').select('id', { count: 'exact', head: true })
      .eq('drive_osse_url', s.drive_osse_url).neq('id', s.id);
    if (!count) ids.push(idDeDrive(s.drive_osse_url));
  }
  const validos = ids.filter(Boolean);
  if (!validos.length) return '';
  try {
    const r = await llamarDrive({ accion: 'borrar', ids: validos });
    const fallas = (r.resultados || []).filter((x) => !x.ok);
    return fallas.length ? ` No se pudo borrar ${fallas.length} archivo(s) en Drive: borrarlos a mano.` : ' Su copia en Drive fue a la papelera.';
  } catch (err) {
    return /desconocida/i.test(err.message)
      ? ' No se pudo borrar en Drive: falta actualizar el script de Drive (ver INSTRUCCIONES.md).'
      : ` No se pudo borrar en Drive (${err.message}): borrarlo a mano.`;
  }
}

/**
 * Sube a Drive los remitos del mes que todavía no están y trae el enlace de la carpeta del mes.
 * Con todo:true rehace el mes completo en PDF: cada remito y OSSE queda en su carpeta del día
 * y las copias anteriores (imágenes, o archivos fuera de lugar) van a la papelera.
 */
async function sincronizarDrive({ todo = false } = {}) {
  const c = estado.cierre;
  if (!c) return;
  const boton = todo ? $('#btn-revisar') : $('#btn-sync');
  const progreso = $('#progreso-zip');
  const pendientes = [...c.cierre.limpiezas, ...c.cierre.desagote.map((r) => r.servicio)]
    .filter((s) => todo || !s.drive_subido_at)
    .sort((a, b) => (a.fecha_servicio || a.fecha).localeCompare(b.fecha_servicio || b.fecha));

  estadoBoton(boton, todo ? 'Pasando a PDF…' : 'Subiendo…');
  let hechos = 0;
  const errores = [];
  const cache = new Map();
  const viejos = new Set();
  const nuevos = new Set();
  try {
    for (const s of pendientes) {
      progreso.textContent = `${todo ? 'Pasando a PDF en' : 'Subiendo a'} Drive: ${hechos + 1} de ${pendientes.length} (remito ${s.remito_numero})`;
      try {
        const antes = [idDeDrive(s.drive_remito_url), idDeDrive(s.drive_osse_url)];
        const r = await subirServicioADrive(s, {}, cache);
        nuevos.add(idDeDrive(r.remito)); nuevos.add(idDeDrive(r.osse));
        antes.forEach((id) => viejos.add(id));
      } catch (err) { errores.push(`${s.remito_numero}: ${err.message}`); }
      hechos++;
    }

    // Copias anteriores que ya no usa ningún remito del mes -> papelera
    let aviso = '';
    const aBorrar = [...viejos].filter((id) => id && !nuevos.has(id));
    if (todo && aBorrar.length) {
      progreso.textContent = `Mandando a la papelera ${aBorrar.length} archivo(s) anteriores…`;
      try {
        const r = await llamarDrive({ accion: 'borrar', ids: aBorrar });
        const fallas = (r.resultados || []).filter((x) => !x.ok);
        const afuera = fallas.filter((x) => /carpeta de respaldo/i.test(x.error || '')).length;
        aviso = ` ${aBorrar.length - fallas.length} imagen(es) anteriores fueron a la papelera.`
          + (afuera ? ` ${afuera} estaban fuera de "Respaldo Los Azules" (sueltas en Mi unidad): borrarlas a mano.` : '')
          + (fallas.length - afuera ? ` ${fallas.length - afuera} no se pudieron borrar: revisar a mano.` : '');
      } catch (err) {
        aviso = /desconocida/i.test(err.message)
          ? ' Las imágenes anteriores quedaron en Drive: falta actualizar el script de Drive (ver INSTRUCCIONES.md) o borrarlas a mano.'
          : ` Las imágenes anteriores quedaron en Drive (${err.message}): borrarlas a mano.`;
      }
    }

    const mes = `${c.anio}-${String(c.mes).padStart(2, '0')}`;
    const { url } = await llamarDrive({ accion: 'carpetaMes', mes });
    estado.respaldoSugerido = url;
    await calcularCierreUI(); // refresca enlaces y estado de cada remito
    $('#c-drive').value = $('#c-drive').value || url;
    $('#progreso-zip').textContent = (errores.length
      ? `Quedaron ${errores.length} sin subir. ${errores.slice(0, 2).join(' · ')}`
      : (todo ? 'Listo: todo el mes quedó en Drive en PDF, cada remito en su carpeta del día.' : 'Listo: todo el mes está en Drive. El enlace de la carpeta ya está cargado abajo.')) + aviso;
  } catch (err) {
    progreso.textContent = '';
    toast(`No se pudo sincronizar con Drive: ${err.message}`, 'error');
  } finally {
    if (document.body.contains(boton)) estadoBoton(boton);
  }
}

// ---------- Respaldo para Drive ----------
// Alternativa sin conexión: un ZIP con la misma estructura que Drive
//   Respaldo Octubre 2026 - Los Azules / Limpieza de sanitarios / 2026-10-02 / Remito 347 - Candadito.pdf
//                                                                         / OSSE 86505.pdf
//                                     / Desagote de cámaras    / 2026-10-02 / Remito 404 - Predio Calingasta.pdf …
// El certificado OSSE compartido por varios remitos va una sola vez por carpeta.
let jszipCargado = null;
function cargarJSZip() {
  if (window.JSZip) return Promise.resolve(window.JSZip);
  jszipCargado ??= new Promise((ok, mal) => {
    const s = document.createElement('script');
    s.src = 'https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js';
    s.onload = () => ok(window.JSZip);
    s.onerror = () => { jszipCargado = null; mal(new Error('No se pudo cargar el compresor ZIP. Revisar la conexión.')); };
    document.head.append(s);
  });
  return jszipCargado;
}

const nombreSeguro = (t) => String(t ?? '').replace(/[\\/:*?"<>|]+/g, '-').replace(/\s+/g, ' ').trim() || 'sin dato';
const extension = (ruta) => (String(ruta).match(/\.[a-z0-9]+$/i)?.[0] || '.jpg').toLowerCase();

async function descargarRespaldo() {
  const c = estado.cierre;
  if (!c) return;
  const boton = $('#btn-zip');
  const progreso = $('#progreso-zip');
  const mm = String(c.mes).padStart(2, '0');
  const raiz = `Respaldo ${MESES[c.mes - 1]} ${c.anio} - Los Azules`;

  // Un elemento por remito, con su servicio y su lugar
  const items = [
    ...c.cierre.limpiezas.map((s) => ({ s, servicio: 'Limpieza de sanitarios', lugar: s.ubicacion || 'Sin ubicación' })),
    ...c.cierre.desagote.map((r) => ({ s: r.servicio, servicio: 'Desagote de cámaras', lugar: r.destino })),
  ].map((x) => ({ ...x, dia: x.s.fecha_servicio || x.s.fecha }))
    .sort((a, b) => a.dia.localeCompare(b.dia) || a.servicio.localeCompare(b.servicio)
      || String(a.s.remito_numero).localeCompare(String(b.s.remito_numero), 'es', { numeric: true }));

  // Qué archivo va en qué carpeta (el OSSE, una vez por carpeta)
  const destinos = [];
  const filasIndice = [];
  const osseEnCarpeta = new Set();
  for (const it of items) {
    const carpeta = `${raiz}/${it.servicio}/${it.dia}`;
    const archRemito = `Remito ${nombreSeguro(it.s.remito_numero)} - ${nombreSeguro(it.lugar)}.pdf`;
    const archOsse = `OSSE ${nombreSeguro(it.s.osse_numero)}.pdf`;
    destinos.push({ ruta: it.s.remito_foto_path, archivo: `${carpeta}/${archRemito}` });
    if (!osseEnCarpeta.has(`${carpeta}|${archOsse}`)) {
      osseEnCarpeta.add(`${carpeta}|${archOsse}`);
      destinos.push({ ruta: it.s.osse_foto_path, archivo: `${carpeta}/${archOsse}` });
    }
    filasIndice.push([fmtF(it.dia), it.servicio, it.lugar, it.s.remito_numero, `${it.servicio}/${it.dia}/${archRemito}`,
      it.s.osse_numero, fmtF(it.s.osse_fecha), `${it.servicio}/${it.dia}/${archOsse}`]);
  }

  estadoBoton(boton, 'Preparando…');
  try {
    const JSZip = await cargarJSZip();
    const zip = new JSZip();

    // Descarga cada foto una sola vez (4 a la vez)
    const rutas = [...new Set(destinos.map((d) => d.ruta).filter(Boolean))];
    const blobs = new Map();
    let hechas = 0;
    const cola = [...rutas];
    const trabajador = async () => {
      while (cola.length) {
        const ruta = cola.shift();
        try {
          const r = await fetch(await urlFirmada(ruta, 300));
          if (!r.ok) throw new Error(r.status);
          blobs.set(ruta, await aPDF(await r.blob()));
        } catch { blobs.set(ruta, null); }
        progreso.textContent = `Descargando escaneos: ${++hechas} de ${rutas.length}`;
      }
    };
    await Promise.all(Array.from({ length: Math.min(4, rutas.length) }, trabajador));

    const faltan = [];
    for (const d of destinos) {
      const b = blobs.get(d.ruta);
      if (b) zip.file(d.archivo, b); else faltan.push(d.archivo);
    }

    // Índice para revisar el contenido (se abre con Excel)
    const csv = [['Fecha', 'Servicio', 'Ubicación o destino', 'N° remito', 'Archivo del remito', 'N° OSSE', 'Fecha OSSE', 'Archivo OSSE'], ...filasIndice]
      .map((f) => f.map((v) => `"${String(v ?? '').replace(/"/g, '""')}"`).join(';')).join('\r\n');
    zip.file(`${raiz}/Índice del respaldo.csv`, '﻿' + csv);

    progreso.textContent = 'Comprimiendo…';
    const blob = await zip.generateAsync({ type: 'blob', compression: 'STORE' }); // los escaneos ya están comprimidos
    const enlace = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `Respaldo_${c.anio}-${mm}_Los_Azules.zip` });
    enlace.click();
    setTimeout(() => URL.revokeObjectURL(enlace.href), 10_000);

    const dias = new Set(items.map((i) => i.dia)).size;
    progreso.textContent = faltan.length
      ? `Descargado, pero faltan ${faltan.length} archivos que no están en Storage: ${faltan.slice(0, 3).join(', ')}${faltan.length > 3 ? '…' : ''}`
      : `Listo: ${items.length} remitos en ${dias} días.`;
  } catch (err) {
    progreso.textContent = '';
    toast(`No se pudo armar el respaldo: ${err.message}`, 'error');
  } finally {
    estadoBoton(boton);
  }
}

/**
 * Genera el PDF. En borrador lo abre con marca de agua y no guarda nada.
 * En emisión: registra el certificado, sube el PDF a Storage y lo descarga.
 */
async function generarPDF(borrador) {
  const c = estado.cierre;
  if (!c) return;
  const boton = borrador ? $('#btn-borrador') : $('#btn-emitir');
  const progreso = $('#progreso-pdf');
  const respaldoUrl = ($('#c-drive')?.value || '').trim();
  if (respaldoUrl && !/^https?:\/\/\S+$/.test(respaldoUrl)) {
    toast('El enlace de Drive no es válido. Copiarlo completo desde Compartir → Copiar enlace.', 'error');
    return;
  }
  if (!borrador && !respaldoUrl) {
    toast('Falta el enlace de la carpeta del mes en Drive (punto 3). Se puede ver el borrador sin él, pero no emitir.', 'error');
    $('#c-drive')?.focus();
    return;
  }
  const ventana = borrador ? window.open('', '_blank') : null; // abrir en el click evita bloqueo de pop-ups

  estadoBoton(boton, 'Preparando…');
  try {
    progreso.textContent = 'Descargando logos…';
    const [logoEmisor, logoCliente, fuentesMarca] = await Promise.all([prepararLogo(CONFIG.LOGOS.emisor), prepararLogo(CONFIG.LOGOS.cliente), cargarFuentesMarca()]);

    progreso.textContent = 'Armando el PDF…';
    const documento = construirDocumento({
      cierre: c.cierre, control: c.control, contrato: c.contrato, numero: c.numero,
      emisor: CONFIG.EMISOR, logos: { emisor: logoEmisor, cliente: logoCliente },
      fechaEmision: hoyISO(), borrador, fuentesMarca, respaldoUrl,
    });
    const pdf = window.pdfMake.createPdf(documento);
    const mm = String(c.mes).padStart(2, '0');
    const nombre = `Certificado_${String(c.numero).padStart(3, '0')}_${c.anio}-${mm}_Los_Azules${borrador ? '_BORRADOR' : ''}.pdf`;

    if (borrador) {
      pdf.open({}, ventana);
      progreso.textContent = 'Borrador abierto en otra pestaña.';
      return;
    }

    const blob = await new Promise((resolve) => pdf.getBlob(resolve));

    progreso.textContent = 'Registrando certificado…';
    const fila = {
      contrato_id: c.contrato.id, numero: c.numero, anio: c.anio, mes: c.mes,
      subtotal_alquiler: c.cierre.subtotalAlquiler, subtotal_desagote: c.cierre.subtotalDesagote,
      subtotal: c.cierre.subtotal, iva: c.cierre.montoIva, total: c.cierre.total,
      emitido_at: new Date().toISOString(),
      respaldo_url: respaldoUrl,
      reabierto_at: null, // emitir cierra el mes
    };
    const { data: cert, error } = await sb.from('certificados')
      .upsert(fila, { onConflict: 'contrato_id,anio,mes' }).select().single();
    if (error) {
      if (/respaldo_url/.test(error.message)) throw new Error('falta ejecutar en Supabase el SQL 04 (columna respaldo_url).');
      if (/reabierto_at/.test(error.message)) throw new Error('falta ejecutar en Supabase el SQL 07 (cierre de meses).');
      throw error;
    }

    progreso.textContent = 'Guardando PDF en Supabase…';
    const ruta = `certificados/${c.contrato.id}/${c.anio}-${mm}.pdf`;
    await subirArchivo(ruta, blob, { contentType: 'application/pdf', upsert: true });
    await sb.from('certificados').update({ pdf_path: ruta }).eq('id', cert.id);

    const enlace = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: nombre });
    enlace.click();
    setTimeout(() => URL.revokeObjectURL(enlace.href), 10_000);

    toast(`Certificado N° ${String(c.numero).padStart(3, '0')} emitido y guardado.`, 'ok');
    await cargarMesesCerrados(); // el mes queda cerrado
    await calcularCierreUI(); // refresca estado "emitido" y el historial
    cargarRecientes();
    $('#progreso-pdf').textContent = '';
  } catch (err) {
    ventana?.close();
    progreso.textContent = '';
    toast(`No se pudo generar el certificado: ${err.message}`, 'error');
  } finally {
    if (document.body.contains(boton)) estadoBoton(boton);
  }
}

iniciar();
