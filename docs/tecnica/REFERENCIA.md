# Referencia técnica (generada)

Generada por `node tools/doc_tecnica.mjs` desde el código. **No se edita a mano**: se regenera. La explicación de por qué las cosas son así está en `docs/TECNICO.md`.

## Rutas de la API (`/api/v1`)

| Método | Ruta | Handler | Roles | Límite | CSRF |
|---|---|---|---|---|---|
| GET | `/health` | health | publico | — | — |
| POST | `/contacto` | contacto | publico | 20/1 h por ip | no |
| POST | `/auth/pin` | auth_pin | publico | 200/1 h por ip | no |
| POST | `/auth/clave` | auth_clave | publico | 200/1 h por ip | no |
| POST | `/auth/salir` | auth_sesion | chofer, supervisor, cliente | — | sí |
| POST | `/dispositivo/reclamar` | dispositivo | publico | 60/1 h por ip | no |
| POST | `/dispositivo/codigo` | dispositivo | supervisor | — | sí |
| GET | `/dia` | bootstrap_dia | chofer | 120/1 h por usuario | — |
| POST | `/sync/lote` | sync_batch | chofer | 600/1 h por dispositivo | sí |
| POST | `/sync/adjunto` | sync_adjunto | chofer | 3000/1 h por dispositivo | sí |
| GET | `/sync/estado` | sync_status | chofer | — | — |
| POST | `/jornada/cerrar` | jornada | chofer | — | sí |
| GET | `/evidencia/{uuid}` | evidencia | chofer, supervisor | — | — |
| GET | `/turno/{uuid}/informe` | informe_turno | chofer, supervisor | 120/1 h por usuario | — |
| POST | `/turno/{uuid}/enlace` | informe_turno | chofer, supervisor | 120/1 h por usuario | sí |
| GET | `/informe-turno/{uuid}` | informe_turno | publico | 300/1 h por ip | — |
| GET | `/jornadas` | jornada | supervisor | — | — |
| GET | `/flota` | flota | supervisor | — | — |
| GET | `/flota/recorrido` | flota | supervisor | 600/1 h por usuario | — |
| GET | `/tesela/{z}/{x}/{y}` | tesela | supervisor | 3000/1 h por usuario | — |
| GET | `/consultas` | consultas | supervisor | — | — |
| GET | `/desvios` | desvios | supervisor | 240/1 h por usuario | — |
| POST | `/registro` | registro | supervisor | — | sí |
| GET | `/registro/{id}` | registro | supervisor | — | — |
| GET | `/trabajos` | trabajos | supervisor | — | — |
| POST | `/trabajo/mover` | trabajos | supervisor | — | sí |
| POST | `/remito` | remito | supervisor | — | sí |
| GET | `/remito/{id}` | remito | supervisor | — | — |
| GET | `/certificaciones-mensuales` | certificacion_mensual | supervisor | — | — |
| GET | `/certificacion-mensual/previa` | certificacion_mensual | supervisor | 240/1 h por usuario | — |
| POST | `/certificacion-mensual` | certificacion_mensual | supervisor | — | sí |
| GET | `/certificacion-mensual/{id}` | certificacion_mensual | supervisor | — | — |
| GET | `/auditoria` | auditoria | supervisor | 120/1 h por usuario | — |
| GET | `/clientes` | clientes | supervisor | — | — |
| POST | `/cliente` | clientes | supervisor | — | sí |
| POST | `/cliente/nuevo` | clientes | supervisor | — | sí |
| POST | `/sitio` | clientes | supervisor | — | sí |
| POST | `/sitio/estado` | clientes | supervisor | — | sí |
| POST | `/contrato` | clientes | admin | 120/1 h por usuario | sí |
| POST | `/cliente/cobro` | clientes | admin | 120/1 h por usuario | sí |
| POST | `/clientes/fusion` | clientes | admin | — | sí |
| POST | `/clientes/fusion/deshacer` | clientes | admin | — | sí |
| GET | `/tarifas` | tarifas | supervisor | — | — |
| GET | `/tarifa/cotizar` | tarifas | supervisor | — | — |
| POST | `/tarifa` | tarifas | admin | — | sí |
| POST | `/tarifa/cerrar` | tarifas | admin | — | sí |
| GET | `/facturacion` | facturacion | supervisor | — | — |
| GET | `/facturacion/previa` | facturacion | supervisor | — | — |
| GET | `/facturacion/exportar` | facturacion | admin | — | — |
| GET | `/facturacion/{id}` | facturacion | supervisor | — | — |
| POST | `/facturacion` | facturacion | admin | — | sí |
| POST | `/facturacion/descartar` | facturacion | admin | — | sí |
| POST | `/facturacion/aprobar` | facturacion | admin | — | sí |
| POST | `/facturacion/quitar` | facturacion | admin | — | sí |
| POST | `/facturacion/ajuste` | facturacion | admin | — | sí |
| GET | `/recursos` | recursos | supervisor | — | — |
| POST | `/recursos/persona` | recursos | admin | — | sí |
| POST | `/recursos/vehiculo` | recursos | admin | — | sí |
| POST | `/recursos/activos` | recursos | admin | — | sí |
| POST | `/recursos/activo/mover` | recursos | supervisor | — | sí |
| POST | `/recursos/activo/estado` | recursos | supervisor | — | sí |
| POST | `/recursos/vencimiento` | recursos | supervisor | — | sí |
| POST | `/recursos/cuadrilla` | recursos | supervisor | — | sí |
| POST | `/recursos/cuadrilla/miembro` | recursos | supervisor | — | sí |
| POST | `/recursos/cuadrilla/quitar` | recursos | supervisor | — | sí |
| GET | `/asignaciones` | asignaciones | supervisor | — | — |
| POST | `/asignacion` | asignaciones | supervisor | — | sí |
| POST | `/asignacion/cancelar` | asignaciones | supervisor | — | sí |
| POST | `/campana` | asignaciones | supervisor | — | sí |
| POST | `/campana/cancelar` | asignaciones | supervisor | — | sí |
| GET | `/campanas/dia` | campanas | supervisor | — | — |
| GET | `/campanas/fuera-inventario` | campanas | supervisor | — | — |
| POST | `/campanas/conciliar` | campanas | supervisor | — | sí |
| GET | `/campanas/consumo` | campanas | supervisor | 240/1 h por usuario | — |
| GET | `/parque` | parque | supervisor | — | — |
| POST | `/parque/movimiento` | parque | supervisor | 240/1 h por usuario | sí |
| POST | `/parque/anular` | parque | supervisor | 240/1 h por usuario | sí |
| GET | `/indicadores` | indicadores | supervisor | — | — |
| GET | `/portal` | portal | cliente | 120/1 h por usuario | — |
| GET | `/portal/remito/{id}` | portal | cliente | 300/1 h por usuario | — |
| GET | `/portal/certificacion/{id}` | portal | cliente | 300/1 h por usuario | — |
| POST | `/clientes/acceso` | clientes | admin | — | sí |
| POST | `/clientes/acceso/baja` | clientes | admin | — | sí |
| GET | `/sga/documentos` | sga_documentos | supervisor | — | — |
| GET | `/sga/documento/{id}` | sga_documentos | supervisor | — | — |
| POST | `/sga/documento` | sga_documentos | supervisor | — | sí |
| POST | `/sga/documento/{id}/version` | sga_documentos | supervisor | — | sí |
| POST | `/sga/documento/{id}/destinatarios` | sga_documentos | supervisor | — | sí |
| POST | `/sga/documento/{id}/confirmar` | sga_documentos | admin | — | sí |
| POST | `/sga/documento/{id}/retirar` | sga_documentos | admin | — | sí |
| GET | `/sga/version/{id}/archivo` | sga_documentos | supervisor | — | — |
| POST | `/sga/version/{id}/archivo` | sga_documentos | supervisor | 60/1 h por usuario | sí |
| POST | `/sga/version/{id}/enviar` | sga_documentos | supervisor | — | sí |
| POST | `/sga/version/{id}/descartar` | sga_documentos | supervisor | — | sí |
| POST | `/sga/version/{id}/conocimiento` | sga_documentos | supervisor | — | sí |
| POST | `/sga/version/{id}/devolver` | sga_documentos | admin | — | sí |
| POST | `/sga/version/{id}/aprobar` | sga_documentos | admin | — | sí |
| GET | `/ambiental` | ambiental | supervisor | 240/1 h por usuario | — |
| GET | `/ambiental/trazabilidad` | ambiental | supervisor | 240/1 h por usuario | — |
| GET | `/ambiental/registro` | ambiental | supervisor | 120/1 h por usuario | — |
| POST | `/ambiental/descarga` | ambiental | supervisor | — | sí |
| POST | `/ambiental/descarga/anular` | ambiental | admin | — | sí |
| POST | `/ambiental/planta` | ambiental | admin | — | sí |
| GET | `/sga/nc` | no_conformidades | supervisor | — | — |
| GET | `/sga/nc/{id}` | no_conformidades | supervisor | — | — |
| POST | `/sga/nc` | no_conformidades | supervisor | — | sí |
| POST | `/sga/nc/{id}/causa` | no_conformidades | supervisor | — | sí |
| POST | `/sga/nc/{id}/accion` | no_conformidades | supervisor | — | sí |
| POST | `/sga/nc/{id}/verificacion` | no_conformidades | supervisor | — | sí |
| POST | `/sga/nc/{id}/eficacia` | no_conformidades | admin | — | sí |
| POST | `/sga/nc/{id}/anular` | no_conformidades | admin | — | sí |
| GET | `/sga/nc/accion/{id}/archivo` | no_conformidades | supervisor | — | — |
| POST | `/sga/nc/accion/{id}/archivo` | no_conformidades | supervisor | 60/1 h por usuario | sí |
| POST | `/sga/nc/accion/{id}/cumplir` | no_conformidades | supervisor | — | sí |
| POST | `/sga/nc/accion/{id}/descartar` | no_conformidades | supervisor | — | sí |
| GET | `/ocr/remitos` | ocr | supervisor | — | — |
| GET | `/ocr/remito/{id}` | ocr | supervisor | — | — |
| GET | `/ocr/remito/{id}/imagen` | ocr | supervisor | — | — |
| POST | `/ocr/remito` | ocr | supervisor | 120/1 h por usuario | sí |
| POST | `/ocr/remito/{id}/reprocesar` | ocr | supervisor | 60/1 h por usuario | sí |
| POST | `/ocr/remito/{id}/validar` | ocr | supervisor | — | sí |
| POST | `/ocr/remito/{id}/descartar` | ocr | supervisor | — | sí |
| GET | `/usuarios` | usuarios | supervisor | — | — |
| POST | `/usuario` | usuarios | admin | — | sí |
| POST | `/usuario/clave` | usuarios | admin | — | sí |
| POST | `/usuario/baja` | usuarios | admin | — | sí |
| POST | `/usuario/reactivar` | usuarios | admin | — | sí |
| POST | `/dispositivo/revocar` | usuarios | supervisor | — | sí |
| POST | `/auth/clave/cambiar` | usuarios | supervisor, cliente | 10/1 h por usuario | sí |
| GET | `/instalar` | instalar | publico | — | — |
| POST | `/instalar` | instalar | publico | — | no |
| GET | `/verificar/{codigo}` | verificar | publico | 120/1 h por ip | — |

132 rutas. Admin puede todo lo de supervisor (`Policy::IMPLICA`); supervisor no puede lo de chofer; un cliente recibe 404 —nunca 403 ni 405— en todo lo que no es suyo.

## Tablas, por migración

Las migraciones son **sólo aditivas** y terminan en `-- FIN` (regla R3). `postbuild` las copia a `dist/api/migraciones` con un `MANIFEST.json` de sha256; el cron `migrar.php` se niega a aplicar un archivo cuyo hash no coincida.

| Migración | Tablas nuevas | Qué introduce |
|---|---|---|
| 0001_infra.sql | `rate_bucket`, `heartbeat`, `auditoria` | Infraestructura: limites de tasa, latido de crons y cadena de auditoria. |
| 0002_identidad.sql | `usuario`, `dispositivo`, `codigo_enrolamiento`, `sesion`, `intento_login` | Identidad: usuarios, dispositivos enrolados y sesiones. |
| 0003_maestros.sql | `cliente`, `sitio`, `vehiculo`, `activo` | Datos maestros: clientes, sitios y vehiculos. |
| 0004_rutas.sql | `ruta_plantilla`, `parada_plantilla`, `base_operativa` | Plantilla de ruta semanal: lo PLANIFICADO. Es el Registro 23 en embrion. |
| 0005_jornada.sql | `jornada`, `parada_ejecucion` | La jornada: lo EJECUTADO contra lo planificado. Nucleo del Objetivo 1. |
| 0006_sync.sql | `evento_sync`, `evidencia` | Cola de sincronizacion y evidencias. |
| 0007_gps.sql | `gps_unidad`, `gps_posicion`, `gps_acceso_log`, `gps_estado` | Rastro de flota (Wialon). Segunda fuente de evidencia, INDEPENDIENTE del |
| 0008_contacto.sql | `consulta_web` | Consultas del formulario publico. |
| 0009_seed.sql | (datos o columnas) | Seed del dataset real de CAMCA, extraido de docs/nuevo_desarrollo/panel_chofer.html |
| 0010_formularios.sql | `formulario_def`, `registro`, `registro_evidencia` | R23 y R28: definicion versionada y registros emitidos. Obj. 1, paso F1.2. |
| 0011_formularios_v1.sql | (datos o columnas) | Definiciones R23 v1 y R28 v1. GENERADO POR tools/gen_formularios_sql.mjs |
| 0012_flujo_trabajo.sql | `trabajo_transicion` | Maquina de estados del trabajo. Obj. 1, paso F1.3. |
| 0013_numeracion.sql | `numerador` | Numeracion formal de R23 y R28. Obj. 1, paso F1.4. |
| 0014_conciliacion.sql | `conciliacion_detalle` | Conciliacion telefono vs. flota, parada por parada. Obj. 1, paso F1.5. |
| 0015_remito.sql | `remito` | Remito digital. Obj. 2, paso F2.1. |
| 0016_cadena.sql | `cadena` | Cabeza de cada cadena de hashes. Obj. 2, pasos F2.1 (arreglo) y F2.3. |
| 0017_conformidad.sql | `conformidad` | Conformidad del cliente, y el arreglo de la idempotencia de negocio. |
| 0018_certificacion.sql | `firma_clave`, `remito_eslabon` | Certificacion de remitos. Obj. 2, paso F2.3. |
| 0019_ancla.sql | `ancla` | Ancla diaria de las cadenas. Obj. 2, paso F2.5. |
| 0020_clientes.sql | `cliente_fusion` | Maestro de clientes normalizado. Obj. 3, paso F3.1. |
| 0021_tarifario.sql | `servicio`, `tarifa` | Tarifario. Obj. 3, paso F3.2. |
| 0022_facturacion.sql | `factura_propuesta`, `factura_linea`, `factura_linea_remito` | Propuesta de facturacion. Obj. 3, paso F3.3. |
| 0023_aprobacion.sql | `factura_ajuste`, `factura_ajuste_linea` | Aprobacion, cierre y ajustes de la facturacion. Obj. 3, paso F3.4. |
| 0024_recursos.sql | `activo_ubicacion`, `persona`, `vencimiento`, `cuadrilla`, `cuadrilla_miembro` | Cuadrillas, personal y equipos. Obj. 4, paso F3.6. |
| 0025_asignacion.sql | `campana`, `asignacion`, `asignacion_persona`, `campana_activo` | Asignacion y traslados. Obj. 4, paso F3.7. |
| 0026_sga_documentos.sql | `sga_documento`, `sga_version`, `sga_destinatario`, `sga_distribucion` | Documentos controlados del sistema de gestión ambiental (ISO 14001 §7.5.3). |
| 0027_ambiental.sql | `amb_planta`, `amb_disposicion`, `amb_disposicion_jornada` | Control operacional ambiental: disposición de efluentes de baños químicos. |
| 0028_no_conformidades.sql | `sga_nc`, `sga_nc_accion` | No conformidades y acciones correctivas (ISO 14001 §10.2). Obj. 5, paso F4.3. |
| 0029_ocr_remitos.sql | `ocr_remito`, `remito_papel` | Piloto de OCR de remitos en papel. Obj. 5, paso F4.4. |
| 0030_revision_fase4.sql | (datos o columnas) | Revisión adversarial de la Fase 4. Sólo agrega (las migraciones 0026 a |
| 0031_flota_recorrido.sql | (datos o columnas) | Recorrido de un dia en el panel de flota. |
| 0032_rutas_por_dia.sql | (datos o columnas) | Varias rutas el mismo dia. Fase 5, paso FJ.3. |
| 0033_jornada_campana.sql | (datos o columnas) | Las campañas generan su jornada. Fase 5, paso FJ.4. |
| 0034_turno.sql | `turno` | Turnos mañana, tarde y noche. Fase 5, paso FJ.5. |
| 0035_servicio_unidad.sql | `servicio_unidad` | Servicio por unidad: cada baño por su número, con sus dos fotos, y cada |
| 0036_odometro.sql | `odometro_lectura` | Odometro declarado por el chofer. Fase 5, paso FJ.8. |
| 0037_combustible.sql | `carga_combustible` | Cargas de combustible. Fase 5, paso FJ.9. |
| 0038_certificacion_mensual.sql | `certificacion_mensual` | Certificacion mensual por cliente. Fase 5, paso FJ.12. |
| 0039_turno_origen.sql | (datos o columnas) | De donde salio un turno. Fase 5, paso FJ.15. |
| 0040_parada_uuid.sql | (datos o columnas) | Un punto agregado en el campo se identifica por su uuid. Revision de la |
| 0041_servicio_tardio.sql | (datos o columnas) | Lo que el teléfono manda después de que la oficina verificó la parada. |
| 0042_contrato_cobro.sql | `contrato`, `cliente_cobro` | Contrato y modo de cobro. Fase 6, paso FC.5 (supuestos S37 y S38). |
| 0043_parque.sql | `parque_movimiento` | Parque de baños por punto. Fase 6, paso FC.6 (supuesto S39). |

72 tablas.

## Claves de `camca_priv/config.php`

Las que tienen valor por defecto son opcionales. El ejemplo comentado está en `docs/deploy/config.ejemplo.php`.

| Clave | Por defecto | Se usa en |
|---|---|---|
| `ambiental.litros_por_bano` | `200` | lib/Ambiental.php |
| `ambiental.plazo_dias` | `2` | lib/Ambiental.php |
| `ambiental.tolerancia` | `0.35` | lib/Ambiental.php |
| `ancla.destinatarios` | `[]` | cli/anclar.php |
| `backup.clave_publica_pem` | `''` | cli/backup.php |
| `backup.repo` | `''` | cli/backup.php |
| `backup.token_github` | `''` | cli/backup.php |
| `campo.agregar_paradas` | `true` | handlers/bootstrap_dia.php, lib/Servicio.php |
| `campo.turnos_en_rutas` | `false` | handlers/bootstrap_dia.php, lib/Turno.php |
| `combustible.tope_litros` | `400` | lib/Combustible.php |
| `db.clave` | **obligatoria** | lib/Db.php |
| `db.host` | **obligatoria** | lib/Config.php, lib/Db.php |
| `db.nombre` | **obligatoria** | lib/Db.php, lib/Dump.php |
| `db.usuario` | **obligatoria** | lib/Db.php |
| `emisor.cuit` | `'30-71792648-6'` | lib/Formulario.php |
| `emisor.domicilio` | `'Calingasta, San Juan'` | lib/Formulario.php |
| `emisor.razon_social` | `'CAMCA S.A.S.'` | lib/Formulario.php |
| `facturacion.iva_pb` | `2100` | lib/Facturacion.php |
| `firma.clave_privada` | `Config::priv(` | lib/Firma.php |
| `firma.claves_publicas` | `[]` | lib/Firma.php |
| `health_token` | `null` | handlers/health.php |
| `informe_turno.dias_enlace` | `7` | lib/InformeTurno.php |
| `informe_turno.secreto` | `''` | lib/InformeTurno.php |
| `juli.supabase_clave` | `''` | cli/importar_juli.php |
| `mail` | `[]` | lib/Mailer.php |
| `mapa.atribucion` | `'© OpenStreetMap'` | lib/Teselas.php |
| `mapa.atribucion_url` | `'https://www.openstreetmap.org/copyright'` | lib/Teselas.php |
| `mapa.cache_max_mb` | `self::CACHE_MAX_MB` | lib/Teselas.php |
| `mapa.limites` | `self::LIMITES` | lib/Teselas.php |
| `mapa.teselas_url` | `self::URL_POR_DEFECTO` | lib/Teselas.php |
| `mapa.zoom_max` | `self::ZOOM_MAX` | lib/Teselas.php |
| `numeracion.serie` | `'A'` | lib/CertificacionMensual.php, lib/Formulario.php, lib/Remito.php |
| `ocr.anthropic_api_key` | `''` | lib/Ocr.php |
| `ocr.effort` | `null` | lib/Ocr.php |
| `ocr.fallbacks` | `true` | lib/Ocr.php |
| `ocr.modelo` | `'claude-opus-5'` | lib/Ocr.php |
| `ocr.precios` | `[]` | lib/Ocr.php |
| `ocr.tope_diario_usd` | `self::TOPE_DIARIO_USD` | lib/Ocr.php |
| `ocr.url` | `self::URL_API` | lib/Ocr.php |
| `odometro.tolerancia` | `0.10` | lib/Odometro.php |
| `odometro.tope_diario_km` | `1000` | lib/Odometro.php |
| `operacion.hora_desde` | `self::HORA_DESDE` | lib/Desvios.php |
| `operacion.hora_hasta` | `self::HORA_HASTA` | lib/Desvios.php |
| `origenes` | `[]` | lib/Csrf.php |
| `pepper_pin` | `'camca'` | lib/Cliente.php, lib/InformeTurno.php, lib/Pin.php |
| `red.proxies` | `[]` | lib/Http.php |
| `remito.leyenda` | `'Remito de servicio. Documento no válido como factura.'` | lib/Remito.php |
| `remito.servicio` | `self::SERVICIO_PREDETERMINADO` | lib/Remito.php |
| `rutas.backups` | `$priv . '/backups'` | cli/backup.php |
| `rutas.documentos` | `Config::priv(` | lib/NoConformidad.php, lib/Ocr.php, lib/SgaDocumento.php |
| `rutas.estado` | `Config::priv(` | cli/_cli.php, lib/InformeTurno.php |
| `rutas.evidencias` | `$priv . '/evidencias'` | cli/backup.php, handlers/evidencia.php, handlers/sync_adjunto.php, lib/ImportarJuli.php, lib/InformeTurno.php, lib/Remito.php |
| `rutas.logs` | `Config::priv(` | lib/Log.php |
| `rutas.teselas` | `Config::priv(` | lib/Teselas.php |
| `sga.permitir_autoaprobacion` | `false` | lib/SgaDocumento.php |
| `sitio.url_publica` | `'https://camcasoluciones.com.ar'` | lib/Remito.php, lib/Teselas.php |
| `unidades.fotos_por_banio` | `2` | lib/Servicio.php |
| `wialon.host` | `'https://hst-api.wialon.us'` | lib/WialonClient.php |
| `wialon.token` | `''` | lib/Flota.php, lib/WialonClient.php |

## Scripts de cron (`api/cli/`)

| Script | Qué hace |
|---|---|
| anclar.php | Ancla diaria. Paso F2.5. |
| backup.php | Backup nocturno cifrado que SALE del proveedor (H1). |
| conciliar.php | Concilia teléfono vs. flota de las jornadas recientes. Paso F1.5. |
| crear_admin.php | Crea el primer usuario administrador. |
| gps_poll.php | Muestreo del rastro de flota. Cron cada 2 minutos. |
| importar_certificacion.php | Lee la app de certificación de Juli (Los Azules). Fase 6, paso FC.4. |
| importar_juli.php | Importa los turnos ya cargados en la app de Juli. Fase 5, paso FJ.15 |
| migrar.php | Runner de migraciones. |
| planificar_dia.php | Materializa la jornada del dia siguiente expandiendo la plantilla de ruta. |
| reintentar_mail.php | Reintenta las consultas del formulario cuyo mail no salio. |
| verificar_cadena.php | Verificador de la cadena de remitos y de la de auditoría. Pasos F2.3 y F2.5. |
| verificar_numeracion.php | Detector de huecos y repetidos en la numeración de R23/R28. Paso F1.4. |

## Pruebas

| Comando | Script |
|---|---|
| `npm run guard` | `node scripts/guard.mjs` |
| `npm run test` | `node tools/prueba_geocerca.mjs && node tools/verificar_dataset.mjs` |
| `npm run prueba:ui` | `node tools/prueba_ui.mjs` |
| `npm run prueba:formularios` | `php tools/prueba_formularios.php` |
| `npm run prueba:flujo` | `php tools/prueba_flujo.php` |
| `npm run prueba:numeracion` | `php tools/prueba_numeracion.php` |
| `npm run prueba:conciliacion` | `php tools/prueba_conciliacion.php` |
| `npm run prueba:desvios` | `php tools/prueba_desvios.php` |
| `npm run prueba:todo` | `node tools/prueba_ui.mjs && node tools/prueba_csp.mjs && node tools/prueba_actualizacio…` |
| `npm run prueba:documento` | `php tools/prueba_documento.php` |
| `npm run prueba:csp` | `node tools/prueba_csp.mjs` |
| `npm run prueba:actualizacion` | `node tools/prueba_actualizacion.mjs` |
| `npm run aceptacion` | `node tools/aceptacion_obj1.mjs` |
| `npm run prueba:remito` | `php tools/prueba_remito.php` |
| `npm run prueba:oficina` | `node tools/prueba_oficina.mjs` |
| `npm run prueba:conformidad` | `php tools/prueba_conformidad.php` |
| `npm run prueba:certificacion` | `php -d extension=sodium tools/prueba_certificacion.php` |
| `npm run prueba:verificacion` | `php -d extension=sodium tools/prueba_verificacion.php` |
| `npm run prueba:ancla` | `php -d extension=sodium tools/prueba_ancla.php` |
| `npm run aceptacion:obj2` | `node tools/aceptacion_obj2.mjs` |
| `npm run prueba:clientes` | `php tools/prueba_clientes.php` |
| `npm run prueba:tarifas` | `php tools/prueba_tarifas.php` |
| `npm run prueba:facturacion` | `php tools/prueba_facturacion.php` |
| `npm run prueba:aprobacion` | `php tools/prueba_aprobacion.php` |
| `npm run prueba:exportacion` | `php tools/prueba_exportacion.php` |
| `npm run prueba:recursos` | `php tools/prueba_recursos.php` |
| `npm run prueba:asignacion` | `php tools/prueba_asignacion.php` |
| `npm run prueba:flota` | `php tools/prueba_flota.php` |
| `npm run prueba:indicadores` | `php tools/prueba_indicadores.php` |
| `npm run prueba:portal` | `php -d extension=sodium tools/prueba_portal.php` |
| `npm run prueba:sga` | `php tools/prueba_sga_documentos.php` |
| `npm run prueba:ambiental` | `php tools/prueba_ambiental.php` |
| `npm run prueba:nc` | `php tools/prueba_no_conformidades.php` |
| `npm run prueba:ocr` | `php tools/prueba_ocr.php` |
| `npm run piloto:ocr` | `php tools/piloto_ocr.php` |
| `npm run prueba:usuarios` | `php tools/prueba_usuarios.php` |
| `npm run prueba:instalar` | `php tools/prueba_instalar.php` |
| `npm run aceptacion:integral` | `node tools/aceptacion_integral.mjs` |
| `npm run prueba:ingreso` | `node tools/prueba_ingreso.mjs` |
| `npm run prueba:adjuntos` | `php tools/prueba_adjuntos.php` |
| `npm run prueba:cierre-jornada` | `php tools/prueba_cierre_jornada.php` |
| `npm run prueba:hoja-por-chofer` | `node tools/prueba_hoja_por_chofer.mjs` |
| `npm run prueba:jornadas-campana` | `php tools/prueba_jornadas_campana.php` |
| `npm run prueba:turnos` | `node tools/prueba_turnos.mjs` |
| `npm run prueba:unidades` | `node tools/prueba_unidades.mjs` |
| `npm run prueba:desagotes-ambiental` | `php tools/prueba_desagotes_ambiental.php` |
| `npm run prueba:odometro` | `node tools/prueba_odometro.mjs` |
| `npm run prueba:combustible` | `node tools/prueba_combustible.mjs` |
| `npm run prueba:pdf-imagenes` | `php tools/prueba_pdf_imagenes.php` |
| `npm run prueba:informe-turno` | `node tools/prueba_informe_turno.mjs` |
| `npm run prueba:certificacion-mensual` | `php tools/prueba_certificacion_mensual.php` |
| `npm run prueba:panel-campanas` | `node tools/prueba_panel_campanas.mjs` |
| `npm run prueba:portal-unidades` | `node tools/prueba_portal_unidades.mjs` |
| `npm run prueba:importar-juli` | `node tools/prueba_importar_juli.mjs` |
| `npm run aceptacion:los-azules` | `node tools/aceptacion_los_azules.mjs` |
| `npm run prueba:transicion` | `node tools/prueba_transicion.mjs` |
| `npm run prueba:revision-fase5` | `node tools/prueba_revision_fase5.mjs` |
| `npm run prueba:revision-fase5-servidor` | `php tools/prueba_revision_fase5_servidor.php` |
| `npm run prueba:sitios` | `php tools/prueba_sitios.php` |
| `npm run prueba:congelados` | `php tools/prueba_congelados.php` |
| `npm run prueba:integridad-cobro` | `php -d extension=sodium tools/prueba_integridad_cobro.php` |
| `npm run prueba:leer-certificacion` | `node tools/prueba_leer_certificacion.mjs` |
| `npm run prueba:modalidad-cobro` | `php -d extension=sodium tools/prueba_modalidad_cobro.php` |
| `npm run prueba:parque` | `php tools/prueba_parque.php` |
