// ============================================================
// Publica dist/ en la rama `deploy`, la que baja el servidor de Hostinger.
//
// Así se despliega camcasoluciones.com.ar: en el servidor, ~/deploy-camca.sh
// (tools/deploy-servidor.sh) corre por cron cada 5 minutos y, si
// origin/deploy cambió, la baja a public_html. Hostinger bloquea las
// conexiones entrantes desde GitHub Actions, así que el servidor tira y nadie
// empuja. La rama lleva SÓLO el build, en la raíz.
//
//   node tools/publicar.mjs                     build + commit en `deploy` (local, para revisar)
//   node tools/publicar.mjs --push              además lo sube a origin/deploy (el cron lo baja en ≤ 5 min)
//   node tools/publicar.mjs --desplegar         sube y despliega ya, por SSH, sin esperar al cron
//   node tools/publicar.mjs --sin-build         usa el dist/ que ya está
//   --forzar                                    con --desplegar: la API sale aunque haya cuadrillas (06-21)
//   node tools/publicar.mjs --instalar-servidor copia el script al servidor y pone public_html bajo git
//
// El servidor SSH sale de CAMCA_SSH o de node_modules/.camca-deploy/ssh.txt
// (un host de ~/.ssh/config); no va en el repositorio.
//
// Se niega si hay cambios sin commitear: lo publicado tiene que ser un commit.
// ============================================================

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execSync } from 'node:child_process';

const RAIZ = process.cwd();
const sh = (c, opts = {}) => execSync(c, { cwd: RAIZ, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], ...opts }).trim();
const desplegar = process.argv.includes('--desplegar');
const push = desplegar || process.argv.includes('--push');

function servidorSsh() {
  const archivo = path.join(RAIZ, 'node_modules', '.camca-deploy', 'ssh.txt');
  const host = process.env.CAMCA_SSH || (fs.existsSync(archivo) ? fs.readFileSync(archivo, 'utf8').trim() : '');
  if (!host) { console.error('Falta el servidor: CAMCA_SSH=<host de ~/.ssh/config> o node_modules/.camca-deploy/ssh.txt'); process.exit(1); }
  return host;
}

if (process.argv.includes('--instalar-servidor')) {
  // Por stdin y con LF: autocrlf deja el archivo en CRLF en Windows y bash
  // no corre un script con \r.
  const script = fs.readFileSync(path.join(RAIZ, 'tools', 'deploy-servidor.sh'), 'utf8').replace(/\r\n/g, '\n');
  execSync(`ssh ${servidorSsh()} "cat > ~/deploy-camca.sh && chmod 700 ~/deploy-camca.sh && bash ~/deploy-camca.sh --instalar"`, { input: script, stdio: ['pipe', 'inherit', 'inherit'] });
  console.log('Falta el cron en hPanel → Avanzado → Trabajos cron, cada 5 minutos: /bin/bash ~/deploy-camca.sh');
  process.exit(0);
}

const sucio = sh('git status --porcelain --untracked-files=no');
if (sucio) { console.error('Hay cambios sin commitear:\n' + sucio + '\nLo publicado tiene que ser un commit.'); process.exit(1); }
const sha = sh('git rev-parse --short HEAD');
const rama = sh('git rev-parse --abbrev-ref HEAD');
if (!process.argv.includes('--sin-build')) {
  console.log('Build de ' + sha + ' (' + rama + ')…');
  execSync('npm run build', { cwd: RAIZ, stdio: 'inherit' });
}
const dist = path.join(RAIZ, 'dist');
const version = fs.readFileSync(path.join(dist, 'api', 'VERSION'), 'utf8').trim();
if (version !== sha) { console.error(`dist/ es del build ${version} y HEAD es ${sha}: corré sin --sin-build.`); process.exit(1); }
if (fs.existsSync(path.join(dist, '.htaccess'))) { console.error('dist/.htaccess pisaría el de hPanel: no se publica.'); process.exit(1); }
for (const f of ['index.html', 'app/index.html', 'api/index.php', 'api/rutas.php', 'api/.htaccess', 'api/migraciones/MANIFEST.json', 'api/instalar.sha256']) {
  if (!fs.existsSync(path.join(dist, f))) { console.error('Falta dist/' + f + ': el build está incompleto.'); process.exit(1); }
}

const wt = path.join(os.tmpdir(), 'camca-deploy-' + process.pid);
sh('git fetch origin deploy');
try { sh('git branch -f deploy origin/deploy'); } catch { /* ya estaba al día o no existe local */ }
sh(`git worktree add "${wt}" deploy`);
try {
  for (const n of fs.readdirSync(wt)) if (n !== '.git') fs.rmSync(path.join(wt, n), { recursive: true, force: true });
  fs.cpSync(dist, wt, { recursive: true });
  sh('git add -A', { cwd: wt });
  const cambios = sh('git status --porcelain', { cwd: wt });
  if (!cambios) {
    console.log('La rama deploy ya tiene exactamente este build.');
  } else {
    sh(`git commit -q -m "Publicación ${sha} (${new Date().toISOString().slice(0, 16).replace('T', ' ')} UTC)" -m "Build de ${rama} @ ${sha}."`, { cwd: wt });
    console.log('Commit en deploy: ' + sh('git log --oneline -1', { cwd: wt }) + ' · ' + cambios.split('\n').length + ' archivos cambiados');
  }
  if (push) {
    execSync('git push origin deploy', { cwd: wt, stdio: 'inherit' });
    if (desplegar) {
      execSync(`ssh ${servidorSsh()} "bash ~/deploy-camca.sh${process.argv.includes('--forzar') ? ' --forzar' : ''}"`, { stdio: 'inherit' });
    } else {
      console.log('Publicado en origin/deploy. El servidor lo baja solo en menos de 5 minutos (o ya: --desplegar).');
    }
  } else {
    console.log('Revisalo con «git log deploy -1 --stat» y subilo con: node tools/publicar.mjs --sin-build --push');
  }
} finally {
  sh(`git worktree remove --force "${wt}"`);
}
