-- Odometro declarado por el chofer. Fase 5, paso FJ.8.
--
-- La app de Juli pedia el odometro al empezar el dia y al terminar, pero no
-- lo guardaba en su base (solo quedaba en el PDF), lo aceptaba con letras,
-- leia «45.820» como 45,82 km, no controlaba que el final fuera mayor que el
-- inicio, y lo guardaba por FECHA y no por camion. Aca es una lectura por
-- vehiculo, por dia y por momento (inicio o fin), con el uuid del telefono.
--
-- Una lectura que no cierra (un fin menor que el inicio, un inicio menor que
-- el ultimo fin del camion, mas km de los que caben en un dia) NO se
-- descarta: queda «observada» con el porque. El telefono ya la frena; si
-- igual llega, la oficina la ve.
CREATE TABLE IF NOT EXISTS odometro_lectura (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uuid          CHAR(36)     NOT NULL,
  vehiculo_id   INT UNSIGNED NOT NULL,
  fecha         DATE         NOT NULL,
  momento       ENUM('inicio','fin') NOT NULL,
  km            INT UNSIGNED NOT NULL,
  jornada_id    BIGINT UNSIGNED NULL,
  turno_uuid    CHAR(36)     NULL,
  foto_uuid     CHAR(36)     NULL,
  chofer_id     INT UNSIGNED NULL,
  estado        ENUM('vigente','observada') NOT NULL DEFAULT 'vigente',
  observacion   VARCHAR(255) NULL,
  leido_utc     DATETIME     NOT NULL,
  creado_utc    DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_uuid (uuid),
  UNIQUE KEY uq_vehiculo_dia (vehiculo_id, fecha, momento),
  KEY idx_jornada (jornada_id),
  CONSTRAINT fk_odo_vehiculo FOREIGN KEY (vehiculo_id) REFERENCES vehiculo(id),
  CONSTRAINT fk_odo_jornada  FOREIGN KEY (jornada_id)  REFERENCES jornada(id),
  CONSTRAINT fk_odo_chofer   FOREIGN KEY (chofer_id)   REFERENCES usuario(id),
  CONSTRAINT ck_odo_km       CHECK (km <= 9999999)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Los km de la jornada pueden venir del odometro declarado.
ALTER TABLE jornada MODIFY km_fuente ENUM('odometro','haversine','ninguna','declarado') NOT NULL DEFAULT 'ninguna';

-- FIN
