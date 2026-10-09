// ============================================================
// El chofer vuelve a entrar con su PIN, con señal y sin señal. Paso FJ.1.
//
// Ninguna prueba anterior hacía DOS entradas seguidas desde el navegador: todas
// enrolan y trabajan. Y la segunda entrada es la que fallaba. Al entrar con
// señal, la app renovaba la sesión con la respuesta de POST /auth/pin, que no
// trae el secreto del teléfono (se entrega una sola vez, al activarlo). La app
// lo guardaba cifrado igual: cifraba una cadena vacía. En la entrada siguiente
// el PIN correcto daba «PIN incorrecto», cada intento sumaba al bloqueo, y el
// chofer quedaba afuera hasta que la oficina le diera un código nuevo.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_ingreso.mjs
// ============================================================

import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar } from './_entorno.mjs';

const PIN = '246810';

titulo('1. Servidor, base y un chofer con su código');
const e = await Entorno.levantar({ base: 'camca_prueba_ingreso', puerto: 8791 });
ok(e.migraciones > 0, 'las migraciones aplican desde cero', e.migraciones + ' migraciones');
const alta = e.choferConCodigo();
ok(alta.codigo.length > 0, 'hay un código de activación', alta.codigo);

const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { ctx, page, errores } = await telefono(navegador);

/** El secreto del teléfono que se puede abrir con el PIN, o null. */
const secretoGuardado = (pin) => page.evaluate(async (p) => {
  const s = await import('/app/js/sesion.js');
  return s.verificarLocal(p);
}, pin);

/** Entra por la pantalla del PIN y dice adónde llegó. */
async function entrarConPin(pin) {
  await page.goto(e.url + '/app/', { waitUntil: 'load' });
  await page.waitForSelector('#pantalla-pin:not([hidden])', { timeout: 10000 });
  await page.fill('#pin', pin);
  await page.click('#form-pin button[type=submit]');
  const llego = await Promise.race([
    page.waitForURL('**/app/campo/**', { timeout: 15000 }).then(() => 'campo'),
    page.waitForFunction(() => (document.getElementById('error-pin')?.textContent ?? '').trim() !== '',
      null, { timeout: 15000 }).then(() => 'error'),
  ]).catch(() => 'nada');
  const mensaje = llego === 'error' ? (await page.textContent('#error-pin')).trim() : '';
  return { llego, mensaje };
}

titulo('2. Activar el teléfono');
await page.goto(e.url + '/app/', { waitUntil: 'load' });
await page.waitForSelector('#pantalla-enrolar:not([hidden])', { timeout: 10000 });
await page.fill('#codigo', alta.codigo);
await page.fill('#pin-nuevo', PIN);
await page.fill('#pin-repetir', PIN);
await page.click('#form-enrolar button[type=submit]');
await page.waitForURL('**/app/campo/**', { timeout: 15000 });
ok(true, 'el teléfono se activa y entra a la hoja de ruta');
const secreto0 = await secretoGuardado(PIN);
ok(typeof secreto0 === 'string' && secreto0.length >= 32,
   'el PIN abre el secreto del teléfono', secreto0 ? secreto0.length + ' caracteres' : String(secreto0));

titulo('3. Entrar con señal, dos veces seguidas');
const primera = await entrarConPin(PIN);
ok(primera.llego === 'campo', 'primera entrada con señal: entra', primera.mensaje);
const secreto1 = await secretoGuardado(PIN);
ok(secreto1 === secreto0,
   'después de renovar la sesión, el PIN sigue abriendo el MISMO secreto',
   secreto1 === '' ? 'quedó una cadena vacía' : (secreto1 ? 'ok' : String(secreto1)));

const segunda = await entrarConPin(PIN);
ok(segunda.llego === 'campo', 'segunda entrada con señal: entra', segunda.mensaje);

const logins = e.phpJson(`echo json_encode(['n' => (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE accion = 'login_pin'")]);`);
ok(logins.n === 2, 'el servidor registró las dos entradas', logins.n + ' login_pin');

titulo('4. Entrar sin señal');
await ctx.setOffline(true);
const sinSenial = await entrarConPin(PIN);
ok(sinSenial.llego === 'campo', 'sin señal, el PIN correcto entra', sinSenial.mensaje);

titulo('5. El PIN equivocado no entra');
const mal = await entrarConPin('135799');
ok(mal.llego === 'error' && /PIN incorrecto/.test(mal.mensaje), 'PIN incorrecto: rechazado', mal.mensaje);
const intentos = await page.evaluate(async () => {
  const { leer } = await import('/app/js/db.js');
  return (await leer('meta', 'intentos'))?.n ?? 0;
});
ok(intentos === 1, 'y suma un intento al bloqueo local', String(intentos));
const bien = await entrarConPin(PIN);
ok(bien.llego === 'campo', 'el PIN correcto después de uno equivocado: entra', bien.mensaje);

await ctx.setOffline(false);
await esperar(200);

titulo('6. Nada se rompió');
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));

await navegador.close();
await fin(e, 'INGRESO CON PIN (FJ.1)');
