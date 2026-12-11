// Loyalty rules test (offline). Needs playwright. Run: NODE_PATH=$(npm root -g) node src/test-loyalty.cjs
const { chromium } = require('playwright');
const assert = require('assert');
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1200, height: 900 } });
  const page = await ctx.newPage(); const errs = [];
  page.on('pageerror', e => errs.push(e.message)); page.on('console', m => m.type() === 'error' && errs.push(m.text()));
  await ctx.route(/^https?:/, r => r.abort());
  await page.goto('file://' + require('path').resolve(__dirname, '..', 'index.html'));
  const S = () => page.evaluate(() => JSON.parse(localStorage.getItem('wallet-console.v1')));
  await page.fill('input[name=name]', 'سارة علي'); await page.fill('input[name=phone]', '+201111111111');
  await page.click('.add-form button[type=submit]');
  await page.click('[data-act=sim-ios]');
  // default cooldown 12h: 2nd scan same day = visit but no stamp
  await page.click('[data-act=sim-visit]'); await page.click('[data-act=sim-visit]');
  let p = (await S()).patients[0];
  assert.deepStrictEqual([p.visits, p.stamps], [2, 1], 'cooldown: 2 visits, 1 stamp'); 
  assert.ok(await page.$eval('[data-act=redeem]', x => x.disabled), 'redeem disabled before target');
  // change program: 2 stamps for reward, no cooldown
  await page.click('[data-tab=settings]');
  await page.fill('#p-at', '2'); await page.fill('#p-cool', '0'); await page.fill('#p-text', 'تبييض مجاني'); await page.click('#p-save');
  await page.click('[data-tab=patients]'); await page.click('.pitem');
  await page.click('[data-act=sim-visit]');
  p = (await S()).patients[0];
  assert.strictEqual(p.stamps, 2, 'stamps after cooldown 0');
  assert.ok(!(await page.$eval('[data-act=redeem]', x => x.disabled)), 'redeem enabled at target');
  assert.ok((await page.textContent('.pass')).includes('المكافأة جاهزة: تبييض مجاني'));
  await page.click('[data-act=redeem]');
  p = (await S()).patients[0];
  assert.deepStrictEqual([p.stamps, p.redeemed], [0, 1], 'redeem resets stamps, counts');
  // next appointment
  await page.fill('#appt', '2027-01-05T10:30'); await page.dispatchEvent('#appt', 'change');
  assert.ok((await page.textContent('.pass')).includes('موعدك القادم'));
  // activity shows redemption
  await page.click('[data-tab=activity]');
  assert.ok((await page.textContent('.strip')).includes('مكافأة مصروفة'));
  assert.ok((await page.textContent('.tl')).includes('صرف مكافأة'));
  // reload keeps program
  await page.reload(); await page.click('[data-tab=settings]');
  assert.strictEqual(await page.inputValue('#p-at'), '2');
  await page.click('[data-tab=patients]'); await page.click('.pitem');
  await page.screenshot({ path: 'loyalty-detail.png', fullPage: false });
  assert.deepStrictEqual(errs, [], 'no console errors');
  console.log('LOYALTY OK'); await b.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
