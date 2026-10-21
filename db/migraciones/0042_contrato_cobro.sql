-- Contrato y modo de cobro. Fase 6, paso FC.5 (supuestos S37 y S38).
--
-- CONTRATO. Los Azules trabaja con una orden de compra (OC) que fija el
-- número que va en cada certificado, el proyecto, la moneda y el monto neto
-- total contra el que se lleva el control financiero. Un cliente tiene a lo
-- sumo un contrato que vale cada día: dos que se pisan son el mismo cargado
-- dos veces, o uno que no se cerró (lo controla PHP con el lock del cobro del
-- cliente). Lo carga administración. Cada certificación con importes congela
-- el suyo (FC.12): corregir un contrato no cambia lo ya emitido.
--
-- MODO DE COBRO. Por cliente y por mes entero, desde un mes en adelante:
--   visita   se factura cada visita certificada, como hasta ahora (S12);
--   abono    se cobra el parque instalado, con la certificación con importes
--            (FC.12); exige «baño por baño»;
--   externo  lo factura otra app (los meses de Los Azules hasta el corte se
--            cobran con la app de certificación de Juli): acá no se factura.
-- Sin filas, el cliente va por visita. Se guardan sólo los meses en que el
-- modo cambia, y una fila por (cliente, mes): dos procesos que cargan lo
-- mismo a la vez dejan una sola.

CREATE TABLE IF NOT EXISTS contrato (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cliente_id       INT UNSIGNED NOT NULL,
  -- N.º de contrato u orden de compra, como lo escribe el cliente.
  numero           VARCHAR(60)  NOT NULL,
  proyecto         VARCHAR(160) NULL,
  descripcion      VARCHAR(255) NULL,
  moneda           CHAR(3)      NOT NULL DEFAULT 'ARS',
  -- Monto neto total (sin IVA), en centavos de su moneda. NULL = sin monto:
  -- el control financiero lo dice en vez de calcular un saldo.
  monto_cent       BIGINT       NULL,
  vigente_desde    DATE         NOT NULL,
  -- INCLUSIVA. NULL = sin fecha de fin todavía.
  vigente_hasta    DATE         NULL,
  creado_por       INT UNSIGNED NULL,
  creado_utc       DATETIME     NOT NULL,
  actualizado_utc  DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_cliente (cliente_id, vigente_desde),
  CONSTRAINT fk_contrato_cliente FOREIGN KEY (cliente_id) REFERENCES cliente(id),
  CONSTRAINT ck_contrato_moneda  CHECK (moneda IN ('ARS', 'USD')),
  CONSTRAINT ck_contrato_monto   CHECK (monto_cent IS NULL OR monto_cent >= 0),
  CONSTRAINT ck_contrato_fechas  CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cliente_cobro (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cliente_id   INT UNSIGNED NOT NULL,
  -- AAAA-MM: vale desde ese mes entero hasta el próximo cambio.
  desde        CHAR(7)      NOT NULL,
  modo         ENUM('visita','abono','externo') NOT NULL,
  motivo       VARCHAR(255) NOT NULL,
  creado_por   INT UNSIGNED NULL,
  creado_utc   DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cliente_desde (cliente_id, desde),
  CONSTRAINT fk_cobro_cliente FOREIGN KEY (cliente_id) REFERENCES cliente(id)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Los servicios del cobro por abono. Entran inactivos (no se les carga
-- tarifa todavía): se activan en FC.7, con sus reglas (sin mínimo ni
-- adicionales, en la moneda del contrato).
INSERT INTO servicio (codigo, nombre, unidad, unidad_plural, activo) VALUES
  ('abono',    'Alquiler de baño químico (abono mensual)', 'baño por mes', 'baños por mes', 0),
  ('desagote', 'Desagote de cámara séptica', 'desagote', 'desagotes', 0)
ON DUPLICATE KEY UPDATE codigo = codigo;

-- FIN
