const { chromium } = require('playwright');
const { execSync } = require('child_process');
const fs = require('fs');
const { BASE, SB, CERTS } = process.env, KEY = 'test-admin-key-0123456789-abcdefghij';
let pass = 0, fail = 0;
const ok = (n, c, extra) => { c ? pass++ : fail++; console.log((c ? '  ok   ' : '  FAIL ') + n + (c ? '' : ' :: ' + extra)); };
(async () => {
  const code = execSync(`curl -s -o /dev/null -w '%{http_code}' -X POST ${BASE}/api/apple/csr`).toString();
  ok('csr endpoint needs the admin key', code === '401', code);
  const browser = await chromium.launch(); const ctx = await browser.newContext({ acceptDownloads: true });
  const page = await ctx.newPage(); const bodies = [], errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push(m.text()); });
  page.on('response', async r => { if (r.url().includes('/api/')) { try { bodies.push(await r.text()); } catch (e) { /* ignore */ } } });
  await page.goto(BASE + '/admin');
  await page.fill('.login input', KEY); await page.click('.login button'); await page.waitForSelector('.add-form');
  await page.click('[data-tab=settings]'); await page.waitForSelector('#a-csr');
  ok('Apple not ready before the certificate', /Apple Wallet جاهز<\/b> — ناقص/.test(await page.innerHTML('.status-list')));
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#a-csr')]);
  const csrPath = SB + '/req.csr'; await dl.saveAs(csrPath);
  const csr = fs.readFileSync(csrPath, 'utf8');
  ok('request file downloads under the admin CSP', /BEGIN CERTIFICATE REQUEST/.test(csr) && dl.suggestedFilename().endsWith('.certSigningRequest'));
  // "Apple" signs it
  execSync(`openssl x509 -req -in ${csrPath} -CA ${CERTS}/wwdr.pem -CAkey ${CERTS}/wwdr.key -CAcreateserial -CAserial ${SB}/ser -out ${SB}/pass.pem -days 30 2>/dev/null && openssl x509 -in ${SB}/pass.pem -outform der -out ${SB}/pass.cer`);
  // wrong file first: an unrelated cert
  await page.setInputFiles('#a-pass', `${CERTS}/pass.pem`);
  await page.waitForSelector('#a-err:not([hidden])');
  ok('cert for another key rejected with a clear message', /مش معمولة بطلب الشهادة/.test(await page.textContent('#a-err')));
  await page.setInputFiles('#a-pass', `${SB}/pass.cer`);
  await page.waitForFunction(() => /اترفعت شهادة الـ Pass/.test(document.querySelector('#toast').textContent));
  await page.waitForSelector('#a-wwdr');
  await page.setInputFiles('#a-wwdr', `${CERTS}/wwdr.pem`);
  await page.waitForFunction(() => /اترفعت شهادة WWDR/.test(document.querySelector('#toast').textContent));
  await page.waitForSelector('#applePanel .status-list');
  ok('all three steps green', (await page.locator('#applePanel .status-list li.ok').count()) === 3);
  ok('Apple Wallet ready in the status list', /Apple Wallet جاهز<\/b> — تمام/.test(await page.innerHTML('.settings .status-list')));
  ok('key file stays on the server, 0600', (fs.statSync(SB + '/private/certs/pass-key.pem').mode & 0o777) === 0o600);
  ok('no response ever contained the private key', bodies.length > 3 && !bodies.some(b => b.includes('PRIVATE KEY')));
  // a real pkpass can now be built from an install link
  const st = JSON.parse(execSync(`curl -s -H 'X-Admin-Key: ${KEY}' -H 'Content-Type: application/json' -d '{"name":"تجربة شهادة","phone":"01001112222"}' ${BASE}/api/patients`).toString());
  const c = execSync(`curl -s -o ${SB}/c.pkpass -w '%{http_code}' ${st.patient.installUrl}/apple.pkpass`).toString();
  ok('pkpass builds with the server-made key', c === '200' && fs.statSync(SB + '/c.pkpass').size > 1000, c);
  ok('zero console errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  console.log(`\n${pass} passed, ${fail} failed`); process.exit(fail ? 1 : 0);
})().catch(e => { console.error('E2E CRASH', e); process.exit(2); });
