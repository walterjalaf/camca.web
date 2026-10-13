// ============================================================
// El corte de la app de Juli. Fase 5, paso FJ.17.
//
// Reemplaza al Worker de Cloudflare que hoy sirve la app de Los Azules. Se
// pega en su lugar el día del corte (docs/deploy/TRANSICION-LOS-AZULES.md):
// quien abra la dirección vieja va a la plataforma.
//
// Pero no a ciegas. La app de Juli guarda el turno en curso EN EL TELÉFONO
// (IndexedDB fram_azules_turno_db → shift_state → current_shift) y lo borra
// recién cuando lo mandó. Esta página se sirve desde la misma dirección, así
// que puede mirar ahí antes de redirigir:
//   - si no queda nada, lleva a la plataforma;
//   - si queda un turno sin mandar, NO redirige ni lo borra: lo muestra y
//     deja bajarlo (o compartirlo) como un archivo, con las fotos adentro, en
//     el formato que importa cli/importar_juli.php --archivo.
//
// Variable del Worker: DESTINO (por defecto la app de la plataforma).
// No lleva claves ni nada de la app de Juli.
// ============================================================

const DESTINO_POR_DEFECTO = 'https://camcasoluciones.com.ar/app/';

export default {
  async fetch(request, env = {}) {
    if (request.method !== 'GET' && request.method !== 'HEAD') {
      return new Response('Esta app se mudó a ' + (env.DESTINO || DESTINO_POR_DEFECTO), {
        status: 405, headers: { Allow: 'GET, HEAD', 'Content-Type': 'text/plain; charset=utf-8' },
      });
    }
    const destino = env.DESTINO || DESTINO_POR_DEFECTO;
    return new Response(request.method === 'HEAD' ? null : pagina(destino), {
      status: 200,
      headers: {
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': 'no-store',
        'X-Robots-Tag': 'noindex',
        'Referrer-Policy': 'no-referrer',
      },
    });
  },
};

function pagina(destino) {
  const d = JSON.stringify(destino).replace(/</g, '\\u003c');
  return `<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Los Azules — la app se mudó</title>
<style>
  :root { color-scheme: light; }
  body { margin: 0; font: 17px/1.45 system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; background: #f5f2ea; color: #17201b; }
  main { max-width: 34rem; margin: 0 auto; padding: 28px 18px 40px; }
  h1 { font-size: 23px; margin: 0 0 12px; color: #0c3b2a; }
  p { margin: 0 0 14px; }
  .caja { background: #fff; border: 1px solid #ddd8cd; border-radius: 12px; padding: 18px; margin: 18px 0; }
  .alerta { border-color: #b8860b; background: #fff8e6; }
  button, a.boton { display: block; width: 100%; box-sizing: border-box; min-height: 52px; margin: 10px 0 0; padding: 12px 16px;
    border-radius: 10px; border: 2px solid #0c3b2a; background: #0c3b2a; color: #fff; font: inherit; font-weight: 700;
    text-align: center; text-decoration: none; cursor: pointer; }
  button.secundario { background: #fff; color: #0c3b2a; }
  .chico { font-size: 14px; color: #4a5852; }
  [hidden] { display: none !important; }
</style>
</head>
<body>
<main>
  <h1>La app de Los Azules se mudó</h1>
  <p>Ahora los turnos se cargan en la app de CAMCA, con tu código y tu PIN.</p>
  <div class="caja" id="revisando" role="status">Revisando si en este teléfono quedó algo sin mandar…</div>
  <div class="caja" id="limpio" hidden role="status">
    <p><b>En este teléfono no quedó nada sin mandar.</b> Te llevamos a la app nueva.</p>
    <a class="boton" id="ir" href="#">Ir a la app de CAMCA</a>
  </div>
  <div class="caja alerta" id="pendiente" hidden role="alert">
    <p><b>En este teléfono quedó un turno sin mandar.</b></p>
    <p id="detalle"></p>
    <p>No borres la app ni los datos del navegador. Bajalo y mandáselo a la oficina por WhatsApp: ellos lo cargan en la plataforma.</p>
    <button type="button" id="bajar">Bajar el turno</button>
    <button type="button" class="secundario" id="compartir" hidden>Mandarlo por WhatsApp</button>
    <p class="chico" id="estado" role="status"></p>
    <a class="boton" id="ir2" href="#" style="background:#fff;color:#0c3b2a">Ir a la app de CAMCA igual</a>
    <p class="chico">El turno queda guardado en este teléfono aunque vayas a la app nueva.</p>
  </div>
</main>
<script>
(function () {
  var DESTINO = ${d};
  var $ = function (id) { return document.getElementById(id); };
  $('ir').href = DESTINO;
  $('ir2').href = DESTINO;
  var NOMBRES = { 'Mañana': 'mañana', 'Tarde': 'tarde', 'Noche': 'noche' };

  function leer() {
    return new Promise(function (resolver) {
      if (!window.indexedDB) { resolver(null); return; }
      var pedido;
      try { pedido = indexedDB.open('fram_azules_turno_db', 1); } catch (e) { resolver(null); return; }
      pedido.onupgradeneeded = function (e) {
        var db = e.target.result;
        if (!db.objectStoreNames.contains('shift_state')) db.createObjectStore('shift_state');
      };
      pedido.onerror = function () { resolver(null); };
      pedido.onsuccess = function () {
        var db = pedido.result;
        try {
          var g = db.transaction('shift_state', 'readonly').objectStore('shift_state').get('current_shift');
          g.onsuccess = function () { resolver(g.result || null); };
          g.onerror = function () { resolver(null); };
        } catch (e) { resolver(null); }
      };
    });
  }

  function iso(v) {
    if (!v) return null;
    var f = v instanceof Date ? v : new Date(v);
    return isNaN(f.getTime()) ? null : f.toISOString();
  }

  // El turno en la forma de una fila de informes_turnos: lo que lee
  // cli/importar_juli.php --archivo. Las fotos van adentro, como data: URL.
  function comoFila(t) {
    // El punto que estaba cargando cuando se cerró la app también va, si
    // tiene algo (revisión de la Fase 5).
    var todos = (t.puntos || []).slice();
    var enCurso = t.puntoEnCurso;
    if (enCurso && (enCurso.numero || enCurso.fotoExt || enCurso.fotoInt || enCurso.litros)) todos.push(enCurso);
    var puntos = todos.map(function (p, i) {
      var b = { orden: i + 1, tipo: p.tipo, ubicacion: p.ubicacion || '', lat: p.lat == null ? null : p.lat, lon: p.lon == null ? null : p.lon, hora: iso(p.hora) };
      if (p.tipo === 'bano') { b.numero = p.numero || ''; b.foto_exterior = p.fotoExt || null; b.foto_interior = p.fotoInt || null; }
      else { b.litros = p.litros; }
      return b;
    });
    return [{
      id: 'telefono-' + String(t.id || Date.now()),
      chofer: t.chofer || '', patente: t.patente || '', fecha: t.fecha || '', turno: t.turno || '',
      inicio: iso(t.inicioHora), combustible: t.litrosCombustible || 0, puntos_atendidos: puntos,
      // Los km no los importa la plataforma (la app vieja no los guardaba en
      // su base), pero van en el archivo para que la oficina los tenga.
      km_inicio: t.kmInicioJornada == null ? null : t.kmInicioJornada, km_fin: t.kmFinJornada == null ? null : t.kmFinJornada,
    }];
  }

  leer().then(function (t) {
    $('revisando').hidden = true;
    if (!t) {
      $('limpio').hidden = false;
      setTimeout(function () { location.replace(DESTINO); }, 2500);
      return;
    }
    // Ya llegó a la base de la app vieja (lo que faltaba era WhatsApp): no
    // hay nada que rescatar, sólo se avisa.
    if (t.enviadoNube) {
      $('limpio').hidden = false;
      $('limpio').querySelector('p').innerHTML = '<b>El último turno de este teléfono ya había llegado a la base.</b> Te llevamos a la app nueva.';
      setTimeout(function () { location.replace(DESTINO); }, 3500);
      return;
    }
    var n = (t.puntos || []).length + (t.puntoEnCurso && (t.puntoEnCurso.numero || t.puntoEnCurso.fotoExt) ? 1 : 0);
    $('detalle').textContent = 'Turno ' + (NOMBRES[t.turno] || t.turno || '') + ' del ' + (t.fecha ? String(t.fecha).split('-').reverse().join('/') : '?') + ', ' + (t.chofer || '') +
      ', con ' + n + (n === 1 ? ' punto.' : ' puntos.');
    $('pendiente').hidden = false;
    var nombre = 'turno_pendiente_' + (t.fecha || 'sin-fecha') + '_' + String(t.turno || '').normalize('NFD').replace(/[^A-Za-z]/g, '') + '.json';
    var archivo = new File([JSON.stringify(comoFila(t))], nombre, { type: 'application/json' });
    $('bajar').onclick = function () {
      var url = URL.createObjectURL(archivo);
      var a = document.createElement('a');
      a.href = url; a.download = nombre;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
      $('estado').textContent = 'Se bajó «' + nombre + '». Mandáselo a la oficina.';
    };
    if (navigator.canShare && navigator.canShare({ files: [archivo] })) {
      $('compartir').hidden = false;
      $('compartir').onclick = function () {
        navigator.share({ files: [archivo], text: 'Turno sin mandar de la app de Los Azules' })
          .then(function () { $('estado').textContent = 'Compartido.'; })
          .catch(function () {});
      };
    }
  });
})();
</script>
</body>
</html>`;
}
