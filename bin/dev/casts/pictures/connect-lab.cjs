// Takes the pictures on docs/guides/connect-lab-to-sts.md and on the install
// guide: the STS administrator creates a setup key, and the lab types it in
// the browser setup. Run by `bin/dev/record-casts --pictures`, which starts
// both machines as containers and passes their ports.
//
// Everything on screen is the real application doing the real steps, so a
// changed page or a broken step stops the run. Two things are drawn in: a
// frame around what to click, and the example key the guide's text uses in
// place of the one just made.

const { spawnSync } = require('node:child_process');
const path = require('node:path');
const puppeteer = require(path.resolve(__dirname, '../../../../tests/Smoke/node_modules/puppeteer-core'));

const OUT = process.env.PICTURES_OUT;
const CHROME = process.env.SMOKE_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const STS = 'https://sts.example.org';
const LAB = 'http://intelis';
const LAB_NAME = 'Central Reference Laboratory';
const EXAMPLE_KEY = '4821-0937-5562-1048';
const WAIT = 180000;

const sleep = ms => new Promise(r => setTimeout(r, ms));

// Draws one frame around the parts of the page a step names, as a box laid over
// the page: the application's own styles cannot hide it. The pictures remove it.
async function frame(page, selectors) {
  await page.evaluate(list => {
    const rects = list.map(s => {
      const el = document.querySelector(s);
      if (!el) throw new Error('nothing to frame: ' + s);
      return el.getBoundingClientRect();
    });
    if (!rects.length) return;
    const left = Math.min(...rects.map(r => r.left)) - 5;
    const top = Math.min(...rects.map(r => r.top)) - 5;
    const box = document.createElement('div');
    box.className = 'picture-frame';
    box.style.cssText = `position:absolute; pointer-events:none; z-index:99999; border:3px solid #e8590c;
      border-radius:6px; box-sizing:border-box; left:${left + scrollX}px; top:${top + scrollY}px;
      width:${Math.max(...rects.map(r => r.right)) + 5 - left}px;
      height:${Math.max(...rects.map(r => r.bottom)) + 5 - top}px;`;
    document.body.append(box);
  }, selectors);
}

async function shot(page, name, selector, { frames = [], padding = 12, maxWidth = Infinity } = {}) {
  await page.evaluate(() => {
    if (document.activeElement) document.activeElement.blur();
    scrollTo(0, 0);
  });
  await page.mouse.move(0, 0);
  await sleep(500);
  await frame(page, frames);
  const clip = await page.evaluate((s, pad, max) => {
    const r = document.querySelector(s).getBoundingClientRect();
    return {
      x: Math.max(0, r.x + scrollX - pad), y: Math.max(0, r.y + scrollY - pad),
      width: Math.min(max, r.width + 2 * pad), height: r.height + 2 * pad,
    };
  }, selector, padding, maxWidth === Infinity ? 1e6 : maxWidth);
  await page.screenshot({ path: path.join(OUT, name + '.png'), clip, captureBeyondViewport: false });
  await page.evaluate(() => document.querySelectorAll('.picture-frame').forEach(el => el.remove()));
  console.log('  ' + name + '.png');
}

const setValue = (page, selector, value) => page.evaluate((s, v) => {
  const el = document.querySelector(s);
  if (!el) throw new Error('no field ' + s);
  if (el.selectize) el.selectize.setValue(v); else { el.value = v; window.jQuery(el).trigger('change'); }
}, selector, value);

const visible = (page, selector) => page.waitForFunction(s => {
  const el = document.querySelector(s);
  return el && el.offsetParent !== null;
}, { timeout: WAIT }, selector);

const unblocked = page => page.waitForFunction(() => !document.querySelector('.blockUI'), { timeout: WAIT });

async function next(page, step) {
  await page.click(`#step-${step} .nextBtn`);
  await visible(page, `#step-${step + 1}`);
}

async function openWizard(page, base) {
  await page.goto(base + '/setup/index.php', { waitUntil: 'networkidle2', timeout: WAIT });
  await visible(page, '#step-1');
  // The page fills in this machine's MySQL password. Never in a picture.
  await page.evaluate(() => { document.querySelector('#dbPassword').type = 'password'; });
}

async function fillAdmin(page) {
  await page.type('#login-email', 'admin@example.org');
  await page.type('#login-username', 'Lab Administrator');
  await page.type('#login-id', 'admin');
  await page.type('#password', 'Example-Pass1');
  await page.type('#confirmPassword', 'Example-Pass1');
}

async function finishWizard(page) {
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2', timeout: WAIT }),
    page.click('#step-3 button[type=submit]'),
  ]);
  await page.waitForSelector('#username', { timeout: WAIT });
}

async function instanceAnswers(page) {
  await setValue(page, '#enabledModules', ['vl', 'eid', 'tb']);
  await setValue(page, '#default_time_zone', 'Etc/UTC').catch(() => null);
  await page.evaluate(() => {
    const zone = document.querySelector('#default_time_zone');
    if (!zone.value) window.jQuery(zone).val('UTC').trigger('change');
    const form = document.querySelector('#vl_form');
    if (!form.value) window.jQuery(form).val(form.options[1].value).trigger('change');
  });
  await setValue(page, '#app_locale', 'en_US');
}

// The country's request form is the reader's own choice: show it unanswered.
async function withoutCountry(page, take) {
  const chosen = await page.evaluate(() => {
    const form = document.querySelector('#vl_form');
    const was = form.value;
    window.jQuery(form).val('').trigger('change');
    return was;
  });
  await take();
  await page.evaluate(v => window.jQuery('#vl_form').val(v).trigger('change'), chosen);
}

async function run() {
  const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: true,
    acceptInsecureCerts: true,
    args: [
      `--host-resolver-rules=MAP sts.example.org:443 127.0.0.1:${process.env.STS_PORT}, MAP intelis:80 127.0.0.1:${process.env.LAB_PORT}`,
      '--disable-features=HttpsUpgrades,HttpsFirstBalancedModeAutoEnable',
    ],
  });
  let page;
  try {
    const open = async () => {
      page = await (await browser.createBrowserContext()).newPage();
      // Taller than any page here: a picture then needs no resize, which
      // redraws the tables and loses the frames.
      await page.setViewport({ width: 1360, height: 2600, deviceScaleFactor: 2 });
      page.on('dialog', d => { console.log('  the page said: ' + d.message()); d.accept(); });
      page.on('response', r => {
        if (r.status() >= 400) console.log(`  HTTP ${r.status()} from ${r.url()}`);
      });
      return page;
    };

    // --- The STS: its own first setup, then a setup key for the lab ----------
    await open();
    await openWizard(page, STS);
    await next(page, 1);
    await setValue(page, '#instanceType', 'stsmode');
    await instanceAnswers(page);
    await next(page, 2);
    await fillAdmin(page);
    await finishWizard(page);
    await page.type('#username', 'admin');
    await page.type('#password', 'Example-Pass1');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: WAIT }),
      page.keyboard.press('Enter'),
    ]);

    await page.goto(STS + '/facilities/facilities.php', { waitUntil: 'networkidle2', timeout: WAIT });
    const edit = 'table.dataTable tbody a[href*="edit-facility"]';
    await page.waitForSelector(edit, { timeout: WAIT });
    await shot(page, 'sts-facilities', 'section.content .box:has(#facilityDataTable)', { frames: [edit] });

    const editUrl = await page.$eval(edit, a => a.href);
    await page.goto(editUrl, { waitUntil: 'networkidle2', timeout: WAIT });
    await visible(page, '#stsSetupKey');
    // sts-server.sh made a key for the recordings. A lab's page starts with none.
    await page.click('#cancelSetupKey');
    await page.waitForFunction(() => document.querySelector('#setupKeyWaiting').offsetParent === null, { timeout: WAIT });
    await shot(page, 'sts-setup-key-create', '#stsSetupKey', { frames: ['#createSetupKey'], maxWidth: 730 });

    await page.click('#createSetupKey');
    await visible(page, '#setupKeyShown');
    const key = await page.$eval('#setupKeyValue', el => el.value);
    if (!/^\d{4}(-\d{4}){3}$/.test(key)) throw new Error('the STS showed no setup key: ' + key);
    await setValue(page, '#setupKeyValue', EXAMPLE_KEY);
    await shot(page, 'sts-setup-key-shown', '#stsSetupKey', { frames: ['#setupKeyShown'], maxWidth: 730 });
    const stsPage = page;

    // --- The lab: the browser setup, with that key ---------------------------
    await open();
    await openWizard(page, LAB);
    const wizard = '#registerForm';
    await shot(page, 'lab-database-setup', wizard, { frames: ['#step-1 .nextBtn'] });
    await next(page, 1);
    await setValue(page, '#remoteURL', STS);
    await sleep(3000);
    await setValue(page, '#setupKey', EXAMPLE_KEY);
    await withoutCountry(page, () => shot(page, 'lab-instance-setup', wizard, {
      frames: ['#setupKey', '#connectStsButton'],
    }));

    await setValue(page, '#setupKey', key);
    await page.click('#connectStsButton');
    await visible(page, '#stsConnected');
    await unblocked(page);
    const connected = await page.$eval('#stsConnected', el => el.textContent.trim());
    if (!connected.endsWith(LAB_NAME)) throw new Error('connected as the wrong lab: ' + connected);
    await visible(page, '#retryMetadataRow');
    await withoutCountry(page, () => shot(page, 'lab-connected', wizard, { frames: ['#stsConnected'] }));

    await instanceAnswers(page);
    await next(page, 2);
    await fillAdmin(page);
    await shot(page, 'lab-admin-setup', wizard, { frames: ['#step-3 button[type=submit]'] });
    await finishWizard(page);

    // --- The STS again: the lab has synced -----------------------------------
    const sync = spawnSync(process.env.DOCKER,
      ['exec', process.env.LAB_CONTAINER, 'intelis', 'sync-sts'], { encoding: 'utf8' });
    const said = sync.stdout + sync.stderr;
    if (sync.status !== 0 || said.includes('[ERROR]')) throw new Error('the lab did not sync:\n' + said);
    page = stsPage;
    await page.goto(STS + '/admin/monitoring/sync-status.php', { waitUntil: 'networkidle2', timeout: WAIT });
    await page.waitForFunction(n => document.querySelector('.content-wrapper').innerText.includes(n),
      { timeout: WAIT }, LAB_NAME);
    await shot(page, 'sts-lab-sync-status', 'section.content .box:has(table)');
  } catch (e) {
    if (page) await page.screenshot({ path: path.join(OUT, 'failed.png'), fullPage: true }).catch(() => null);
    throw e;
  } finally {
    await browser.close();
  }
}

run().catch(e => { console.error('connect-lab: ' + e.message); process.exit(1); });
