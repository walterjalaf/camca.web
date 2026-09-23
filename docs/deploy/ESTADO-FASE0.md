# Estado de la Fase 0

Referencia: los 19 pasos del plan aprobado. Lo que sigue después está en
`docs/PLAN-MAESTRO.md`.

## Construido y verificado

| # | Paso | Cómo se verificó |
|---|---|---|
| 2 | Higiene del repo, guard, CI | Prueba negativa: un `public/.htaccess` rompe el build |
| 3 | Núcleo del backend PHP | 12 casos con el servidor embebido: 404/405 en JSON, 401, OPTIONS, centinela, `lib/` y `cli/` inalcanzables |
| 4 | Runner de migraciones + health | Contra MariaDB real: truncado, sin `-- FIN`, DDL destructivo y fallo a mitad, todos rechazados |
| 5 | Esquema (25 tablas) | Aplicado desde base vacía; todas `ROW_FORMAT=DYNAMIC` y `utf8mb4` |
| 6 | Normalización del dataset y seed | 65 paradas, 13/11/14/12/11/4, 78 baños, 202,6 km; seed idempotente |
| 7 | **Arreglo del formulario de contacto** | Consulta guardada aunque el SMTP falle; honeypot y trampa de tiempo |
| 8 | Pipeline endurecido | YAML validado; ventana de deploy, centinela, healthcheck, rollback |
| 9 | Identidad por PIN sobre dispositivo | Sin oráculo, bloqueo escalonado, 403 por rol, códigos dictables |
| 10 | Shell de la PWA | Capturas en viewport de teléfono; el sitio institucional sin regresión |
| 11 | IndexedDB y cola de salida | **R1 probado**: 9 pendientes sobreviven a destruir la sesión; la limpieza no toca pendientes de un año |
| 12 | Sincronización de dos carriles | Lote idempotente (3 envíos → 1 fila); subida por trozos con corte y reanudación, byte a byte idéntica |
| 13 | Service worker | **Con el servidor apagado**, la app abre con marca, fuentes y datos |
| 14 | Motor de permanencia | 16 pruebas: pasar de largo, radio por sitio, fixes imprecisos, agujeros, coordenadas gemelas |
| 15 | **Cámara y firma** | Un JPEG de 2400×1800 queda en 8 kB WebP a 1600×1200, con el sello quemado adentro; la firma sale como SVG de 2,8 kB con 2.219 píxeles pintados y sus metadatos |
| 16 | Planificación del día y cierre | Cron idempotente; no deja cerrar con paradas sin resolver |
| 17 | Wialon del lado del servidor | Llamada real a `hst-api.wialon.us`: **probado que no hay CORS desde el servidor** |
| 18 | Backup cifrado fuera del proveedor | **Restauración completa**: descifrado, HMAC, carga en base limpia, 10 tablas coinciden |
| — | **Panel de oficina** (`/app/supervisor/`) | Cierre del día con el faltante dicho con todas las letras, última posición de flota con la edad del dato, y las consultas del sitio —que hasta ahora se perdían todas— |
| — | **Sistema visual y accesibilidad** | `npm run prueba:ui`: 50 comprobaciones sobre un Chromium real, con los contrastes medidos en pantalla |

## Pendiente

| # | Paso | Por qué |
|---|---|---|
| 1 | **Preflight en hPanel** | Necesita acceso al panel. Todo el procedimiento está en `RUNBOOK.md` §1 |
| 19 | **Aceptación con chofer y camioneta** | Necesita una jornada real. Criterio en el plan y en `RUNBOOK.md` |

Los dos son trabajo de una persona, no de código, y están anotados en
`docs/PENDIENTES-HUMANOS.md`. Ninguno detiene la Fase 1.

## Lo que la interfaz dejó de hacer mal

Cambios que no agregan función pero sí corrigen algo que la pantalla decía y no
era cierto. Cada uno tiene su comprobación en `tools/prueba_ui.mjs`:

- **La barra de avance mentía.** Sumaba las paradas no ejecutadas al relleno
  verde: una jornada con 5 hechas y 6 con motivo se veía llena. Ahora son tres
  tratamientos, y el corte que importa —hecho y confirmado por el servidor
  contra hecho pero todavía adentro del teléfono— antes ni existía.
- **El GPS del camión y el del celular se veían igual.** El rastro de flota es
  autoritativo y el del teléfono corrobora: ahora se distinguen.
- **Los kilómetros se escribían `12.4 km`**, que en castellano de Argentina se
  lee como doce mil cuatrocientos, y sin decir si salían del odómetro o de un
  cálculo por posiciones que infla alrededor de un 9 %.
- **No había anillo de foco en ningún botón**, sólo en los campos de texto.
- **El contorno de los campos daba 1,42:1** cuando la norma pide 3:1 para el
  borde de un control.
- **Un solo ámbar para todo.** "Se están subiendo fotos" (se resuelve solo) y
  "quedan paradas sin resolver" (bloquea el cierre) pesaban igual.
- **Cero diálogos nativos.** El `alert()` del cierre y el `confirm()` de "usar
  otro código" congelaban el hilo y no podían decir qué faltaba. El guard rompe
  el build si vuelve alguno.
- **El contador de permanencia empujaba los botones** 14 px hacia abajo justo
  cuando el chofer iba a apretarlos.

## Deuda conocida, anotada a propósito

- No hay mapa offline (R8). El modo por defecto es lista, que funciona igual
  arriba del cerro. Entra en la Fase 1 como F1.8, acotado al corredor real.
- El conciliador fino teléfono vs. flota (parada por parada) no está: se
  guardan las posiciones y los km, que es lo que permite reconstruir una
  jornada, pero no se computa la doble evidencia por parada. Es F1.5.
- `firma_alg` sigue en `'ninguna'`: mientras tanto, **ni la documentación ni el
  presupuesto le llaman "certificado"**. La certificación real es F2.3.

## Lo que NO se puede hacer sin decisiones del cliente

Está todo en `RUNBOOK.md` §1.3, y los supuestos por defecto con los que se
sigue adelante están en `docs/PLAN-MAESTRO.md` §6. Lo que más pesa:

1. **Cuántas unidades reportan GPS.** Ya está confirmado que las unidades de la
   cuenta de Wialon son las de CAMCA (aparecen bajo el nombre FRAM), así que no
   hace falta filtrar nada. Lo que falta saber es cuántas reportan posición: la
   red de seguridad ante un teléfono roto sólo cubre a los choferes cuya unidad
   reporta.
2. **Android o iPhone.** iOS no tiene Background Sync, Safari borra IndexedDB a
   los 7 días sin interacción, y la PWA instalada usa un almacenamiento
   **distinto** del de la pestaña. Puede convertir un detalle en un rediseño.
3. **Quién custodia la clave privada del backup.** Sigue sin definirse, pero ya
   no bloquea: `tools/generar_claves_backup.php` la genera con un comando y el
   RUNBOOK trae la recomendación (dos copias en manos distintas más una
   impresa). Lo que falta es que alguien la tome y quede anotado.
4. **Las 5 coordenadas sospechosas** del dataset: dos con precisión insuficiente,
   Aimara/Melo compartiendo coordenada siendo lugares distintos, y Centro
   Odontológico en dos puntos a 1,8 km. Es trabajo de campo, no de código.
