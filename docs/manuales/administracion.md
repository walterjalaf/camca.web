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

## Lo que hay que mirar de vez en cuando

| Cada | Qué |
|---|---|
| Día | Que llegue el mail del **ancla** (la huella diaria de los registros). Guardalos: son la prueba si alguna vez alguien altera la base. |
| Semana | **Auditoría → Verificar cadenas** tiene que dar todo bien. |
| Mes | Que los backups cifrados sigan llegando al repositorio privado, y probar restaurar uno al año (`docs/deploy/RUNBOOK.md` §3.4). |
| Cuando cambie | La clave de la API de Claude, el token de Wialon, la razón social impresa, los litros por baño o el plazo de descarga: se cambian en `camca_priv/config.php` (ver `docs/tecnica/REFERENCIA.md`). |
