-- Servicio por unidad: cada baño por su número, con sus dos fotos, y cada
-- desagote con sus litros. Fase 5, paso FJ.6.
--
-- Hasta ahora una parada guardaba CUANTOS baños se atendieron. Para Los
-- Azules eso no alcanza: el respaldo que el cliente acepta (el PDF de la app
-- de Juli, la hoja de certificacion del REG 28) dice QUE baño, a que hora,
-- con que foto por fuera y por dentro, y cuantos litros salieron de cada
-- desagote.
--
-- Quien lleva este detalle lo decide el cliente (supuesto S29): Los Azules
-- si, el resto de los clientes sigue con la cantidad por parada.
ALTER TABLE cliente ADD COLUMN registro_por_unidad TINYINT(1) NOT NULL DEFAULT 0 AFTER provisorio;

-- Una parada que el chofer agrego en el campo (S30): en Los Azules decide en
-- el lugar que puntos atiende. No es una falta contra el plan.
ALTER TABLE parada_ejecucion ADD COLUMN agregada TINYINT(1) NOT NULL DEFAULT 0 AFTER cantidad_real;

-- El uuid lo pone el telefono: con el se le cuelgan las fotos, que suben por
-- el carril lento y pueden llegar antes o despues del evento. Por eso el
-- vinculo con el turno y con las fotos es por uuid y no por id.
--
-- numero es lo que escribio el chofer; activo_id, el equipo que la
-- plataforma reconocio en ese numero. Un numero que no esta en el inventario
-- queda con activo_id NULL y fuera_inventario = 1, y la oficina lo concilia
-- (supuesto S21): arriba del cerro no hay a quien preguntar.
CREATE TABLE IF NOT EXISTS servicio_unidad (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uuid              CHAR(36)     NOT NULL,
  jornada_id        BIGINT UNSIGNED NOT NULL,
  parada_id         BIGINT UNSIGNED NOT NULL,
  turno_uuid        CHAR(36)     NULL,
  tipo              ENUM('limpieza','desagote') NOT NULL,
  numero            VARCHAR(20)  NULL,
  activo_id         INT UNSIGNED NULL,
  fuera_inventario  TINYINT(1)   NOT NULL DEFAULT 0,
  litros            INT UNSIGNED NULL,
  lat               DECIMAL(10,7) NULL,
  lon               DECIMAL(10,7) NULL,
  precision_m       SMALLINT UNSIGNED NULL,
  hora_utc          DATETIME     NOT NULL,
  fotos_esperadas   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  estado            ENUM('vigente','anulado') NOT NULL DEFAULT 'vigente',
  anulado_motivo    VARCHAR(255) NULL,
  conciliado_por    INT UNSIGNED NULL,
  conciliado_utc    DATETIME     NULL,
  chofer_id         INT UNSIGNED NULL,
  creado_utc        DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_uuid (uuid),
  KEY idx_parada (parada_id, estado),
  KEY idx_jornada (jornada_id),
  KEY idx_turno (turno_uuid),
  KEY idx_activo (activo_id, hora_utc),
  KEY idx_fuera (fuera_inventario, estado),
  CONSTRAINT fk_su_jornada FOREIGN KEY (jornada_id) REFERENCES jornada(id),
  CONSTRAINT fk_su_parada  FOREIGN KEY (parada_id)  REFERENCES parada_ejecucion(id),
  CONSTRAINT fk_su_activo  FOREIGN KEY (activo_id)  REFERENCES activo(id),
  CONSTRAINT fk_su_chofer  FOREIGN KEY (chofer_id)  REFERENCES usuario(id),
  CONSTRAINT ck_su_litros  CHECK (tipo <> 'desagote' OR (litros IS NOT NULL AND litros BETWEEN 1 AND 60000)),
  CONSTRAINT ck_su_banio   CHECK (tipo <> 'limpieza' OR numero IS NOT NULL OR activo_id IS NOT NULL)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada foto sabe de que servicio es y que muestra.
ALTER TABLE evidencia
  ADD COLUMN servicio_uuid CHAR(36) NULL AFTER parada_id,
  ADD COLUMN categoria ENUM('exterior','interior','ticket','odometro','otra') NULL AFTER tipo,
  ADD KEY idx_servicio (servicio_uuid);

-- FIN
