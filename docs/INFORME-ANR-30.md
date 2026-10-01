# Informe de avance — hito del 30 %

**Programa de Fortalecimiento de la Economía del Conocimiento · Presupuesto 2 (Honorarios y servicios tercerizados)**

| | |
|---|---|
| **Empresa beneficiaria** | CAMCA S.A.S. — CUIT 30-71792648-6 |
| **Proveedor** | CIAF Consultora Integral (San Juan) — Cotización N.º 022 |
| **Proyecto** | Plataforma de trazabilidad de servicios en campo (700 h, 6 meses) |
| **Fecha de corte** | 23/09/2026 |
| **Responsable** | Walter David Jalaf Perez — Líder de Productos y Transformación Digital, CIAF |
| **Avance declarado** | **212 h de 700 h = 30,3 %** |

---

## 1. Resumen

Se completó y verificó el **núcleo del Objetivo 1** (trazabilidad Registro 23 → Registro 28,
captura móvil offline-first, flujo de estados del trabajo y vista de desvíos). Eso equivale a
**212 de las 700 horas** presupuestadas: la base de la plataforma (Fase 0, 100 h) más el bloque A
de la Fase 1 (pasos F1.1 a F1.10, 112 h).

Criterio de cómputo: **una hora cuenta sólo si el paso que la respalda tiene una verificación
ejecutable que corre en verde** (script de prueba, prueba negativa cuando corresponde). Las horas
de trabajo que dependen de personas y todavía no se hicieron —preflight del hosting y jornada de
aceptación con un chofer— **no se computan** (ver §7).

El cierre del bloque incluyó una **revisión adversarial** del código (seguridad y corrección)
que encontró 10 grupos de defectos, dos de ellos críticos. Todos fueron corregidos y tienen su
propia prueba antes de declarar el hito (§5).

---

## 2. Avance contra el presupuesto

### 2.1 Por bloque del plan de trabajo

| Bloque | Objetivo | Horas presupuestadas | Hechas y verificadas | % del total (700 h) |
|---|---|---:|---:|---:|
| Fase 0 — base de la plataforma (código) | Obj. 1 | 100 | 100 | 14,3 % |
| Fase 0 — preflight y aceptación con chofer (requieren personas) | Obj. 1 | 10 | 0 | — |
| **Fase 1 — bloque A (F1.1 a F1.10)** | **Obj. 1** | **112** | **112** | **16,0 %** |
| Fase 2 — remito digital y certificación | Obj. 2 | 125 | 0 | — |
| Fase 3 — facturación, logística y dashboards | Obj. 3 y 4 | 225 | 0 | — |
| Fase 4 — ISO 14001, piloto de IA y cierre | Obj. 5 | 128 | 0 | — |
| **Total** | | **700** | **212** | **30,3 %** |

### 2.2 Por objetivo del Presupuesto 2

| Objetivo | Horas presupuestadas | Horas ejecutadas | Avance del objetivo |
|---|---:|---:|---:|
| Obj. 1 — Núcleo de trazabilidad R23 → R28, captura offline-first, desvíos y estados | 250 | 212 | 84,8 % |
| Obj. 2 — Remito digital, firma del cliente y certificación | 125 | 0 | 0 % |
| Obj. 3 — Motor de facturación por ejecución verificada | 120 | 0 | 0 % |
| Obj. 4 — Logística de cuadrillas, equipos y traslados; dashboards | 105 | 0 | 0 % |
| Obj. 5 — Control operacional ISO 14001 y piloto de IA | 100 | 0 | 0 % |
| **Total** | **700** | **212** | **30,3 %** |

Las 38 h restantes del Objetivo 1 son las 10 h de Fase 0 que requieren personas y las 28 h de
cierre del proyecto (manuales por rol, documentación técnica, aceptación integral e informe
final), que el plan ubica al final (paso F4.6).

### 2.3 Valorización de referencia

Todo lo ejecutado corresponde al Objetivo 1, cuya tarifa combinada es de **$15.600/h**
($3.900.000 / 250 h).

| Concepto | Monto |
|---|---:|
| 212 h × $15.600/h | **$3.307.200** |
| Participación sobre el total de honorarios ($10.800.000) | 30,6 % |
| Parte ANR (69,44 %) | $2.296.667 |
| Contraparte CAMCA (30,56 %) | $1.010.533 |

> La valorización es una referencia proporcional al presupuesto. El plan de trabajo registra las
> horas por paso, **no** su reparto entre el perfil Senior y el Semi-Senior; si la rendición exige
> ese desglose, hay que completarlo aparte.

---

## 3. Qué se construyó

### 3.1 Fase 0 — base de la plataforma (100 h)

| Componente | Qué hace |
|---|---|
| Núcleo del backend (PHP) | API con ruteo, errores en JSON, rate limit por identidad; scripts de cron inaccesibles por HTTP |
| Base de datos (MySQL/MariaDB) | Runner de migraciones que sólo acepta cambios aditivos y rechaza archivos truncados o destructivos. Hoy: 14 migraciones y 30 tablas |
| Dataset real normalizado | 65 paradas, 6 rutas, 78 baños y 202,6 km del prototipo de CAMCA, con seed idempotente |
| Identidad | Ingreso por PIN sobre dispositivo enrolado, bloqueo escalonado, permisos por rol |
| App de campo (PWA) | Abre **sin señal** (service worker), guarda todo en el teléfono y lo envía cuando hay conexión; la cola de salida no se pierde aunque se cierre la sesión |
| Sincronización | Dos carriles: datos en lotes idempotentes y fotos por trozos con reanudación tras un corte |
| Motor de permanencia | Decide si el camión *estuvo* en una parada o sólo pasó de largo (radio por sitio, fixes imprecisos, agujeros de señal) |
| Cámara y firma | Foto comprimida con sello de fecha, hora y ubicación; firma del cliente como vector |
| Planificación del día y cierre | La jornada no se puede cerrar con paradas sin resolver |
| Flota (Wialon) | Consulta del lado del servidor; el token de la flota nunca llega al navegador |
| Backup cifrado | Copia cifrada que sale del proveedor de hosting, con restauración completa probada |
| Panel de oficina | Cierre del día, última posición de la flota y consultas del sitio web |
| Formulario de contacto del sitio | Se corrigió un defecto por el que **todas** las consultas se perdían en silencio |

### 3.2 Fase 1 — bloque A (112 h)

| Paso | Entregable | h | Commit |
|---|---|---:|---|
| F1.1 | Cierre de deuda de Fase 0: cero diálogos nativos del navegador en la app, estado documentado | 6 | `045aff2` |
| F1.2 | **Modelo R23/R28 versionado.** Un registro emitido guarda los valores y la versión del formulario con la que se emitió: cambiar el formulario no altera lo emitido | 14 | `61e6f08` |
| F1.3 | **Máquina de estados del trabajo**: planificado → asignado → en curso → ejecutado → verificado → certificado → facturable → facturado, más reprogramado/anulado con motivo obligatorio. Una sola función de transición, cada cambio auditado | 12 | `065b5ba` |
| F1.4 | **Numeración formal R23/R28**: correlativa por serie, sin huecos, transaccional; un anulado no libera su número | 6 | `aa89258` |
| F1.5 | **Conciliador teléfono vs. flota**: cada parada queda como doble evidencia, sólo flota, sólo teléfono o contradicción | 16 | `ba6d242` |
| F1.6 | **Vista de desvíos planificado vs. ejecutado**: omitidas, fuera de horario, cantidad distinta, fuera de orden, km; por día, semana, ruta y cliente | 16 | `f9c2f43` |
| F1.7 | **Emisión de R23/R28** en HTML imprimible (A4) y PDF, con número, versión de formulario y evidencias | 12 | `33d5f24` |
| F1.8 | **Mapa de la jornada offline**: paradas, base y posición, sin depender de señal ni de un proveedor de mapas; la lista sigue siendo el modo por defecto | 16 | `8f3d95b` |
| F1.9 | **Política de seguridad de contenido (CSP) en modo estricto** en todas las páginas, y procedimiento de preview | 6 | `29ab4b1` |
| F1.10 | **Aceptación automatizada del Objetivo 1**: una jornada completa de punta a punta —planificar, capturar sin señal, sincronizar, conciliar, detectar desvíos, emitir R28— con servidor, base de datos y navegador reales | 8 | `e8d2c22` |
| | **Total** | **112** | |

Revisión adversarial y correcciones: commits `4b77088`, `fce403e` y `9409942`.

---

## 4. Cómo se verificó cada paso

| Paso | Prueba | Qué demuestra |
|---|---|---|
| F1.1 | `npm run prueba:ui` | Cero diálogos nativos en toda la corrida, más una prueba negativa que rompe el build si vuelve alguno |
| F1.2 | `npm run prueba:formularios` (31 comprobaciones) | Las migraciones aplican desde base vacía y sobre la de Fase 0; publicar una v2 del formulario no altera lo emitido |
| F1.3 | `npm run prueba:flujo` | La matriz **completa** de 10 × 10 transiciones: las ilegales se rechazan; historial reconstruible; concurrencia entre dos conexiones reales |
| F1.4 | `npm run prueba:numeracion` | 50 emisiones en 50 procesos concurrentes → 50 números consecutivos y únicos; el detector de huecos encuentra uno fabricado a propósito |
| F1.5 | `npm run prueba:conciliacion` (41 comprobaciones) | Las cuatro clases, que sin cobertura de flota **no** se inventa una contradicción, e idempotencia sobre la ruta real del lunes |
| F1.6 | `npm run prueba:desvios` | Una jornada sembrada con 10 desvíos conocidos devuelve exactamente esos 10; una jornada correcta devuelve 0 |
| F1.7 | `npm run prueba:documento` (39 comprobaciones) | HTML y PDF válidos; corregir la jornada y publicar una v2 del formulario deja ambos archivos **idénticos byte a byte** |
| F1.8 | `npm run corredor` + `npm run prueba:ui` | Corredor medido (1.815 teselas ≈ 25 MB, lo que decidió el diseño); el mapa no hace pedidos a la red |
| F1.9 | `npm run prueba:csp` | 13 páginas recorridas con la política en enforce: cero violaciones, cero errores de JavaScript |
| F1.10 | `npm run aceptacion` | La jornada completa de punta a punta en verde |

La suite completa corre con `npm run prueba:todo`.

### 4.1 Corrida de control al corte (23/09/2026, commit `d20bfdc`)

| Verificación | Resultado |
|---|---|
| `npm run guard` (reglas duras de la plataforma) | Verde |
| `npm test` (invariantes del dataset real y motor de permanencia) | Verde |
| `npm run build` (14 páginas, 16 endpoints, 14 migraciones, CSP con 66 hashes) | Verde |
| `npm run prueba:ui` (65 comprobaciones sobre Chromium) | Verde |
| `npm run prueba:csp` | Verde (en una primera corrida hubo un timeout de navegación al abrir el panel de oficina; la repetición pasó completa) |
| Pruebas de backend (`prueba:formularios`, `flujo`, `numeracion`, `conciliacion`, `desvios`, `documento`) y `aceptacion` | Verdes al cerrar cada paso. **No se re-corrieron en esta corrida de control** porque el equipo donde se hizo no tiene PHP ni MariaDB instalados |

---

## 5. Lo que encontraron las pruebas

Las pruebas no son un trámite: encontraron defectos que no se veían usando la aplicación.

| Paso | Defecto encontrado y corregido |
|---|---|
| F1.4 | Dos **bloqueos mutuos (deadlocks)** reales de la base de datos bajo 50 emisiones concurrentes |
| F1.5 | Paradas del dataset real que **comparten coordenada**: una se llevaba la evidencia de la otra |
| F1.6 | Una parada atendida a las 23:30 está fuera de horario **y** fuera de secuencia: son dos desvíos distintos y el sistema debe informar ambos |
| F1.7 | La nota de un campo se imprimía bajo un «No», diciendo lo contrario de la respuesta, en un documento que ve el cliente |
| F1.9 | La política de seguridad rompía el mapa de la página de contacto; sólo se detectaba leyendo la consola |
| F1.10 | Después de la primera parada el botón «Confirmar» quedaba inactivo: **un chofer podía cerrar una sola parada por sesión**, sin aviso |

### 5.1 Revisión adversarial del bloque

| # | Hallazgo | Gravedad |
|---|---|---|
| 1 | Un trabajo cerrado como **no hecho** podía llegar hasta «facturado» | Crítica |
| 2 | Se podía marcar un trabajo como verificado **sin ninguna evidencia** | Crítica |
| 3 | Un chofer podía cerrar la jornada de otro y la auditoría se la atribuía a él | Alta |
| 4 | La app (ingreso por PIN y firma del cliente) se podía embeber en un sitio ajeno (*clickjacking*) | Alta |
| 5 | El endpoint de emisión de registros fallaba con números grandes | Alta |
| 6 | El conciliador marcaba contradicciones falsas todos los días | Alta |
| 7 | Una doble evidencia se podía acreditar al cliente equivocado | Alta |
| 8 | El R28 podía informar una hora de arribo que no correspondía a la visita | Media |
| 9 | Una sola parada adelantada generaba diez desvíos falsos | Media |
| 10 | Cinco defectos menores (informes por cliente, jornadas sin paradas, validación de fechas, detector de huecos, redacción de logs) | Media |

Todos corregidos y con prueba propia. La misma revisión confirmó la **ausencia** de inyección SQL,
XSS en el documento imprimible, *path traversal* e inyección en el PDF.

---

## 6. Decisiones adoptadas por defecto (co-desarrollo con CAMCA)

El proyecto se formuló como co-desarrollo: CAMCA define y valida los flujos. Para no detener el
desarrollo, cuando faltaba una definición se adoptó un supuesto **reversible y configurable**,
documentado en `docs/SUPUESTOS.md` para que CAMCA lo valide.

| # | Definición pendiente de CAMCA | Supuesto adoptado |
|---|---|---|
| S1 | Teléfonos Android o iPhone | Funciona en ambos, sin depender de funciones que iOS no tiene |
| S2 | Cuántas unidades reportan GPS | Funciona con cualquier cantidad, incluso ninguna, y lo informa |
| S3 | Razón social en los documentos | CAMCA S.A.S., CUIT 30-71792648-6, configurable |
| S4 | Contenido exacto de R23 y R28 | Esquema propuesto a partir del dataset real, **versionado**: CAMCA lo valida sin tocar código |
| S5 | Formato PDF | HTML imprimible como fuente única y PDF generado sin dependencias externas |
| S7 | Proveedor de mapas | Mapa propio de la jornada, sin teselas; la lista sigue siendo el modo por defecto |

---

## 7. Pendientes y alcance de lo declarado

### 7.1 Lo que no se computa en el 30 %

- **Preflight del hosting** (Hostinger): requiere acceso al panel de administración.
- **Aceptación en campo** con un chofer y una camioneta: media ruta real sin señal, 6 paradas, foto
  y firma en al menos 3.

Son las 10 h de Fase 0 que dependen de personas. Se computarán cuando se realicen.

### 7.2 Estado de puesta en producción

La plataforma está **construida y verificada en entorno de desarrollo; todavía no está en
producción.** Para publicarla hace falta que CAMCA o quien administre el hosting resuelva:

| # | Qué | Responsable |
|---|---|---|
| H1 | Preflight del hosting (versión de PHP, extensiones, crons, cabeceras) | Administrador de hPanel |
| H2 | Crear la base de datos y cargar la configuración privada | Administrador de hPanel |
| H3 | Casilla de correo del dominio con SPF y DKIM | Administrador de hPanel |
| H4 | Token de solo lectura de la flota (Wialon) | CAMCA |
| H6 | Custodia de la clave privada del backup | Dirección de CAMCA |

### 7.3 Definiciones que CAMCA debe validar

- Contenido de los formularios R23 y R28 (S4).
- Inventario de teléfonos (S1) y cantidad de unidades con GPS (S2).
- Corrección en el terreno de 5 coordenadas del dataset con precisión insuficiente o duplicadas.
- Normalización de clientes (49 sin CUIT; «Terusi», «Terusi Costanera» y «Terusi UCC»
  probablemente sean el mismo).
- Marco legal de la posición del vehículo (Ley 25.326): define cuánto tiempo se guardan las posiciones.

El detalle completo está en `docs/PENDIENTES-HUMANOS.md`.

---

## 8. Próximos pasos

**Fase 2 — Remito digital y certificación (Objetivo 2, 125 h):**

1. Remito digital generado desde la ejecución verificada.
2. Conformidad del cliente: firma, aclaración, observaciones y rechazo con motivo, sin señal.
3. Certificación: hash SHA-256 encadenado por remito y firma Ed25519 del servidor.
4. Verificación pública por código y QR en el PDF.
5. Anclaje externo del hash diario y auditoría consultable.
6. Aceptación automatizada del Objetivo 2.

Hasta que exista la firma criptográfica del paso 3, ningún documento de la plataforma se
presenta como «certificado».

---

## Anexo — Documentación de respaldo en el repositorio

| Documento | Contenido |
|---|---|
| `docs/PLAN-MAESTRO.md` | Plan de las 700 h, protocolo de trabajo y tabla de avance |
| `docs/deploy/ESTADO-FASE0.md` | Detalle de los 19 pasos de la Fase 0 y su verificación |
| `docs/SUPUESTOS.md` | Supuestos adoptados en nombre de CAMCA y cómo revertir cada uno |
| `docs/PENDIENTES-HUMANOS.md` | Tareas que requieren personas |
| `docs/deploy/RUNBOOK.md` | Procedimiento de puesta en producción |
| `docs/deploy/STAGING.md` | Preview y checklist de salida |
| `tools/` | Scripts de prueba citados en §4 |
