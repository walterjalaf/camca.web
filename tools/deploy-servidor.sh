#!/bin/bash
# ============================================================
# Deploy de camcasoluciones.com.ar por git-pull, en el servidor de Hostinger.
#
# Mismo esquema que violet-fox: el servidor BAJA la rama `deploy` de GitHub
# (Hostinger bloquea las conexiones entrantes desde GitHub Actions, así que
# nada se empuja desde afuera). La rama `deploy` lleva sólo el build (dist/),
# la arma `node tools/publicar.mjs`.
#
# Este archivo se instala FUERA de public_html, en ~/deploy-camca.sh: si
# viviera dentro de lo que despliega, un checkout lo pisaría a mitad de la
# corrida. El repositorio git también vive afuera (~/camca-deploy.git): dentro
# de public_html, /.git quedaría descargable por HTTP.
#
#   bash ~/deploy-camca.sh --instalar   una sola vez: respalda public_html y lo pone bajo git
#   bash ~/deploy-camca.sh              lo que corre el cron cada 5 min: sólo actúa si origin/deploy cambió
#   bash ~/deploy-camca.sh --forzar     despliega la API aunque haya cuadrillas trabajando
#
# Log en ~/deploy-camca.log, con `tee -a` por línea: el cron de Hostinger corre
# sin /dev/fd (falla la sustitución de procesos) y pisa su propio log en cada
# corrida.
# ============================================================
set -u

REPO="${CAMCA_REPO:-git@github.com:walterjalaf/camca.web.git}"
RAMA=deploy
WEB="${CAMCA_WEB:-$HOME/domains/camcasoluciones.com.ar/public_html}"
GITDIR="${CAMCA_GITDIR:-$HOME/camca-deploy.git}"
LOG="$HOME/deploy-camca.log"
LOCK="$HOME/.deploy-camca.lock"

log() { echo "$(date -u '+%Y-%m-%d %H:%M:%S') $*" | tee -a "$LOG"; }
g() { git --git-dir="$GITDIR" --work-tree="$WEB" "$@"; }

forzar=0
instalar=0
for a in "$@"; do
  case "$a" in
    --forzar) forzar=1 ;;
    --instalar) instalar=1 ;;
    *) echo "Opción desconocida: $a" >&2; exit 2 ;;
  esac
done

# Una corrida a la vez: el cron y un deploy manual pueden coincidir. Un lock
# de más de 15 minutos es de una corrida que murió sin limpiar.
find "$LOCK" -maxdepth 0 -mmin +15 -exec rmdir {} \; 2>/dev/null
mkdir "$LOCK" 2>/dev/null || { echo "Hay otro deploy en curso." >&2; exit 0; }
trap 'rmdir "$LOCK" 2>/dev/null' EXIT

[ -d "$WEB" ] || { log "No existe $WEB."; exit 1; }

# ---- Instalación: una sola vez ----
if [ "$instalar" = 1 ]; then
  if [ -d "$GITDIR" ]; then log "Ya estaba instalado ($GITDIR)."; exit 0; fi
  copia="$HOME/camca-public_html-$(date -u +%Y%m%d-%H%M).tar.gz"
  tar czf "$copia" -C "$(dirname "$WEB")" "$(basename "$WEB")" || { log "No se pudo respaldar public_html."; exit 1; }
  log "Respaldo de public_html en $copia"
  g init -q || { log "git init falló."; exit 1; }
  g remote add origin "$REPO"
  g fetch -q origin "$RAMA" || { log "No se pudo bajar $RAMA de $REPO."; rm -rf "$GITDIR"; exit 1; }
  # -f pisa los archivos del sitio viejo que tienen el mismo nombre. Lo que
  # git no conoce (el .htaccess de hPanel, archivos viejos) queda como está.
  g checkout -q -f -B "$RAMA" "origin/$RAMA" || { log "El checkout falló. El respaldo está en $copia"; exit 1; }
  log "Instalado: public_html sigue $RAMA @ $(g rev-parse --short HEAD) (versión $(cat "$WEB/api/VERSION" 2>/dev/null))"
  exit 0
fi

# ---- Deploy ----
[ -d "$GITDIR" ] || { log "Falta instalar: bash ~/deploy-camca.sh --instalar"; exit 1; }
g fetch -q origin "$RAMA" || { log "No se pudo bajar $RAMA de GitHub."; exit 1; }

# Nadie edita a mano lo publicado. Si un archivo que git conoce cambió o falta,
# otra cosa escribió en public_html (el build de hPanel conectado a `main`
# republicó el sitio viejo el 24/09/2026): se repone la versión aprobada, sin
# esperar a las 21, porque es volver a lo que ya estaba en línea.
if [ -n "$(g status --porcelain --untracked-files=no)" ]; then
  log "public_html cambió por fuera del deploy ($(g status --porcelain --untracked-files=no | wc -l) archivos). Se repone $(g rev-parse --short HEAD)."
  g reset -q --hard HEAD || { log "No se pudo reponer."; exit 1; }
fi

actual=$(g rev-parse HEAD)
nuevo=$(g rev-parse "origin/$RAMA")
# Sin cambios no se escribe el log (serían 288 líneas por día); stdout sí, para
# quien lo corre a mano.
[ "$actual" = "$nuevo" ] && { echo "Sin cambios: public_html ya está en $(g rev-parse --short HEAD)."; exit 0; }

# Las cuadrillas usan la API de 06 a 21 en San Juan. Un cambio sólo del sitio
# sale cuando sea; uno que toca api/ espera a las 21 salvo --forzar.
backend=0
g diff --quiet "$actual" "$nuevo" -- api/ || backend=1
if [ "$backend" = 1 ] && [ "$forzar" = 0 ]; then
  hora=$(TZ=America/Argentina/San_Juan date +%H)
  if [ "$hora" -ge 6 ] && [ "$hora" -lt 21 ]; then
    aviso="En espera: $(g rev-parse --short "$nuevo") toca api/ y son las $hora en San Juan. Sale a las 21, o antes con --forzar."
    # Al log, una vez por versión, no cada 5 minutos.
    if [ "$(cat "$GITDIR/camca-en-espera" 2>/dev/null)" != "$nuevo" ]; then
      echo "$nuevo" > "$GITDIR/camca-en-espera"
      log "$aviso"
    else
      echo "$aviso"
    fi
    exit 0
  fi
fi

# Centinela: mientras exista api/MANTENIMIENTO la API contesta 503 con
# Retry-After y los crons se saltean la corrida, en vez de ejecutar código a
# medio escribir. git no lo conoce, así que el reset no lo toca.
centinela="$WEB/api/MANTENIMIENTO"
if [ "$backend" = 1 ]; then
  mkdir -p "$WEB/api"
  echo "Deploy en curso: $(g rev-parse --short "$actual") -> $(g rev-parse --short "$nuevo")" > "$centinela"
  trap 'rm -f "$centinela"; rmdir "$LOCK" 2>/dev/null' EXIT
fi

if g reset -q --hard "origin/$RAMA"; then
  rm -f "$centinela" "$GITDIR/camca-en-espera"
  log "Desplegado $(g rev-parse --short "$actual") -> $(g rev-parse --short "$nuevo") (versión $(cat "$WEB/api/VERSION" 2>/dev/null), api: $([ "$backend" = 1 ] && echo sí || echo no))"
else
  # Con la API a medio escribir, el centinela se queda: mejor 503 que código
  # mezclado. El próximo cron reintenta.
  log "El reset a $(g rev-parse --short "$nuevo") falló.$([ "$backend" = 1 ] && echo ' La API queda en mantenimiento hasta el próximo intento.')"
  trap 'rmdir "$LOCK" 2>/dev/null' EXIT
  exit 1
fi
