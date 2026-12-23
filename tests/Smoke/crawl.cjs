// Opens every page the menu leads to, and the pages linked from the first row of each
// list, and reports each fault. With CRAWL_SHOTS it saves a picture of each page, and with
// CRAWL_COMPARE it compares them with the pictures of an earlier run.
//
//   SMOKE_LOGIN=<login id> SMOKE_PASSWORD=<password> node crawl.cjs
//
// Run it on a practice database: opening an edit page runs its scripts, and the pictures
// show what the pages show. It follows plain links only, and never a link that names an
// action that changes or sends data. Settings are in README.md.

const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');
const { CHROME, PHP_ERROR, sleep, startServer, stopServer, markLogs, newLogProblems, signIn } = require('./instance.cjs');

const { SMOKE_LOGIN: LOGIN, SMOKE_PASSWORD: PASSWORD } = process.env;
const PORT = Number(process.env.SMOKE_PORT || 8765);
const TIMEOUT = Number(process.env.SMOKE_TIMEOUT_MS || 120000);
const WORKERS = Math.max(1, Number(process.env.CRAWL_WORKERS || 3));
const MAX = Number(process.env.CRAWL_MAX || 400);
const SHOTS = process.env.CRAWL_SHOTS || '';
const COMPARE = process.env.CRAWL_COMPARE || '';

// The *-export-data.php pages only show a list. Their button exports.
const EXPORT_LIST = /-export-data\.php$/;
const UNSAFE = /(^|[/_-])(logout|delete|remove|clear|reset|purge|send|run|download|export|generate|approve|reject|cancel|activate|deactivate|unlock|restore)([/_.-]|$)/i;

// The screen sizes a picture is taken at. 'mini' has the side menu closed.
const VIEWS = {
  wide: { width: 1400, height: 900 },
  mini: { width: 1400, height: 900 },
  phone: { width: 390, height: 844 },
};

// One page for each path. A word or a one-digit number in the query names a page too, such as
// t=vl or e=1. An id does not.
function pageKey(url) {
  const words = [...url.searchParams].filter(([, v]) => /^(\d|[a-z][a-z0-9-]{0,19})$/.test(v) && !/\d{3}/.test(v));
  return url.pathname + (words.length ? '?' + words.map(([k, v]) => k + '=' + v).join('&') : '');
}

function linkToFollow(href, from, base) {
  let url;
  try {
    url = new URL(href, from);
  } catch (e) {
    return null;
  }
  return url.origin === base && /\.php$/.test(url.pathname) && (EXPORT_LIST.test(url.pathname) || !UNSAFE.test(url.pathname)) ? url : null;
}

// Wait until the page's requests and lists are done. Returns what is not.
async function settle(page) {
  const open = [];
  await page.waitForNetworkIdle({ idleTime: 400, timeout: TIMEOUT }).catch(() => open.push('A request'));
  await page.waitForFunction(
    () => !document.querySelector('.dataTables_wrapper.dt-loading, .dataTables_wrapper.dt-waiting'),
    { timeout: TIMEOUT }
  ).catch(() => open.push('A list'));
  return open;
}

async function takePictures(page, key) {
  const file = key.replace(/^\//, '').replace(/[^a-z0-9]+/gi, '_') + '.png';
  for (const [view, size] of Object.entries(VIEWS)) {
    await page.setViewport(size);
    await page.evaluate(mini => document.body.classList.toggle('sidebar-collapse', mini), view === 'mini');
    await sleep(250);
    await page.screenshot({ path: path.join(SHOTS, view, file), fullPage: true });
  }
  await page.setViewport(VIEWS.wide);
  await page.evaluate(() => document.body.classList.remove('sidebar-collapse'));
}

async function visit(page, base, url, key) {
  const faults = new Set();
  const onError = e => faults.add('Script error: ' + String(e.message || e).split('\n')[0]);
  const onDialog = d => { faults.add('Pop-up: ' + d.message().slice(0, 120)); d.dismiss().catch(() => {}); };
  const onResponse = r => {
    if (r.url().startsWith(base) && r.status() >= 400) {
      faults.add(r.status() + ' from ' + new URL(r.url()).pathname);
    }
  };
  // A new page stops the requests of the one before it.
  const onFailed = r => {
    const reason = (r.failure() || {}).errorText;
    if (r.url().startsWith(base) && reason !== 'net::ERR_ABORTED') {
      faults.add(reason + ' for ' + new URL(r.url()).pathname);
    }
  };
  page.on('pageerror', onError).on('dialog', onDialog).on('response', onResponse).on('requestfailed', onFailed);
  let links = [];
  try {
    await page.goto(url.href, { waitUntil: 'domcontentloaded', timeout: TIMEOUT });
    if (/\/login\/login\.php/.test(page.url())) {
      throw new Error('sent to the login page');
    }
    for (const what of await settle(page)) {
      faults.add(what + ' is still loading after ' + TIMEOUT + ' ms');
    }
    const php = (await page.evaluate(() => document.body.innerText)).match(PHP_ERROR);
    if (php) {
      faults.add('PHP: ' + php[0].slice(0, 160));
    }
    if (await page.evaluate(() => Array.from(document.querySelectorAll('tr.dt-error')).some(r => r.offsetParent))) {
      faults.add('A list shows its failure row');
    }
    links = await page.$$eval(
      '.main-sidebar a[href], .content-wrapper a.btn[href], table.dataTable tbody tr:first-child a[href]',
      as => as.map(a => a.getAttribute('href'))
    );
    if (SHOTS) {
      await takePictures(page, key);
    }
  } catch (e) {
    faults.add('Did not open: ' + String(e.message).split('\n')[0]);
  }
  page.off('pageerror', onError).off('dialog', onDialog).off('response', onResponse).off('requestfailed', onFailed);
  return { faults: [...faults], links };
}

async function newSession(browser, base) {
  const context = await browser.createBrowserContext();
  const page = await context.newPage();
  await page.setViewport(VIEWS.wide);
  // Nothing moves in a picture.
  await page.evaluateOnNewDocument(() => document.addEventListener('DOMContentLoaded', () => {
    const style = document.createElement('style');
    style.textContent = '*, *::before, *::after { animation: none !important; transition: none !important; caret-color: transparent !important; }';
    document.head.append(style);
    if (window.Highcharts) {
      window.Highcharts.setOptions({ chart: { animation: false }, plotOptions: { series: { animation: false } } });
    }
  }));
  await signIn(page, base, LOGIN, PASSWORD, TIMEOUT);
  return { page, landed: page.url() };
}

// Click the menu button on a wide screen and on a phone. Each click must change the page.
async function checkMenu(page) {
  const faults = [];
  if (!await page.$('.main-sidebar a[href]')) {
    faults.push('The side menu has no links');
  }
  for (const [view, name] of [['wide', 'sidebar-collapse'], ['phone', 'sidebar-open']]) {
    await page.setViewport(VIEWS[view]);
    await page.evaluate(() => window.scrollTo(0, 0));
    // The button moves when the menu closes.
    const button = () => page.$eval('.sidebar-toggle', b => {
      const { x, y, width, height } = b.getBoundingClientRect();
      return [x + width / 2, y + height / 2];
    }).catch(() => [0, 0]);
    const state = () => page.evaluate(c => document.body.classList.contains(c), name);
    const states = [await state()];
    for (let i = 0; i < 2; i++) {
      await page.mouse.click(...await button());
      await sleep(600);
      states.push(await state());
    }
    if (states[0] === states[1] || states[1] === states[2]) {
      faults.push('The menu button does not open and close the menu (' + view + ')');
    }
  }
  await page.setViewport(VIEWS.wide);
  return faults;
}

async function crawl(browser, base) {
  // One sign-in for each worker: PHP locks a session for each request.
  const sessions = [];
  for (let i = 0; i < WORKERS; i++) {
    sessions.push(await newSession(browser, base));
  }
  const start = new URL(sessions[0].landed);
  const queue = [start];
  const seen = new Set([pageKey(start)]);
  const results = [{ page: 'side menu', faults: await checkMenu(sessions[0].page) }];
  let busy = 0;
  await Promise.all(sessions.map(async ({ page }) => {
    while (results.length + busy <= MAX) {
      const url = queue.shift();
      if (!url) {
        if (!busy) {
          return;
        }
        await sleep(50);
        continue;
      }
      busy++;
      const key = pageKey(url);
      const { faults, links } = await visit(page, base, url, key);
      busy--;
      results.push({ page: key, faults });
      process.stdout.write(faults.length ? 'x' : '.');
      for (const next of links.map(href => linkToFollow(href, url, base)).filter(Boolean)) {
        if (!seen.has(pageKey(next))) {
          seen.add(pageKey(next));
          queue.push(next);
        }
      }
    }
  }));
  console.log('');
  if (queue.length) {
    console.log('Stopped at CRAWL_MAX (' + MAX + ') with ' + queue.length + ' pages not opened.');
  }
  return results;
}

// The share of each picture that differs from the earlier run, worst first. Chrome compares them.
async function compare(browser) {
  const page = await browser.newPage();
  const read = file => 'data:image/png;base64,' + fs.readFileSync(file).toString('base64');
  const changed = [];
  for (const view of Object.keys(VIEWS)) {
    const names = new Set([COMPARE, SHOTS].flatMap(dir => fs.readdirSync(path.join(dir, view)).filter(f => f.endsWith('.png'))));
    for (const name of [...names].sort()) {
      const [before, after] = [COMPARE, SHOTS].map(dir => path.join(dir, view, name));
      if (!fs.existsSync(before) || !fs.existsSync(after)) {
        changed.push({ picture: view + '/' + name, share: 1, note: 'only in the ' + (fs.existsSync(before) ? 'earlier' : 'new') + ' run' });
        continue;
      }
      const found = await page.evaluate(async sources => {
        const [a, b] = await Promise.all(sources.map(async src => createImageBitmap(await (await fetch(src)).blob())));
        const width = Math.max(a.width, b.width);
        const height = Math.max(a.height, b.height);
        const pixels = image => {
          const context = new OffscreenCanvas(width, height).getContext('2d');
          context.drawImage(image, 0, 0);
          return context.getImageData(0, 0, width, height).data;
        };
        const [x, y] = [pixels(a), pixels(b)];
        let count = 0;
        for (let i = 0; i < x.length; i += 4) {
          if (Math.abs(x[i] - y[i]) + Math.abs(x[i + 1] - y[i + 1]) + Math.abs(x[i + 2] - y[i + 2]) + Math.abs(x[i + 3] - y[i + 3]) > 30) {
            count++;
          }
        }
        return { share: count / (width * height), sizes: [a.width + 'x' + a.height, b.width + 'x' + b.height] };
      }, [read(before), read(after)]);
      if (found.share > 0) {
        changed.push({ picture: view + '/' + name, share: found.share, note: found.sizes[0] === found.sizes[1] ? '' : found.sizes.join(' -> ') });
      }
    }
  }
  return changed.sort((a, b) => b.share - a.share);
}

async function run() {
  if (SHOTS) {
    fs.mkdirSync(SHOTS, { recursive: true });
    if (COMPARE && fs.realpathSync(SHOTS) === fs.realpathSync(COMPARE)) {
      throw new Error('CRAWL_SHOTS and CRAWL_COMPARE name the same folder.');
    }
  }
  for (const view of SHOTS ? Object.keys(VIEWS) : []) {
    const folder = path.join(SHOTS, view);
    fs.mkdirSync(folder, { recursive: true });
    // A picture left from an earlier run would hide a page that is gone.
    for (const name of fs.readdirSync(folder).filter(f => f.endsWith('.png'))) {
      fs.unlinkSync(path.join(folder, name));
    }
  }
  const server = process.env.SMOKE_BASE_URL ? null : await startServer(PORT);
  const base = server ? server.base : new URL(process.env.SMOKE_BASE_URL).origin;
  let browser = null;
  try {
    if (server) {
      markLogs();
    }
    browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new', acceptInsecureCerts: true });
    const results = await crawl(browser, base);
    // Several pages are open at once, so a log line is reported on its own.
    results.push(...[...new Set(newLogProblems().map(l => l.slice(0, 200)))].map(l => ({ page: 'app log', faults: [l] })));

    const byFault = new Map();
    for (const { page, faults } of results) {
      for (const fault of faults) {
        byFault.set(fault, [...(byFault.get(fault) || []), page]);
      }
    }
    console.log(results.filter(r => r.page.startsWith('/')).length + ' pages opened, ' + byFault.size + ' different faults');
    for (const [fault, pages] of [...byFault].sort((a, b) => b[1].length - a[1].length)) {
      console.log('\n' + pages.length + ' x ' + fault + '\n   ' + pages.slice(0, 5).join('\n   ') + (pages.length > 5 ? '\n   and ' + (pages.length - 5) + ' more' : ''));
    }
    process.exitCode = byFault.size ? 1 : 0;

    if (SHOTS && COMPARE) {
      const changed = await compare(browser);
      console.log('\n' + changed.length + ' pictures differ from ' + COMPARE);
      for (const { picture, share, note } of changed) {
        console.log((share * 100).toFixed(2).padStart(7) + '%  ' + picture + (note ? '  (' + note + ')' : ''));
      }
    }
  } finally {
    if (browser) {
      await browser.close().catch(() => {});
    }
    if (server) {
      stopServer(server);
    }
  }
}

if (!LOGIN || !PASSWORD) {
  console.error('Set SMOKE_LOGIN and SMOKE_PASSWORD.');
  process.exit(2);
}
run().catch(e => {
  console.error('Run stopped: ' + e.message);
  process.exitCode = 1;
}).finally(() => {
  // A helper process of Chrome can outlive it and keep this script open.
  process.exit();
});
