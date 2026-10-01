-- Recorrido de un dia en el panel de flota.
--
-- gps_acceso_log anota QUIEN miro la posicion de una unidad y CUANDO la miro:
-- la posicion de un camion con un chofer adentro es dato personal (Ley
-- 25.326). Con el recorrido por dia aparece una consulta que antes no
-- existia: alguien puede mirar hoy por donde anduvo un camion el martes
-- pasado. Para esa consulta, "cuando la miro" no alcanza. Hay que saber
-- tambien QUE DIA miro.
--
-- fecha_consultada NULL = la posicion en vivo, que es lo unico que habia
-- hasta ahora. Las filas viejas quedan como estan y siguen diciendo la verdad.
ALTER TABLE gps_acceso_log ADD COLUMN fecha_consultada DATE NULL AFTER unidad_id;

-- El registro se anota una vez cada diez minutos por persona, unidad y dia
-- consultado, y esa pregunta se hace en cada refresco de la pantalla.
ALTER TABLE gps_acceso_log ADD KEY idx_usuario_unidad (usuario_id, unidad_id, creado_utc);

-- FIN
