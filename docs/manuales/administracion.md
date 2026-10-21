# Manual de administración

Administración puede todo lo de la coordinación (ver
[`coordinacion.md`](coordinacion.md)) y además lo que mueve plata, da accesos
o cierra algo del sistema de gestión. Todo lo que se hace queda en la
auditoría con el nombre de quien lo hizo.

---

## Usuarios

- **Agregar un usuario**: *Chofer* (sin contraseña: entra con código y PIN;
  atalo a su ficha de Recursos para que la planificación sepa si tiene la
  licencia al día) o *Coordinación* / *Administración* (con email: la
  contraseña se genera y **se muestra una sola vez**; pasala por un canal
  seguro).
- **Nueva contraseña**: para quien la perdió. Corta sus sesiones abiertas.
- Para **regenerar una contraseña** y para **dar de alta, de baja o reactivar a
  alguien de administración**, la pantalla te pide **tu** contraseña: con una
  sesión robada no alcanza para dejar afuera a los demás administradores.
- **Dar de baja**: corta sesiones, teléfonos y códigos sin usar. Nadie se da
  de baja a sí mismo y siempre queda al menos un administrador.

## Clientes y portal

- Completar **CUIT** (se valida el dígito), razón social, condición de IVA y
  domicilio fiscal: sin eso no se puede facturar, y la lista dice qué le falta
  a cada uno.
- **Fusionar** duplicados («Terusi» / «Terusi Costanera»): primero se mira qué
  se mueve y después se confirma. Se puede deshacer.
- **Acceso al portal**: en la ficha del cliente, un email → contraseña
  generada, mostrada una vez. Quitar el acceso corta la sesión en el acto.
- **Contrato y cobro** (Fase 6), en la ficha del cliente (**Clientes** →
  **Editar** → **Contrato y cobro**, al final):
  - **Agregar un contrato**: N.º de contrato u orden de compra, proyecto,
    moneda (pesos o dólares), monto neto total sin IVA (optativo, se escribe
    como 1.234.567,89) y desde qué día vale. Un cliente tiene un contrato por
    día: para cargar uno nuevo, primero se **Corrige** el anterior con su
    fecha de fin. Lo usa la certificación con importes.
  - **Cambiar el cobro**: desde qué mes se le cobra **por visita** (como a
    todos, sin cargar nada), **por abono mensual** (el parque de baños, con
    la certificación; hace falta la casilla **Baño por baño**) o **con otra
    app (externo)**, con el motivo. Vale hasta el próximo cambio cargado. Los
    remitos de un mes con abono o externo no aparecen en **Facturación**. Un
    mes que ya tiene remitos en una propuesta por visita no cambia: primero
    se descarta la propuesta.
- **Parque de baños** (Fase 6), en **Campañas**: lo carga coordinación (ver
  su manual). Administración puede **Corregir** o **Anular** cualquier
  entrega o retiro, siempre con el motivo; coordinación, sólo lo que cargó
  en el último día. Nada se borra: lo anulado queda a la vista con quién y
  por qué. Un punto dado de baja no cambia su parque: para corregirlo se lo
  vuelve a dar de alta, se corrige y se lo da de baja otra vez.

## Tarifas y facturación

1. **Tarifas**: precio por cliente y servicio, con vigencia, mínimo y
   adicionales. Una tarifa nueva no puede pisar otra.
2. **Facturación** → **Ver qué entra** → **Armar la propuesta**: sólo trabajo
   **certificado**, cada línea con su remito, IVA calculado sobre el total.
3. Revisar y **Aprobar**: la propuesta aprobada **ya no se edita**. Un error
   se corrige con una **nota de crédito o débito** (**Emitir la nota**).
4. **Bajar comprobantes** y **Bajar el detalle por línea**: los CSV para el
   sistema contable (cuadran al centavo; la última fila es de control).

La factura fiscal ante ARCA se sigue emitiendo en el sistema contable (S6).

## Sistema de gestión ambiental

- **Documentos controlados**: aprobar (**no** lo que elaboraste vos),
  devolver con motivo, **Revisada sin cambios: confirmar vigencia** cuando
  llega la fecha de revisión, y **Retirar** lo que ya no rige.
- **No conformidades**: la verificación de eficacia es tuya. Decí cómo lo
  comprobaste; **Fue eficaz: cerrar** o **No fue eficaz: volver a
  tratamiento** (pide otra acción correctiva). Anular, con motivo.
- **Disposición de efluentes**: cargar y mantener las **plantas habilitadas**
  (número y vencimiento de la habilitación: una planta vencida no puede
  recibir), y **Anular** una descarga mal cargada.

## Los Azules

**Qué clientes van baño por baño.** En la ficha del cliente, *registro por
unidad*: el teléfono pide cada baño por su número con dos fotos en vez de una
cantidad (supuesto S29). Los puntos del cliente se cargan como sitios y sus
baños, con el número que tienen pintado, como equipos en **Recursos** (H26).

**Valores que se pueden cambiar** (en `config.php`, los pone CIAF):

| Clave | Qué es | Hoy |
|---|---|---|
| `informe_turno.dias_enlace` | Días que vale el enlace del informe del turno que se manda por WhatsApp | 7 |
| `odometro.tolerancia` | Diferencia entre los km del tablero y los del GPS que se acepta sin marcarla | 10 % |
| `odometro.tope_diario_km` | Km en un día que la app pide revisar | 1.000 |
| `combustible.tope_litros` | Litros de una carga que no entran en un tanque | 400 |
| `campo.agregar_paradas` | Si el chofer puede agregar un punto en una campaña | sí |
| `unidades.fotos_por_banio` | Fotos que pide cada baño | 2 |

**Importar los turnos de la app de Juli** (optativo, S27). Sirve para que lo
ya cargado en la app anterior quede en la plataforma y entre en la
certificación. Se corre desde la consola del servidor:

1. En **Planificación**, una campaña de Los Azules que cubra esas fechas, con
   su sitio y su camioneta.
2. Un mapa en CSV para lo que la app de Juli tiene escrito a mano, de tres
   columnas: `chofer`, `patente` o `ubicacion`; lo que dice la app; y lo
   que es en la plataforma. Por ejemplo `ubicacion,campamento 1,Los Azules - Km 0`.
3. Primero **simular**:
   `JULI_SUPABASE_CLAVE=<clave> php api/cli/importar_juli.php --campana=<id> --desde=2026-09-01 --hasta=2026-09-30 --url=https://<proyecto>.supabase.co --mapa=mapa.csv --simular`.
   Dice cuántos turnos, baños, desagotes, fotos y cargas entrarían, y avisa,
   con la fila, lo que no puede importar (un chofer que no es usuario, una
   cámara sin litros, un día fuera de la campaña) y los lugares que irían al
   sitio de la campaña.
4. Ajustar el mapa y correrlo sin `--simular`. Correrlo de nuevo no
   duplica nada. La clave del Supabase la da Juli (H23) y no se escribe en la
   línea de comandos: va en la variable `JULI_SUPABASE_CLAVE`.

Los km y la hora de fin no se importan: la app de Juli no los guardaba. Esos
turnos quedan marcados «app anterior».

**Leer la app de certificación de Juli** (Fase 6, sólo lectura). Antes de
importar la app con la que hoy se certifica Los Azules, se mira qué tiene. No
escribe nada, ni en la plataforma ni en la app. Hace falta un usuario de la
app (H29): su correo va en `CERT_SUPABASE_USUARIO`, su contraseña en
`CERT_SUPABASE_CLAVE` y la clave pública de la página en
`CERT_SUPABASE_ANON`, nunca en la línea de comandos:

`php api/cli/importar_certificacion.php --leer --url=https://<proyecto>.supabase.co`

Dice cuántos contratos, tarifas, renglones del parque, servicios y
certificados hay; las tarifas en 0 («sin precio»); los meses ya certificados
y el mes de corte que propone (el siguiente al último); cada texto de
ubicación y de destino con sus variantes de escritura; los renglones del
parque que se superponen (la app los suma); y si las fotos se pueden bajar.
Si dice «falta de acceso», ese usuario no ve las tablas: la app no está
vacía. Si Juli exporta las tablas a CSV desde el panel de Supabase, va
`--csv=<carpeta>` en vez de `--url` y no hace falta ningún usuario (las fotos
se bajan aparte).

## Lo que hay que mirar de vez en cuando

| Cada | Qué |
|---|---|
| Día | Que llegue el mail del **ancla** (la huella diaria de los registros). Guardalos: son la prueba si alguna vez alguien altera la base. |
| Semana | **Auditoría → Verificar cadenas** tiene que dar todo bien. |
| Mes | Que los backups cifrados sigan llegando al repositorio privado, y probar restaurar uno al año (`docs/deploy/RUNBOOK.md` §3.4). |
| Cuando cambie | La clave de la API de Claude, el token de Wialon, la razón social impresa, los litros por baño o el plazo de descarga: se cambian en `camca_priv/config.php` (ver `docs/tecnica/REFERENCIA.md`). |
