// Drifting-patients view (offline demo). Run: NODE_PATH=$(npm root -g) node src/test-drift.cjs
const { chromium } = require('playwright');
const assert = require('assert');
const NOW = Date.now(), D = 864e5;
const P = (i, name, o) => Object.assign({ id: 'p' + i, name, phone: '0100000000' + i, token: 'T'.repeat(22) + i + i, cardCode: 'C'.repeat(22) + i + i,
  createdAt: NOW - 300 * D, pass: 'none', platform: null, visits: 0, lastVisitAt: null, stamps: 0, redeemed: 0, appts: [], contacts: [], noContact: false }, o);
const v = (id, name, d) => ({ id: 'v' + id + d, ts: NOW - d * D, type: 'visit', patientId: id, patientName: name, text: '' });
const demo = { settings: { clinicName: 'عيادة الاختبار', baseUrl: 'https://x.example', program: { stampsPerVisit: 1, rewardAt: 10, rewardText: 'x', cooldownHours: 12, completionRewardText: 'y', overdueDays: 45, lostDays: 120 } },
  patients: [
    P(1, 'منتظم', { visits: 1, lastVisitAt: NOW - 3 * D }),
    P(2, 'منقطع قديم', { visits: 1, lastVisitAt: NOW - 200 * D, pass: 'removed', platform: 'ios', addedAt: NOW - 250 * D }),
    P(3, 'ما جاش', { createdAt: NOW - 90 * D }),
    P(4, 'متأخر بكارت', { visits: 1, lastVisitAt: NOW - 60 * D, pass: 'active', platform: 'ios', addedAt: NOW - 100 * D }),
    P(5, 'فاته موعد', { visits: 1, lastVisitAt: NOW - 20 * D, appts: [{ at: NOW - 10 * D, superseded: false }] })
  ],
  events: [v('p1', 'منتظم', 3), v('p2', 'منقطع قديم', 200), v('p4', 'متأخر بكارت', 60), v('p5', 'فاته موعد', 20)].sort((a, b) => a.ts - b.ts) };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1200, height: 900 } });
  const page = await ctx.newPage(); const errs = [], external = [];
  page.on('pageerror', e => errs.push(e.message)); page.on('console', m => m.type() === 'error' && errs.push(m.text()));
  page.on('request', r => { if (/^https?:/.test(r.url())) external.push(r.url()); });
  page.on('dialog', d => d.accept());
  await ctx.route(/^https?:/, r => r.abort());
  await ctx.addInitScript(s => { if (!localStorage.getItem('wallet-console.v1')) localStorage.setItem('wallet-console.v1', s); }, JSON.stringify(demo));
  await page.goto('file://' + require('path').resolve(__dirname, '..', 'index.html'));
  const S = () => page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')));
  const names = async () => page.$$eval('.drow .who b', bs => bs.map(x => x.textContent));
  await page.click('[data-tab=drift]');
  assert.deepStrictEqual(await names(), ['منقطع قديم', 'ما جاش', 'متأخر بكارت', 'فاته موعد'], 'list: removed card + never visited included, regular excluded, longest first');
  // WhatsApp link (not clicked: no external request)
  const href = await page.getAttribute('.drow:has-text("ما جاش") [data-wa]', 'href');
  assert.ok(href.startsWith('https://wa.me/201000000003?text='), href);
  const text = decodeURIComponent(href.split('text=')[1]);
  assert.ok(text.includes('ما') && text.includes('عيادة الاختبار') && !text.includes('علاج'), 'generic prefilled text');
  // log a contact
  await page.click('.drow:has-text("ما جاش") [data-dact=log]');
  await page.click('.dlog [data-oc=no_answer]');
  assert.ok((await page.textContent('.drow:has-text("ما جاش") .last')).includes('اتصال النهارده — ما ردش'), 'last contact shown');
  await page.check('#hideRecent');
  assert.ok(!(await names()).includes('ما جاش'), 'hide recently contacted');
  await page.uncheck('#hideRecent');
  // declined -> do-not-contact list, reversible
  await page.click('.drow:has-text("فاته موعد") [data-dact=log]');
  await page.click('.dlog input[value=whatsapp]');
  await page.click('.dlog [data-oc=declined]');
  assert.ok(!(await names()).includes('فاته موعد'), 'declined leaves the list');
  await page.click('[data-df=optout]');
  assert.deepStrictEqual(await names(), ['فاته موعد'], 'shown under do-not-contact');
  assert.strictEqual(await page.$('.drow [data-wa]'), null, 'no WhatsApp button for do-not-contact');
  await page.click('[data-dact=allow]');
  await page.click('[data-df=all]');
  assert.ok((await names()).includes('فاته موعد'), 'contact allowed again');
  // record a visit from the list -> leaves the list
  await page.click('.drow:has-text("متأخر بكارت") [data-dact=visit]');
  assert.ok(!(await names()).includes('متأخر بكارت'), 'visit removes the patient from the list');
  // bulk Wallet message logs a win-back contact for card holders only
  let st = await S(); st.patients.find(p => p.name === 'منقطع قديم').pass = 'active';
  await page.evaluate(s => localStorage.setItem('wallet-console.v1', s), JSON.stringify(st)); await page.reload(); await page.click('[data-tab=drift]');
  assert.ok((await page.textContent('#driftBulk')).includes('بتوصل بس للي عليهم كارت: 1 من 3'), 'bulk count');
  await page.fill('#driftComposer textarea', 'أهلًا {الاسم}، وحشتنا.'); await page.click('#driftComposer .send');
  st = await S();
  assert.deepStrictEqual(st.patients.find(p => p.name === 'منقطع قديم').contacts.map(c => c.channel), ['wallet'], 'wallet message logged as a contact');
  assert.ok((await page.textContent('.panel:has(h3:text("نتيجة المتابعة"))')).includes('فترات غياب اتابعناها: 3'), 'episodes counted: ' + await page.textContent('.panel:has(h3:text("نتيجة المتابعة"))'));
  // the patient page also records a visit without the card
  await page.click('.drow:has-text("ما جاش") [data-open]');
  await page.click('[data-act=visit]');
  assert.strictEqual((await S()).patients.find(p => p.name === 'ما جاش').visits, 1, 'record visit from patient page');
  await page.click('[data-tab=drift]');
  assert.ok((await page.textContent('.panel:has(h3:text("نتيجة المتابعة"))')).includes('رجع 1،'), 'returned after contact counted (only the contacted one)');
  await page.screenshot({ path: 'drift.png', fullPage: true });
  assert.deepStrictEqual(external, [], 'no external requests');
  assert.deepStrictEqual(errs, [], 'no console errors');
  console.log('DRIFT OK'); await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
