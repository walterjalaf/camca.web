// =====================================================================
// Lógica de negocio pura (sin DOM ni red): se puede testear aislada.
// Todas las fechas se manejan como texto ISO 'AAAA-MM-DD' para evitar
// corrimientos por zona horaria.
// =====================================================================

export const MESES = [
  'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
  'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
];

export const redondear = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;

/** Lista de números de baños en forma compacta: [1,2,3,4,5,8,12] -> "1–5, 8, 12" */
export function rangos(nums) {
  const v = [...new Set((nums || []).map(Number).filter(Number.isFinite))].sort((a, b) => a - b);
  const partes = [];
  for (let i = 0; i < v.length; i++) {
    let j = i;
    while (j + 1 < v.length && v[j + 1] === v[j] + 1) j++;
    partes.push(j - i >= 2 ? `${v[i]}–${v[j]}` : j > i ? `${v[i]}, ${v[j]}` : `${v[i]}`);
    i = j;
  }
  return partes.join(', ');
}

/** Convierte "1-5, 8, 12" en [1,2,3,4,5,8,12]. Lanza error si hay algo inválido. */
export function leerNumeros(texto) {
  const salida = new Set();
  const limpio = String(texto || '').replace(/\s*[-–]\s*/g, '-'); // admite "1 - 5"
  for (const parte of limpio.split(/[,;\s]+/).filter(Boolean)) {
    const m = parte.match(/^(\d+)(?:[-–](\d+))?$/);
    if (!m) throw new Error(`"${parte}" no es un número de baño válido. Usar números separados por coma, o rangos como 1-5.`);
    const a = Number(m[1]), b = m[2] ? Number(m[2]) : a;
    if (b < a || b - a > 500) throw new Error(`El rango "${parte}" no es válido.`);
    for (let n = a; n <= b; n++) salida.add(n);
  }
  return [...salida].sort((x, y) => x - y);
}

export const diasDelMes = (anio, mes) => new Date(Date.UTC(anio, mes, 0)).getUTCDate();

export function rangoMes(anio, mes) {
  const mm = String(mes).padStart(2, '0');
  const dd = String(diasDelMes(anio, mes)).padStart(2, '0');
  return { inicio: `${anio}-${mm}-01`, fin: `${anio}-${mm}-${dd}` };
}

const aMs = (iso) => {
  const [y, m, d] = iso.slice(0, 10).split('-').map(Number);
  return Date.UTC(y, m - 1, d);
};
const maxISO = (a, b) => (a > b ? a : b);
const minISO = (a, b) => (a < b ? a : b);

/** Días (inclusive) en que el rango [desde, hasta] se superpone con [inicio, fin]. */
export function diasSolapados(desde, hasta, inicio, fin) {
  const a = Math.max(aMs(desde), aMs(inicio));
  const b = Math.min(aMs(hasta), aMs(fin));
  return b < a ? 0 : Math.round((b - a) / 86_400_000) + 1;
}

/** Normaliza ubicaciones para compararlas ("Predio Calingasta" = "predio calingasta"). */
export const normalizar = (s) =>
  String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();

/**
 * Agrupa un mes y calcula importes.
 *
 * Alquiler de sanitarios (se cobra): sale del PARQUE de baños instalados.
 *   importe = precio mensual × baños × factor,
 *   factor = 1 si el baño estuvo instalado todo el mes; si no, días / días del mes.
 * Limpiezas (no se cobran): remitos de servicio sobre los baños. Se cuentan
 *   por ubicación y van al respaldo documental y al anexo fotográfico.
 * Desagote de cámaras (se cobra): precio por evento según destino × cantidad.
 *
 * En la base, las limpiezas son servicios con tipo 'alquiler_sanitario'.
 */
export function calcularCierre({ servicios, parque = [], anio, mes, iva = 0.21 }) {
  const { inicio, fin } = rangoMes(anio, mes);
  const diasMes = diasDelMes(anio, mes);
  const enMes = (f) => f && f >= inicio && f <= fin;

  const limpiezas = servicios
    .filter((s) => s.tipo === 'alquiler_sanitario' && enMes(s.fecha_servicio))
    .sort((a, b) => a.fecha_servicio.localeCompare(b.fecha_servicio));

  const limpiezasPorUbicacion = new Map();
  for (const l of limpiezas) {
    const k = normalizar(l.ubicacion);
    limpiezasPorUbicacion.set(k, (limpiezasPorUbicacion.get(k) || 0) + 1);
  }

  // 1. Alquiler: parque de baños
  const alquiler = [];
  for (const p of parque) {
    const hastaReal = p.fecha_hasta || fin;
    const dias = diasSolapados(p.fecha_desde, hastaReal, inicio, fin);
    if (dias <= 0) continue;
    const completo = dias === diasMes;
    const factor = completo ? 1 : dias / diasMes;
    const precio = Number(p.tarifa?.precio_unitario ?? 0);
    const cantidad = Number(p.cantidad) || 0;
    alquiler.push({
      parque: p,
      ubicacion: p.ubicacion,
      numeros: p.numeros?.length ? p.numeros : null,
      descripcion: p.tarifa?.descripcion ?? 'Sanitario portátil',
      desde: maxISO(p.fecha_desde, inicio),
      hasta: minISO(hastaReal, fin),
      dias, completo, factor, cantidad, precio,
      limpiezas: limpiezasPorUbicacion.get(normalizar(p.ubicacion)) || 0,
      importe: redondear(precio * cantidad * factor),
    });
  }
  alquiler.sort((a, b) => a.ubicacion.localeCompare(b.ubicacion) || a.desde.localeCompare(b.desde));

  const ubicacionesParque = new Set(alquiler.map((r) => normalizar(r.ubicacion)));
  const limpiezasSinParque = limpiezas.filter((l) => !ubicacionesParque.has(normalizar(l.ubicacion)));
  const totalBanos = alquiler.reduce((t, r) => t + r.cantidad, 0);

  // 2. Desagotes
  const desagote = servicios
    .filter((s) => s.tipo === 'desagote_camara' && enMes(s.fecha_servicio))
    .map((s) => {
      const precio = Number(s.tarifa?.precio_unitario ?? 0);
      const cantidad = Number(s.cantidad) || 1;
      return {
        servicio: s, descripcion: s.tarifa?.descripcion ?? 'Desagote', ubicacion: s.ubicacion,
        destino: s.tarifa?.destino || '—', fecha: s.fecha_servicio,
        cantidad, precio, importe: redondear(precio * cantidad),
      };
    })
    .sort((a, b) => a.fecha.localeCompare(b.fecha));

  const subtotalAlquiler = redondear(alquiler.reduce((t, r) => t + r.importe, 0));
  const subtotalDesagote = redondear(desagote.reduce((t, r) => t + r.importe, 0));
  const subtotal = redondear(subtotalAlquiler + subtotalDesagote);
  const montoIva = redondear(subtotal * iva);
  const total = redondear(subtotal + montoIva);

  // 3. Respaldo físico: limpiezas + desagotes, una fila por remito
  const fila = (s, detalle) => ({
    detalle,
    remito: s.remito_numero, fechaRemito: s.fecha,
    osse: s.osse_numero, fechaOsse: s.osse_fecha,
    remitoFoto: s.remito_foto_path, osseFoto: s.osse_foto_path,
    driveRemito: s.drive_remito_url || null, driveOsse: s.drive_osse_url || null,
  });
  const respaldo = [
    ...limpiezas.map((s) => fila(s, `Limpieza de sanitarios: ${s.ubicacion || 'sin ubicación'}${s.banos?.length ? ` (baños ${rangos(s.banos)})` : ''}`)),
    ...desagote.map((r) => fila(r.servicio, `Desagote: ${r.descripcion}, destino ${r.destino}${r.ubicacion ? ` (${r.ubicacion})` : ''}`)),
  ].sort((a, b) => a.fechaRemito.localeCompare(b.fechaRemito) || String(a.remito).localeCompare(String(b.remito)));

  return {
    anio, mes, inicio, fin, diasMes,
    alquiler, limpiezas, limpiezasSinParque, totalBanos,
    desagote, respaldo,
    subtotalAlquiler, subtotalDesagote, subtotal,
    alicuotaIva: iva, montoIva, total,
  };
}

/**
 * Cuadro de control financiero del contrato.
 * historicos: filas de la tabla certificados. Se toman las anteriores al
 * período actual y se agrega el certificado en curso al final.
 */
export function controlFinanciero({ montoContrato, historicos, anio, mes, numeroActual, subtotalActual }) {
  const clave = (a, m) => a * 100 + m;
  const previos = historicos
    .filter((c) => clave(c.anio, c.mes) < clave(anio, mes))
    .sort((a, b) => clave(a.anio, a.mes) - clave(b.anio, b.mes));

  const filas = previos.map((c) => ({
    numero: c.numero, anio: c.anio, mes: c.mes, monto: Number(c.subtotal), actual: false,
  }));
  filas.push({ numero: numeroActual, anio, mes, monto: subtotalActual, actual: true });

  let acumulado = 0;
  for (const f of filas) {
    acumulado = redondear(acumulado + f.monto);
    f.acumulado = acumulado;
    f.porcentaje = montoContrato > 0 ? (acumulado / montoContrato) * 100 : 0;
  }

  const saldo = redondear(montoContrato - acumulado);
  return {
    montoContrato,
    filas,
    acumulado,
    saldo,
    porcentaje: montoContrato > 0 ? (acumulado / montoContrato) * 100 : 0,
    excedido: saldo < 0,
  };
}
