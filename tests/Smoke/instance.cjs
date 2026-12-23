// Shared by smoke.cjs and crawl.cjs: a PHP built-in server on this checkout, its
// app log, and signing in.

const { spawn } = require('child_process');
const fs = require('fs');
const net = require('net');
const path = require('path');

const ROOT = path.resolve(__dirname, '../..');
const CHROME = process.env.SMOKE_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

// A PHP diagnostic as display_errors prints it, read from the page text (tags
// removed): "Fatal error: ... in /path/file.php on line 12" or "...file.php:12".
const PHP_ERROR = /\b(Fatal error|Parse error|Warning|Notice|Deprecated)\s*:[^\n]*?\bin [^\n]+?\.php(?: on line \d+|:\d+)/;

const sleep = ms => new Promise(r => setTimeout(r, ms));

// The server this run started, so an interrupt can stop it too.
let runningServer = null;
for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
  process.on(signal, () => {
    if (runningServer) {
      stopServer(runningServer);
    }
    process.exit(130);
  });
}
// A closed output pipe (such as "| head") must not stop the run before cleanup.
process.stdout.on('error', () => {});

// True when something already listens on the port.
function portInUse(port) {
  return new Promise(resolve => {
    const socket = net.connect(port, '127.0.0.1');
    socket.once('connect', () => { socket.destroy(); resolve(true); });
    socket.once('error', () => resolve(false));
  });
}

// Stop the server and its workers.
function stopServer(server) {
  runningServer = null;
  try {
    process.kill(-server.pid, 'SIGTERM');
  } catch (e) {
    // already gone
  }
}

function spawnServer(port) {
  const router = path.join(__dirname, 'router.php');
  const log = fs.openSync(path.join(__dirname, 'server.log'), 'w');
  const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', path.join(ROOT, 'public'), router], {
    cwd: ROOT,
    env: Object.assign({ PHP_CLI_SERVER_WORKERS: '4' }, process.env),
    stdio: ['ignore', log, log],
    // Its own process group: with PHP_CLI_SERVER_WORKERS the server forks
    // workers, and stopping only the parent leaves them on the port.
    detached: true,
  });
  server.exited = false;
  server.once('exit', () => { server.exited = true; });
  return server;
}

// Wait until the server this script started answers. The port was free before
// the start, so the listener is this server. If it exits, it could not start.
async function waitForServer(server, base, port) {
  for (let i = 0; i < 50; i++) {
    if (server.exited) {
      break;
    }
    try {
      await fetch(base + '/login/login.php', { redirect: 'manual' });
      if (!server.exited) {
        return;
      }
    } catch (e) {
      // not listening yet
    }
    await sleep(200);
  }
  throw new Error('The built-in server did not start on port ' + port + '. See tests/Smoke/server.log.');
}

// Start a server on a free port. server.base is its address.
async function startServer(port) {
  if (await portInUse(port)) {
    throw new Error('Port ' + port + ' is already in use. Stop what runs there, or set SMOKE_PORT.');
  }
  const server = spawnServer(port);
  runningServer = server;
  server.base = 'http://127.0.0.1:' + port;
  try {
    await waitForServer(server, server.base, port);
  } catch (e) {
    stopServer(server);
    throw e;
  }
  return server;
}

// The app log: var/logs/<date>-logfile.log. Only read when this script started
// the server, because then the log belongs to this checkout.
const LOG_DIR = path.join(ROOT, 'var', 'logs');
const LOG_PROBLEM = /\bapp\.(WARNING|ERROR|CRITICAL|ALERT|EMERGENCY):/;
const logOffsets = new Map();
let readLog = false;

function logFiles() {
  return fs.existsSync(LOG_DIR) ? fs.readdirSync(LOG_DIR).filter(f => f.endsWith('-logfile.log')) : [];
}

function markLogs() {
  for (const f of logFiles()) {
    logOffsets.set(f, fs.statSync(path.join(LOG_DIR, f)).size);
  }
  readLog = true;
}

// Log lines at WARNING or above written since the last call.
function newLogProblems() {
  const found = [];
  if (!readLog) {
    return found;
  }
  for (const f of logFiles()) {
    const file = path.join(LOG_DIR, f);
    const size = fs.statSync(file).size;
    const from = logOffsets.get(f) || 0;
    if (size > from) {
      const fd = fs.openSync(file, 'r');
      const buf = Buffer.alloc(size - from);
      fs.readSync(fd, buf, 0, buf.length, from);
      fs.closeSync(fd);
      for (const line of buf.toString('utf8').split('\n')) {
        if (LOG_PROBLEM.test(line)) {
          found.push(line.replace(/^\[[^\]]*\]\s*/, ''));
        }
      }
    }
    logOffsets.set(f, size);
  }
  return found;
}

// Sign in and return the path of the first page. Throws when the user cannot get in.
async function signIn(page, base, login, password, timeout) {
  await page.goto(base + '/login/login.php', { waitUntil: 'domcontentloaded', timeout });
  await page.type('#username', login);
  await page.type('#password', password);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout }).catch(() => null),
    page.keyboard.press('Enter'),
  ]);
  const landed = page.url().replace(base, '').split('?')[0];
  if (/\/login\/login\.php/.test(landed)) {
    throw new Error('still on the login page: check the login, or a captcha is showing');
  }
  if (/edit-profile/.test(landed)) {
    throw new Error('the user must change their password: sign in once by hand first');
  }
  return landed;
}

module.exports = { CHROME, PHP_ERROR, sleep, startServer, stopServer, markLogs, newLogProblems, signIn };
