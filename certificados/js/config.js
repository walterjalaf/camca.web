// =====================================================================
// Configuración central. Es el único archivo que hay que editar
// para poner la app en marcha.
// =====================================================================

export const CONFIG = {
  // Supabase > Project Settings > API
  // La "anon key" es pública por diseño: la seguridad real la dan
  // el login (Supabase Auth) y las políticas RLS de sql/schema.sql.
  SUPABASE_URL: 'https://nplsuupltevkyhrkfbsy.supabase.co',
  SUPABASE_ANON_KEY: 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJzdXBhYmFzZSIsInJlZiI6Im5wbHN1dXBsdGV2a3locmtmYnN5Iiwicm9sZSI6ImFub24iLCJpYXQiOjE3ODg1NDU5NzAsImV4cCI6MjEwNDEyMTk3MH0.o3SmDGJL7487K-CxGDvwOvDrKE6tPRklljFdv4yZD6c',

  // Bucket privado creado por schema.sql
  BUCKET: 'respaldos',

  // Moneda de tarifas y contrato: 'USD' o 'ARS'
  MONEDA: 'USD',

  // Alícuota de IVA aplicada en el resumen del certificado
  IVA: 0.21,

  // Datos del prestador que firman el certificado
  EMISOR: {
    razonSocial: 'CAMCA S.A.S.',
    cuit: '30-717926-48-6',
    firmante: 'Campillay Eber Manu',
    cargo: 'Administrador Titular',
  },

  // Logos para el encabezado del PDF (PNG o JPG).
  // Pueden ser archivos locales en /assets o URLs públicas.
  // Si no existen, el PDF muestra un recuadro reservado.
  LOGOS: {
    emisor: './assets/logo-camca.png',
    cliente: './assets/logo-mcewen-los-azules.png',
  },

  // Compresión de fotos antes de subir (ahorra datos móviles y Storage)
  FOTO_MAX_PX: 1800,
  FOTO_CALIDAD: 0.8,
};
