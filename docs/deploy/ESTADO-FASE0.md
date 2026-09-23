# Estado de la Fase 0

Rama `plataforma-fase0`. Referencia: los 19 pasos del plan aprobado.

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
| 16 | Planificación del día y cierre | Cron idempotente; no deja cerrar con paradas sin resolver |
| 17 | Wialon del lado del servidor | Llamada real a `hst-api.wialon.us`: **probado que no hay CORS desde el servidor** |
| 18 | Backup cifrado fuera del proveedor | **Restauración completa**: descifrado, HMAC, carga en base limpia, 10 tablas coinciden |

## Pendiente

| # | Paso | Por qué |
|---|---|---|
| 1 | **Preflight en hPanel** | Necesita acceso al panel. Todo el procedimiento está en `RUNBOOK.md` §1 |
| 15 | Cámara y firma (captura) | El **servidor está hecho y probado** (`sync_adjunto` con trozos reanudables); falta la captura en el teléfono: comprimir, orientar, sellar y el pad de firma |
| 19 | **Aceptación con chofer y camioneta** | Necesita una jornada real. Criterio en el plan y en `RUNBOOK.md` |

### Deuda conocida, anotada a propósito

- La cantidad y el motivo se piden con `prompt()`. Funciona, pero es pobre para
  usar con guantes: conviene reemplazarlo por campos propios.
- No hay mapa offline (R8). El modo por defecto es lista, que funciona igual
  arriba del cerro.
- El conciliador fino teléfono vs. flota (parada por parada) no está: se
  guardan las posiciones y los km, que es lo que permite reconstruir una
  jornada, pero no se computa la doble evidencia por parada.

## Lo que NO se puede hacer sin decisiones del cliente

Está todo en `RUNBOOK.md` §1.3. Lo que más pesa:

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
