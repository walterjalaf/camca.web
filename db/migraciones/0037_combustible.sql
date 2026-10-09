-- Cargas de combustible. Fase 5, paso FJ.9.
--
-- La app de Juli preguntaba al cerrar el turno si se cargo combustible y
-- cuantos litros. Aca cada carga es una fila, por camioneta, con el uuid del
-- telefono, el odometro y el lugar si se anotaron, y la foto del ticket si se
-- saco. Con esto y el odometro (FJ.8) la oficina saca el consumo por
-- camioneta y por mes (FJ.13).
CREATE TABLE IF NOT EXISTS carga_combustible (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uuid         CHAR(36)     NOT NULL,
  vehiculo_id  INT UNSIGNED NOT NULL,
  jornada_id   BIGINT UNSIGNED NULL,
  turno_uuid   CHAR(36)     NULL,
  fecha        DATE         NOT NULL,
  litros       DECIMAL(7,2) NOT NULL,
  km           INT UNSIGNED NULL,
  lugar        VARCHAR(120) NULL,
  ticket_uuid  CHAR(36)     NULL,
  chofer_id    INT UNSIGNED NULL,
  estado       ENUM('vigente','anulada') NOT NULL DEFAULT 'vigente',
  cargado_utc  DATETIME     NOT NULL,
  creado_utc   DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_uuid (uuid),
  KEY idx_vehiculo (vehiculo_id, fecha),
  KEY idx_jornada (jornada_id),
  CONSTRAINT fk_cc_vehiculo FOREIGN KEY (vehiculo_id) REFERENCES vehiculo(id),
  CONSTRAINT fk_cc_jornada  FOREIGN KEY (jornada_id)  REFERENCES jornada(id),
  CONSTRAINT fk_cc_chofer   FOREIGN KEY (chofer_id)   REFERENCES usuario(id),
  CONSTRAINT ck_cc_litros   CHECK (litros > 0 AND litros <= 2000)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FIN
