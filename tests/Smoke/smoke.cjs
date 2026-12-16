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
//   SMOKE_TIMEOUT_MS             longest wait for one grid to load (default 120000)

const { spawn } = require('child_process');
const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const ROOT = path.resolve(__dirname, '../..');
const LOGIN = process.env.SMOKE_LOGIN;
const PASSWORD = process.env.SMOKE_PASSWORD;
const PORT = Number(process.env.SMOKE_PORT || 8765);
const TIMEOUT = Number(process.env.SMOKE_TIMEOUT_MS || 120000);
const SHOTS = process.env.SMOKE_SCREENSHOTS || '';
const CHROME = process.env.SMOKE_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

// One request grid per module. A module that is switched off is reported as skipped.
const GRIDS = [
  ['HIV Viral Load', '/vl/requests/vl-requests.php'],
  ['EID', '/eid/requests/eid-requests.php'],
  ['COVID-19', '/covid-19/requests/covid-19-requests.php'],
  ['TB', '/tb/requests/tb-requests.php'],
  ['CD4', '/cd4/requests/cd4-requests.php'],
  ['Hepatitis', '/hepatitis/requests/hepatitis-requests.php'],
  ['Custom Tests', '/generic-tests/requests/view-requests.php'],
];

// Text that PHP prints when a page fails part-way.
const PHP_ERROR = /(Fatal error|Parse error|Warning|Notice|Deprecated|Uncaught)\b.{0,40}(on line|in \/)/;

const sleep = ms => new Promise(r => setTimeout(r, ms));
const results = [];

function report(status, name, detail) {
  results.push(status);
  console.log(status.padEnd(4) + ' ' + name + (detail ? '  (' + detail + ')' : ''));
}

function startServer() {
  const router = path.join(__dirname, 'router.php');
  const log = fs.openSync(path.join(__dirname, 'server.log'), 'w');
  const server = spawn('php', ['-S', '127.0.0.1:' + PORT, '-t', path.join(ROOT, 'public'), router], {
    cwd: ROOT,
    env: Object.assign({ PHP_CLI_SERVER_WORKERS: '4' }, process.env),
    stdio: ['ignore', log, log],
  });
  return server;
}

async function waitForServer(base) {
  for (let i = 0; i < 50; i++) {
    try {
      const res = await fetch(base + '/login/login.php', { redirect: 'manual' });
      if (res.status > 0) {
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

function markLogs() {
  for (const f of fs.existsSync(LOG_DIR) ? fs.readdirSync(LOG_DIR) : []) {
    if (f.endsWith('-logfile.log')) {
      logOffsets.set(f, fs.statSync(path.join(LOG_DIR, f)).size);
    }
  }
}

// Log lines at WARNING or above written since the last call.
function newLogProblems() {
  const found = [];
  for (const f of fs.existsSync(LOG_DIR) ? fs.readdirSync(LOG_DIR) : []) {
    if (!f.endsWith('-logfile.log')) {
      continue;
    }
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
          found.push(line.replace(/^\[[^\]]*\]\s*/, '').slice(0, 160));
        }
      }
    }
    logOffsets.set(f, size);
  }
  return found;
}

// A note on what the app log gained since the last call, or ''.
function logNote() {
  const logged = SERVER_STARTED ? newLogProblems() : [];
  return logged.length ? 'app log: ' + logged[0] + (logged.length > 1 ? ' (+' + (logged.length - 1) + ' more)' : '') : '';
}

let SERVER_STARTED = false;

// The main grid on the page: the first DataTable that has an id.
async function mainGrid(page) {
  return page.evaluate(() => {
    const t = document.querySelector('.dataTables_wrapper table.dataTable[id]');
    return t ? '#' + t.id : null;
  });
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

(async () => {
  if (!LOGIN || !PASSWORD) {
    console.error('Set SMOKE_LOGIN and SMOKE_PASSWORD.');
    process.exit(2);
  }

  let server = null;
  let base = (process.env.SMOKE_BASE_URL || '').replace(/\/$/, '');
  if (!base) {
    base = 'http://127.0.0.1:' + PORT;
    server = startServer();
    await waitForServer(base);
    SERVER_STARTED = true;
    markLogs();
  }
  if (SHOTS) {
    fs.mkdirSync(SHOTS, { recursive: true });
  }

  const browser = await puppeteer.launch({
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

  try {
    // Sign in.
    await page.goto(base + '/login/login.php', { waitUntil: 'domcontentloaded' });
    await page.type('#username', LOGIN);
    await page.type('#password', PASSWORD);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: TIMEOUT }).catch(() => null),
      page.keyboard.press('Enter'),
    ]);
    if (/\/login\/login\.php/.test(page.url())) {
      report('FAIL', 'Sign in', 'still on the login page: check the login, or a captcha is showing');
      return;
    }
    const signInNote = logNote();
    report(signInNote ? 'FAIL' : 'PASS', 'Sign in', signInNote || page.url().replace(base, ''));

    // Each module's request grid.
    for (const [name, url] of GRIDS) {
      pageErrors.length = 0;
      serverErrors.length = 0;
      const res = await page.goto(base + url, { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
      const landed = page.url().replace(base, '').split('?')[0];
      if (landed !== url) {
        const note = logNote();
        report(note ? 'FAIL' : 'SKIP', name + ' requests', 'went to ' + landed + ': module off or no access' + (note ? '; ' + note : ''));
        continue;
      }
      const status = res ? res.status() : 0;
      const html = await page.content();
      const phpError = (html.match(PHP_ERROR) || [])[0];
      const grid = await mainGrid(page);
      if (status !== 200 || phpError || !grid) {
        const note = logNote();
        report('FAIL', name + ' requests', (status !== 200 ? 'HTTP ' + status : phpError ? 'PHP: ' + phpError : 'no grid on the page') + (note ? '; ' + note : ''));
        continue;
      }
      let state;
      try {
        state = await settledGrid(page, grid);
      } catch (e) {
        const note = logNote();
        report('FAIL', name + ' requests', 'grid still loading after ' + TIMEOUT + ' ms' + (note ? '; ' + note : ''));
        continue;
      }
      if (SHOTS) {
        await page.screenshot({ path: path.join(SHOTS, url.split('/')[1] + '.png') });
      }
      const problems = [];
      if (state.error) {
        problems.push('grid says: ' + state.error);
      }
      if (pageErrors.length) {
        problems.push('script error: ' + pageErrors[0]);
      }
      if (serverErrors.length) {
        problems.push('server error: ' + serverErrors[0]);
      }
      const note = logNote();
      if (note) {
        problems.push(note);
      }
      report(problems.length ? 'FAIL' : 'PASS', name + ' requests', problems.join('; ') || state.rows + ' rows shown');
    }

    // Sign out.
    await page.goto(base + '/login/logout.php', { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
    await page.goto(base + GRIDS[0][1], { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
    const out = /\/login\/login\.php/.test(page.url());
    report(out ? 'PASS' : 'FAIL', 'Sign out', out ? 'a grid page now goes to the login page' : 'still signed in at ' + page.url());
  } finally {
    await browser.close();
    if (server) {
      server.kill();
    }
    const failed = results.filter(s => s === 'FAIL').length;
    const skipped = results.filter(s => s === 'SKIP').length;
    console.log(failed ? failed + ' FAILED' : 'ALL PASSED' + (skipped ? ' (' + skipped + ' skipped)' : ''));
    process.exitCode = failed ? 1 : 0;
  }
})().catch(e => {
  console.error(e);
  process.exit(1);
});
