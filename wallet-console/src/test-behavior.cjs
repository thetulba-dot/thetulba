// Behaviour view test (offline demo). Run: NODE_PATH=$(npm root -g) node src/test-behavior.cjs
const { chromium } = require('playwright');
const assert = require('assert');
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1200, height: 900 } });
  const page = await ctx.newPage(); const errs = [];
  page.on('pageerror', e => errs.push(e.message)); page.on('console', m => m.type() === 'error' && errs.push(m.text()));
  page.on('dialog', d => d.accept());
  await ctx.route(/^https?:/, r => r.abort());
  await page.goto('file://' + require('path').resolve(__dirname, '..', 'index.html'));
  const add = async (n, ph) => { await page.click('[data-tab=patients]'); await page.fill('input[name=name]', n); await page.fill('input[name=phone]', ph); await page.click('.add-form button[type=submit]'); };
  // A: opens link, adds card, visits twice (cooldown irrelevant: visits always count)
  await add('أحمد منتظم', '+201000000001');
  await page.click('[data-act=sim-open]'); await page.click('[data-act=sim-ios]'); await page.click('[data-act=sim-visit]'); await page.click('[data-act=sim-visit]');
  assert.ok((await page.textContent('.bh')).includes('منتظم'), 'detail shows segment');
  assert.ok((await page.textContent('.bh')).includes('فتح رابط الكارت: آه'), 'detail shows link opened');
  // B: never visits
  await add('بسمة جديدة', '+201000000002');
  // C: visited, then an appointment yesterday with no scan => overdue
  await add('كريم متأخر', '+201000000003');
  await page.click('[data-act=sim-visit]');
  // move that visit 3 days back, so the appointment below (yesterday) is really missed
  await page.evaluate(() => { const k = 'wallet-console.v1', d = JSON.parse(localStorage.getItem(k)); const p = d.patients.find(x => x.name === 'كريم متأخر'); const t = Date.now() - 3 * 864e5;
    p.lastVisitAt = t; p.lastStampAt = t; d.events.forEach(e => { if (e.patientId === p.id && e.type === 'visit') e.ts = t; }); localStorage.setItem(k, JSON.stringify(d)); });
  await page.reload(); await page.click('.pitem:has-text("كريم")');
  const y = new Date(Date.now() - 864e5); y.setHours(11, 0, 0, 0);
  const iso = new Date(y - y.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
  await page.fill('#appt', iso); await page.dispatchEvent('#appt', 'change');
  assert.ok((await page.textContent('.bh')).includes('متأخر'), 'missed appointment => overdue');
  assert.ok((await page.textContent('.bh')).includes('منها 1 من غير حضور متسجّل'), 'missed appt counted: ' + await page.textContent('.bh'));
  // rescheduling a future appointment does not create a miss
  await add('دينا موعد', '+201000000004'); await page.click('[data-act=sim-visit]');
  const t1 = new Date(Date.now() + 3 * 864e5), t2 = new Date(Date.now() + 6 * 864e5);
  const loc = d => new Date(d - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
  await page.fill('#appt', loc(t1)); await page.dispatchEvent('#appt', 'change');
  await page.fill('#appt', loc(t2)); await page.dispatchEvent('#appt', 'change');
  const st = await page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')));
  const d = st.patients.find(p => p.name === 'دينا موعد');
  assert.deepStrictEqual(d.appts.map(a => a.superseded), [true, false], 'reschedule supersedes');
  // behaviour tab
  await page.click('[data-tab=activity]');
  const fun = await page.textContent('.fun');
  assert.ok(/اتسجّل\s*4/.test(fun.replace(/\s+/g, ' ')) || fun.includes('4'), 'funnel registered');
  const segTxt = async k => (await page.textContent(`[data-seg=${k}] b`)).trim();
  assert.deepStrictEqual([await segTxt('new'), await segTxt('regular'), await segTxt('overdue'), await segTxt('lost'), await segTxt('removed')], ['1', '2', '1', '0', '0'], 'segment counts');
  await page.click('[data-seg=overdue]');
  assert.ok((await page.textContent('#segPanel')).includes('كريم متأخر'), 'segment list');
  assert.ok((await page.textContent('#segPanel')).includes('بتوصل بس للي عليهم كارت: 0 من 1'), 'segment composer counts card holders');
  await page.click('[data-seg=regular]');
  assert.ok((await page.textContent('#segPanel')).includes('أحمد منتظم'), 'switch segment');
  // message to the segment (demo) is recorded and counted
  await page.fill('#segComposer textarea', 'أهلًا {الاسم}');
  await page.click('#segComposer .send');
  assert.ok((await page.textContent('.panel:has(h3:text("الرسايل"))')).includes('1 رسالة اتبعتت'), 'messages counted');
  assert.ok((await page.textContent('body')).includes('مفيش أي طريقة نعرف بيها إن المريض فتح الكارت'), 'honest caveat shown');
  // removal moves to the removed segment
  await page.click('[data-open]:has-text("أحمد")');
  await page.click('[data-act=sim-remove]');
  await page.click('[data-tab=activity]');
  assert.strictEqual(await segTxt('removed'), '1', 'removed segment');
  // thresholds editable
  await page.click('[data-tab=settings]'); await page.fill('#p-over', '60'); await page.fill('#p-lost', '30'); await page.click('#p-save');
  const pr = (await page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')))).settings.program;
  assert.deepStrictEqual([pr.overdueDays, pr.lostDays], [60, 120], 'lost forced above overdue');
  await page.click('[data-tab=activity]');
  await page.screenshot({ path: 'behavior.png', fullPage: true });
  assert.deepStrictEqual(errs, [], 'no console errors');
  console.log('BEHAVIOR OK'); await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
