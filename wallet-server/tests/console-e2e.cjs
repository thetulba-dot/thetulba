const { chromium } = require('playwright');
const { execSync } = require('child_process');
const fs = require('fs');
const BASE = process.env.BASE, SB = process.env.SB, KEY = 'test-admin-key-0123456789-abcdefghij';
let pass = 0, fail = 0;
const ok = (n, c, extra) => { c ? pass++ : fail++; console.log((c ? '  ok   ' : '  FAIL ') + n + (c ? '' : ' :: ' + extra)); };

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1100, height: 900 } });
  const page = await ctx.newPage();
  const errors = [], external = [];
  page.on('pageerror', e => errors.push(String(e)));
  page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push(m.text()); });
  page.on('request', r => { if (!r.url().startsWith(BASE) && !r.url().startsWith('data:') && !r.url().startsWith('blob:')) external.push(r.url()); });

  await page.goto(BASE + '/admin');
  ok('login form shown', await page.locator('.login').count() === 1);
  ok('tabs hidden before login', !(await page.locator('.tabs').isVisible()));
  ok('no demo banner in server mode', !(await page.locator('#modeBar').isVisible()));
  const apiVar = await page.evaluate(() => window.WALLET_API);
  ok('WALLET_API injected', apiVar === '/api', apiVar);

  await page.fill('.login input', 'wrong-key'); await page.click('.login button');
  await page.waitForSelector('.login .err:not([hidden])');
  ok('wrong key rejected', /غير صحيح/.test(await page.textContent('.login .err')));
  ok('no clinic data in page before login', (await page.content()).indexOf('عيادة الاختبار') < 0);

  await page.fill('.login input', KEY); await page.click('.login button');
  await page.waitForSelector('.add-form');
  ok('logged in, patients view', true);
  ok('key kept only in sessionStorage', await page.evaluate(() => !localStorage.getItem('wallet-console.v1') && sessionStorage.getItem('wallet-admin-key') !== null));
  ok('clinic name from server', (await page.textContent('#clinicName')) === 'عيادة الاختبار');

  // add patient (hostile name)
  await page.fill('input[name=name]', '<img src=x onerror=alert(1)> سارة');
  await page.fill('input[name=phone]', '+201001234567');
  await page.click('.add-form button[type=submit]');
  await page.waitForSelector('#detail h2');
  ok('XSS name escaped', (await page.locator('#detail h2 img').count()) === 0);
  const link = (await page.textContent('#detail .link')).trim();
  ok('install link from server', link.startsWith(BASE + '/w/'), link);
  ok('no demo simulation panel', (await page.locator('.sim').count()) === 0);
  ok('send disabled until card exists', await page.locator('#one .send').isDisabled());
  const qrCount = await page.locator('.qr-box svg').count();
  ok('QR present', qrCount === 1);

  // the pass barcode must be the card code, not the install token
  const st = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  const p = st.patients[0], token = link.split('/').pop();
  ok('card code != install token', p.cardCode && p.cardCode !== token);
  ok('install token absent from pass barcode area', !(await page.innerHTML('.pass-code')).includes(token));

  // duplicate phone message comes locally
  await page.fill('input[name=name]', 'ثاني'); await page.fill('input[name=phone]', '01001234567');
  await page.click('.add-form button[type=submit]');
  ok('duplicate phone blocked', /مسجّل قبل كده/.test(await page.textContent('.add-form .err')));

  // check-in by card code via the console
  await page.fill('#checkin', p.cardCode); await page.press('#checkin', 'Enter');
  await page.waitForFunction(() => /اتسجّل حضور/.test(document.querySelector('#toast').textContent));
  let s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('check-in recorded on server', s2.patients[0].visits === 1 && s2.patients[0].stamps === 1);
  await page.fill('#checkin', token); await page.press('#checkin', 'Enter');
  await page.waitForFunction(() => /مش مسجّل/.test(document.querySelector('#toast').textContent));
  s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('install token is NOT accepted as card code (visits unchanged)', s2.patients[0].visits === 1);

  // second visit -> reward ready -> redeem
  await page.fill('#checkin', p.cardCode); await page.press('#checkin', 'Enter');
  await page.waitForTimeout(400);
  await page.click('.pitem');
  await page.waitForSelector('[data-act=redeem]:not([disabled])');
  await page.click('[data-act=redeem]');
  await page.waitForFunction(() => /اتصرفت/.test(document.querySelector('#toast').textContent));
  s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('redeem consumed stamps', s2.patients[0].redeemed === 1 && s2.patients[0].stamps === 0);

  // treatment-completion gift through the admin UI
  page.once('dialog', d => d.accept());
  await page.click('[data-act=gift-grant]');
  await page.waitForFunction(() => /اتسجّلت الهدية/.test(document.querySelector('#toast').textContent));
  s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('gift granted on server', s2.patients[0].completion === 'ready');
  ok('gift toast does not claim a notification', !/اتبعت/.test(await page.textContent('#toast')));
  ok('gift on card preview', (await page.textContent('.pass')).includes('هدية خاصة جاهزة'));
  page.once('dialog', d => d.accept());
  await page.click('[data-act=gift-redeem]');
  await page.waitForFunction(() => /اتصرفت الهدية/.test(document.querySelector('#toast').textContent));
  s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('gift redeemed on server', s2.patients[0].completion === 'redeemed' && s2.patients[0].completionsRedeemed === 1);

  // appointment
  await page.fill('#appt', '2030-01-15T10:30'); await page.dispatchEvent('#appt', 'change');
  await page.waitForFunction(() => /اتحفظ الموعد/.test(document.querySelector('#toast').textContent));
  s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('appointment saved', !!s2.patients[0].nextApptAt);

  // real Apple registration (as a phone would) -> card becomes active
  execSync(`curl -s -o ${SB}/c.pkpass ${link}/apple.pkpass`);
  const pj = JSON.parse(execSync(`unzip -p ${SB}/c.pkpass pass.json`).toString());
  const code = execSync(`curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Authorization: ApplePass ${pj.authenticationToken}' -H 'Content-Type: application/json' -d '{"pushToken":"${'ab'.repeat(32)}"}' ${BASE}/apple/v1/devices/dev1/registrations/${pj.passTypeIdentifier}/${pj.serialNumber}`).toString();
  ok('device registration 201', code === '201', code);

  // reload: session restores from sessionStorage
  await page.reload(); await page.waitForSelector('.add-form');
  await page.click('.pitem');
  await page.waitForSelector('#one .send');
  ok('install link closed after device registered', /اتقفل/.test(await page.textContent('.qr-box')) && (await page.locator('[data-act=reissue]').count()) >= 1);

  // honest sending: no network to Apple -> must NOT say "sent"
  await page.fill('#one textarea', 'أهلًا {الاسم}، موعدك غدًا.');
  ok('send enabled with text', !(await page.locator('#one .send').isDisabled()));
  page.once('dialog', d => d.accept());
  await page.click('#one .send');
  await page.waitForFunction(() => /اتبعت: \d/.test(document.querySelector('#toast').textContent), null, { timeout: 30000 });
  const t = await page.textContent('#toast');
  ok('result reports failure honestly (no network)', /اتبعت: 0/.test(t) && /فشل: 1/.test(t), t);
  ok('per-patient failure listed', /فشل/.test(await page.textContent('#one .results')));

  // reissue
  page.once('dialog', d => d.accept());
  await page.click('[data-act=reissue]');
  await page.waitForFunction(() => /رابط جديد/.test(document.querySelector('#toast').textContent));
  ok('re-issued link shown', (await page.textContent('#detail .link')).includes('/w/'));

  // settings
  await page.click('[data-tab=settings]');
  await page.waitForSelector('.status-list');
  const stTxt = await page.textContent('.status-list');
  ok('status checklist shows Google as missing', /Google/.test(stTxt) && (await page.locator('.status-list li:not(.ok)').count()) >= 1);
  ok('no import/export/wipe in server mode', (await page.locator('#imp, #wipe, #exp').count()) === 0);
  await page.fill('#p-gift', 'تلميع مجاني'); await page.click('#p-save');
  await page.waitForFunction(() => /اتحفظ برنامج/.test(document.querySelector('#toast').textContent));
  await page.evaluate(() => { document.querySelector('#toast').innerHTML = ''; });
  await page.fill('#p-at', '5'); await page.click('#p-save');
  await page.waitForFunction(() => /اتحفظ برنامج/.test(document.querySelector('#toast').textContent));
  s2 = await (await fetch(BASE + '/api/state', { headers: { 'X-Admin-Key': KEY } })).json();
  ok('program saved on server', s2.settings.program.rewardAt === 5);
  ok('gift text survives saving other fields', s2.settings.program.completionRewardText === 'تلميع مجاني');

  // activity
  await page.click('[data-tab=activity]'); await page.waitForSelector('.strip');
  ok('activity shows server events, no demo tag', (await page.locator('.tl li').count()) > 3 && (await page.locator('.tl .tag').count()) === 0);
  ok('failed notification logged', /فشل إرسال إشعار/.test(await page.textContent('.tl')));

  // behaviour view (server-computed)
  await page.click('[data-tab=activity]'); await page.waitForSelector('.fun');
  ok('funnel shown', /اتسجّل/.test(await page.textContent('.fun')));
  const segTotal = await page.$$eval('.seg b', bs => bs.reduce((a, b) => a + Number(b.textContent), 0));
  ok('every patient in exactly one segment', segTotal === 1, String(segTotal));
  const segWith = await page.$$eval('.seg', bs => (bs.find(b => b.querySelector('b').textContent.trim() === '1') || {}).dataset.seg);
  await page.click(`[data-seg=${segWith}]`);
  ok('segment list shows the patient', /سارة/.test(await page.textContent('#segPanel')));
  ok('honest caveat on messages', /مفيش أي طريقة نعرف بيها/.test(await page.textContent('body')));
  await page.click('[data-open]'); await page.waitForSelector('.bh');
  ok('patient detail shows behaviour summary', /زيارة/.test(await page.textContent('.bh')));

  // drifting patients (server mode): a patient registered with a visit long ago shows up; WhatsApp href is checked, never clicked
  execSync(`php -r '$p=new PDO("sqlite:${SB}/private/storage/t.sqlite"); $p->exec("UPDATE patients SET last_visit_at=" . (round(microtime(true)*1000) - 200*86400000) . ", next_appt_at=NULL"); $p->exec("UPDATE appointments SET at=" . (round(microtime(true)*1000) - 300*86400000));'`);
  await page.click('[data-tab=drift]'); await page.waitForSelector('.strip');
  await page.reload(); await page.waitForSelector('.tabs'); await page.click('[data-tab=drift]'); await page.waitForSelector('.drow');
  ok('drift list shows the patient (server-computed)', /سارة/.test(await page.textContent('#dlist')));
  const wa = await page.getAttribute('.drow [data-wa]', 'href');
  ok('WhatsApp link normalised to 20…', wa.startsWith('https://wa.me/201001234567?text='), wa);
  await page.click('.drow [data-dact=log]'); await page.click('.dlog [data-oc=no_answer]');
  await page.waitForFunction(() => /اتسجّل: اتصال/.test(document.querySelector('#toast').textContent));
  ok('contact logged on server', /ما ردش/.test(await page.textContent('.drow .last')));
  await page.click('.drow [data-dact=visit]');
  await page.waitForFunction(() => /اتسجّلت زيارة/.test(document.querySelector('#toast').textContent));
  ok('visit by id removes the patient from the list', (await page.locator('.drow').count()) === 0);
  ok('returned after contact counted', /رجع 1،/.test(await page.textContent('.panel:has(h3:text("نتيجة المتابعة"))')));

  // logout
  await page.click('[data-tab=settings]'); await page.click('#logout');
  ok('logout returns to login', await page.locator('.login').count() === 1);

  ok('zero external requests', external.length === 0, external.join(','));
  ok('zero console errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  console.log(`\n${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error('E2E CRASH', e); process.exit(2); });
