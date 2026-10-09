-- Varias rutas el mismo dia. Fase 5, paso FJ.3.
--
-- uq_dia nacio con el dataset de un solo camion: una ruta por dia de la
-- semana. Con Los Azules sale un segundo camion el mismo dia, y la ciudad
-- puede tener dos rutas el lunes. La jornada ya era unica por (fecha, ruta),
-- que es lo que importa; el dia de la semana pasa a ser un indice comun.
ALTER TABLE ruta_plantilla DROP INDEX uq_dia, ADD KEY idx_dia (dia_semana);

-- FIN
