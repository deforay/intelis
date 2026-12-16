// Browser smoke checks: sign in, then open each module's request grid.
// Run by hand to see that nothing major broke. Not part of CI.
//
//   SMOKE_LOGIN=<login id> SMOKE_PASSWORD=<password> node smoke.cjs
//
// Environment:
//   SMOKE_LOGIN, SMOKE_PASSWORD  the user to sign in as (required)
//   SMOKE_BASE_URL               a running instance, such as https://vlsm.test.
//                                Unset: start PHP's built-in server on SMOKE_PORT.
//   SMOKE_PORT                   port for the built-in server (default 8765)
//   APPLICATION_ENV              passed to the built-in server, which reads
//                                configs/config.<APPLICATION_ENV>.php (default production)
//   SMOKE_CHROME                 Chrome binary (default: the macOS app path)
//   SMOKE_SCREENSHOTS            folder for a screenshot of each page (optional)
//   SMOKE_TIMEOUT_MS             longest wait for one page or grid (default 120000)

const { spawn } = require('child_process');
const fs = require('fs');
const net = require('net');
const path = require('path');
const puppeteer = require('puppeteer-core');

const ROOT = path.resolve(__dirname, '../..');
const LOGIN = process.env.SMOKE_LOGIN;
const PASSWORD = process.env.SMOKE_PASSWORD;
const PORT = Number(process.env.SMOKE_PORT || 8765);
const TIMEOUT = Number(process.env.SMOKE_TIMEOUT_MS || 120000);
const SHOTS = process.env.SMOKE_SCREENSHOTS || '';
const CHROME = process.env.SMOKE_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

// One request grid per module. A page that answers 403 (module switched off,
// or the user has no access) is reported as skipped.
const GRIDS = [
  ['HIV Viral Load', '/vl/requests/vl-requests.php'],
  ['EID', '/eid/requests/eid-requests.php'],
  ['COVID-19', '/covid-19/requests/covid-19-requests.php'],
  ['TB', '/tb/requests/tb-requests.php'],
  ['CD4', '/cd4/requests/cd4-requests.php'],
  ['Hepatitis', '/hepatitis/requests/hepatitis-requests.php'],
  ['Custom Tests', '/generic-tests/requests/view-requests.php'],
];

const GRID_SELECTOR = '.dataTables_wrapper table.dataTable[id]';

// A PHP diagnostic as display_errors prints it, read from the page text (tags
// removed): "Fatal error: ... in /path/file.php on line 12" or "...file.php:12".
const PHP_ERROR = /\b(Fatal error|Parse error|Warning|Notice|Deprecated)\s*:[^\n]*?\bin [^\n]+?\.php(?: on line \d+|:\d+)/;

// The app log lines that a 403 writes: the access check's warning and the
// error page's entry. They belong to the skip, not a failure.
const ACCESS_DENIED = /app\.WARNING: Access denied\b|app\.ERROR: Forbidden : 403 :/;

const sleep = ms => new Promise(r => setTimeout(r, ms));
const results = [];

function report(status, name, detail) {
  results.push(status);
  console.log(status.padEnd(4) + ' ' + name + (detail ? '  (' + detail + ')' : ''));
}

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
  try {
    process.kill(-server.pid, 'SIGTERM');
  } catch (e) {
    // already gone
  }
}

function startServer() {
  const router = path.join(__dirname, 'router.php');
  const log = fs.openSync(path.join(__dirname, 'server.log'), 'w');
  const server = spawn('php', ['-S', '127.0.0.1:' + PORT, '-t', path.join(ROOT, 'public'), router], {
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
async function waitForServer(server, base) {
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
  throw new Error('The built-in server did not start on port ' + PORT + '. See tests/Smoke/server.log.');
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

function summarize(lines) {
  return lines.length ? 'app log: ' + lines[0].slice(0, 160) + (lines.length > 1 ? ' (+' + (lines.length - 1) + ' more)' : '') : '';
}

// Wait until the grid has no loading or waiting class, then read its state.
async function settledGrid(page, sel) {
  await sleep(300);
  await page.waitForFunction(s => {
    const w = document.querySelector(s).closest('.dataTables_wrapper');
    return !w.classList.contains('dt-loading') && !w.classList.contains('dt-waiting');
  }, { timeout: TIMEOUT }, sel);
  return page.evaluate(s => {
    const t = document.querySelector(s);
    const visible = r => r.offsetParent !== null;
    const error = Array.from(t.querySelectorAll('tbody tr.dt-error')).filter(visible)[0];
    return {
      error: error ? error.textContent.trim() : '',
      rows: Array.from(t.querySelectorAll('tbody tr')).filter(visible).length,
    };
  }, sel);
}

// Open one grid page and report on it. Returns 'PASS', 'FAIL' or 'SKIP'.
async function checkGrid(page, base, name, url, pageErrors, serverErrors) {
  const label = name + ' requests';
  pageErrors.length = 0;
  serverErrors.length = 0;

  const res = await page.goto(base + url, { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
  const status = res ? res.status() : 0;
  const landed = page.url().replace(base, '').split('?')[0];

  const redirected = res ? res.request().redirectChain().length > 0 : false;
  if (status === 403 && landed === url && !redirected) {
    const logged = newLogProblems().filter(l => !ACCESS_DENIED.test(l));
    report(logged.length ? 'FAIL' : 'SKIP', label, 'HTTP 403: module switched off or no access' + (logged.length ? '; ' + summarize(logged) : ''));
    return logged.length ? 'FAIL' : 'SKIP';
  }
  if (landed !== url || redirected) {
    const to = page.url().replace(base, '');
    report('FAIL', label, 'redirected to ' + to + (/edit-profile/.test(landed) ? ': the user must change their password first' : ''));
    newLogProblems();
    return 'FAIL';
  }

  const text = await page.evaluate(() => document.body ? document.body.innerText : '');
  const phpError = (text.match(PHP_ERROR) || [])[0];
  const problems = [];
  if (status !== 200) {
    problems.push('HTTP ' + status);
  }
  if (phpError) {
    problems.push('PHP: ' + phpError.slice(0, 160));
  }

  let state = null;
  if (!problems.length) {
    const grid = await page.waitForSelector(GRID_SELECTOR, { timeout: TIMEOUT }).then(() => true, () => false);
    if (!grid) {
      problems.push('no grid on the page after ' + TIMEOUT + ' ms');
    } else {
      const sel = await page.evaluate(s => '#' + document.querySelector(s).id, GRID_SELECTOR);
      state = await settledGrid(page, sel).catch(() => null);
      if (!state) {
        problems.push('grid still loading after ' + TIMEOUT + ' ms');
      } else if (state.error) {
        problems.push('grid says: ' + state.error);
      }
    }
  }

  if (SHOTS) {
    await page.screenshot({ path: path.join(SHOTS, url.split('/')[1] + '.png') });
  }
  if (pageErrors.length) {
    problems.push('script error: ' + pageErrors[0]);
  }
  if (serverErrors.length) {
    problems.push('server error: ' + serverErrors[0]);
  }
  const logged = summarize(newLogProblems());
  if (logged) {
    problems.push(logged);
  }

  report(problems.length ? 'FAIL' : 'PASS', label, problems.join('; ') || state.rows + ' rows shown');
  return problems.length ? 'FAIL' : 'PASS';
}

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

async function run() {
  let server = null;
  let browser = null;
  let finished = false;

  try {
    let base = (process.env.SMOKE_BASE_URL || '').replace(/\/$/, '');
    if (!base) {
      if (await portInUse(PORT)) {
        throw new Error('Port ' + PORT + ' is already in use. Stop what runs there, or set SMOKE_PORT.');
      }
      base = 'http://127.0.0.1:' + PORT;
      server = startServer();
      runningServer = server;
      await waitForServer(server, base);
      markLogs();
    }
    if (SHOTS) {
      fs.mkdirSync(SHOTS, { recursive: true });
    }

    browser = await puppeteer.launch({
      executablePath: CHROME,
      headless: 'new',
      acceptInsecureCerts: true,
      args: ['--window-size=1400,900'],
    });
    const page = await browser.newPage();
    await page.setViewport({ width: 1400, height: 900 });

    const pageErrors = [];
    page.on('pageerror', e => pageErrors.push(String(e).split('\n')[0]));
    // Server answers of 500 and above, for any request the page makes.
    const serverErrors = [];
    page.on('response', r => {
      if (r.status() >= 500) {
        serverErrors.push(r.status() + ' ' + r.url().replace(base, ''));
      }
    });

    // Sign in.
    await page.goto(base + '/login/login.php', { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
    await page.type('#username', LOGIN);
    await page.type('#password', PASSWORD);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: TIMEOUT }).catch(() => null),
      page.keyboard.press('Enter'),
    ]);
    const after = page.url().replace(base, '').split('?')[0];
    if (/\/login\/login\.php/.test(after)) {
      report('FAIL', 'Sign in', 'still on the login page: check the login, or a captcha is showing');
      finished = true;
      return;
    }
    if (/edit-profile/.test(after)) {
      report('FAIL', 'Sign in', 'the user must change their password: sign in once by hand first');
      finished = true;
      return;
    }
    const signInLog = summarize(newLogProblems());
    report(signInLog ? 'FAIL' : 'PASS', 'Sign in', signInLog || after);

    // Each module's request grid.
    const outcomes = [];
    for (const [name, url] of GRIDS) {
      outcomes.push(await checkGrid(page, base, name, url, pageErrors, serverErrors));
    }
    if (!outcomes.includes('PASS')) {
      report('FAIL', 'Request grids', 'no grid was checked: the user needs access to at least one module');
    }

    // Sign out.
    await page.goto(base + '/login/logout.php', { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
    await page.goto(base + GRIDS[0][1], { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
    const out = /\/login\/login\.php/.test(page.url());
    report(out ? 'PASS' : 'FAIL', 'Sign out', out ? 'a grid page now goes to the login page' : 'still signed in at ' + page.url());
    finished = true;
  } catch (e) {
    report('FAIL', 'Run stopped', String(e && e.message ? e.message : e).split('\n')[0]);
  } finally {
    if (browser) {
      await browser.close().catch(() => {});
    }
    if (server) {
      stopServer(server);
    }
    // In finally, so every return path above sets the exit code.
    const failed = results.filter(s => s === 'FAIL').length;
    const skipped = results.filter(s => s === 'SKIP').length;
    if (failed || !finished) {
      console.log((failed || 1) + ' FAILED');
      process.exitCode = 1;
    } else {
      console.log('ALL PASSED' + (skipped ? ' (' + skipped + ' skipped)' : ''));
      process.exitCode = 0;
    }
  }
}

if (!LOGIN || !PASSWORD) {
  console.error('Set SMOKE_LOGIN and SMOKE_PASSWORD.');
  process.exit(2);
}
run();
