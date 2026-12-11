// Browser test. Needs: playwright, jsqr, pngjs (dev only).  Run: NODE_PATH=... node src/test.cjs  (screenshots go to the cwd)
const { chromium } = require('playwright');
const jsQR = require('jsqr');
const { PNG } = require('pngjs');
const fs = require('fs');
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1200, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  const errors = [], requests = [];
  page.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
  page.on('pageerror', e => errors.push('PAGEERROR ' + e.message));
  page.on('request', r => { if (!/^(file|data|blob|about):/.test(r.url())) requests.push(r.url()); });
  await ctx.route(/^https?:/, r => { requests.push('BLOCKED ' + r.request().url()); r.abort(); });
  const url = 'file://' + require('path').resolve(__dirname, '..', 'index.html') + '';
  await page.goto(url);
  await page.fill('input[name=name]', 'مريض <b>تجريبي</b> أحمد');
  await page.fill('input[name=phone]', '٠١٠٠١٢٣٤٥٦٧');
  await page.click('.add-form button[type=submit]');
  await page.waitForSelector('.qr-box svg');
  // settings: set base url
  await page.click('[data-tab=settings]');
  await page.fill('#s-url', 'https://clinic.example.org/');
  await page.click('#s-save');
  await page.click('[data-tab=patients]');
  await page.click('.pitem');
  const link = await page.textContent('.qr-box .link');
  // decode QR: render svg to png via screenshot of the element
  const el = await page.$('.qr-box svg');
  const buf = await el.screenshot();
  const png = PNG.sync.read(buf);
  const res = jsQR(new Uint8ClampedArray(png.data), png.width, png.height);
  console.log('link text   :', link);
  console.log('decoded QR  :', res && res.data);
  console.log('QR matches  :', res && res.data === link);
  // token QR on pass
  const tok = await (await page.$('.pass-code svg')).screenshot();
  const p2 = PNG.sync.read(tok); const r2 = jsQR(new Uint8ClampedArray(p2.data), p2.width, p2.height);
  console.log('pass code   :', r2 && r2.data, '| len', r2 && r2.data.length);
  // PNG download decode
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('[data-act=png]')]);
  const path = await dl.path(); const p3 = PNG.sync.read(fs.readFileSync(path)); const r3 = jsQR(new Uint8ClampedArray(p3.data), p3.width, p3.height);
  console.log('PNG decoded :', r3 && r3.data === link);
  // XSS check: name shown as text
  console.log('name text   :', await page.textContent('.d-head h2'), '| injected <b> elements:', await page.$$eval('.d-head h2 b', e => e.length));
  console.log('phone       :', await page.textContent('.d-head p'));
  // send blocked before card
  console.log('send disabled before card:', await page.$eval('#one .send', b => b.disabled));
  await page.click('[data-act=sim-ios]');
  await page.click('#one [data-tpl="0"]');
  console.log('preview     :', await page.textContent('#one .pv'));
  await page.fill('#one textarea', 'تشخيص جديد لـ {الاسم}');
  console.log('risky warn  :', await page.textContent('#one .warn'));
  await page.fill('#one textarea', 'أهلًا {الاسم}، تذكير بموعدك غدًا.');
  await page.click('#one .send');
  await page.click('[data-act=sim-visit]');
  await page.click('[data-tab=activity]');
  console.log('strip       :', (await page.textContent('.strip')).replace(/\s+/g, ' '));
  // duplicate phone
  await page.click('[data-tab=patients]');
  await page.fill('input[name=name]', 'ثاني'); await page.fill('input[name=phone]', '+201001234567');
  await page.click('.add-form button[type=submit]');
  console.log('dup error   :', await page.textContent('.err'));
  // persistence
  await page.reload();
  console.log('persisted   :', await page.$$eval('.pitem', e => e.length), 'patient(s); url:', await page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')).settings.baseUrl));
  // check-in by token
  const token = await page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')).patients[0].token);
  await page.fill('#checkin', token); await page.press('#checkin', 'Enter');
  console.log('visits after checkin:', await page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')).patients[0].visits));
  // import/export roundtrip
  await page.click('[data-tab=settings]');
  const [ex] = await Promise.all([page.waitForEvent('download'), page.click('#exp')]);
  const exp = fs.readFileSync(await ex.path(), 'utf8');
  console.log('export ok   :', JSON.parse(exp).patients.length);
  // screenshots
  await page.click('[data-tab=patients]'); await page.click('.pitem');
  await page.screenshot({ path: 'desktop.png', fullPage: true });
  const saved = await page.evaluate(() => localStorage.getItem('wallet-console.v1'));
  const m = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 });
  await m.addInitScript(v => { if (!localStorage.getItem('wallet-console.v1')) localStorage.setItem('wallet-console.v1', v); }, saved);
  const mp = await m.newPage(); await m.route(/^https?:/, r => r.abort());
  await mp.goto(url); await mp.click('.pitem');
  await mp.screenshot({ path: 'phone-detail.png', fullPage: true });
  await mp.click('.back'); await mp.screenshot({ path: 'phone-list.png' });
  console.log('RTL dir     :', await mp.evaluate(() => document.documentElement.dir));
  console.log('external requests:', JSON.stringify(requests));
  console.log('console errors   :', JSON.stringify(errors));
  await browser.close();
})().catch(e => { console.error('TEST FAIL', e); process.exit(1); });
