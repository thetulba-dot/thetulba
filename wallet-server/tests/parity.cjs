// Same fixture -> same behaviour numbers in the PHP server and in the console's demo computation.
// Run: NODE_PATH=... node tests/parity.cjs
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path'), fs = require('fs');
const here = __dirname, fx = JSON.parse(fs.readFileSync(path.join(here, 'parity-fixture.json'), 'utf8'));
const NOW = Date.now(), D = 864e5;
const php = JSON.parse(execFileSync('php', [path.join(here, 'parity.php'), path.join(here, 'parity-fixture.json'), String(NOW)]).toString());
// demo db built from the same fixture
const ev = [], patients = fx.patients.map((f, i) => {
  const id = 'p' + i, vs = (f.visits || []).map(d => Math.round(NOW - d * D));
  vs.forEach(v => ev.push({ id: 'e' + ev.length, ts: v, type: 'visit', patientId: id, patientName: f.name, text: '' }));
  if (f.linkOpened) ev.push({ id: 'e' + ev.length, ts: NOW - 99 * D, type: 'link_opened', patientId: id, patientName: f.name, text: '' });
  (f.notifs || []).forEach(d => ev.push({ id: 'e' + ev.length, ts: Math.round(NOW - d * D), type: 'notification', patientId: id, patientName: f.name, text: '' }));
  if (f.removed !== undefined) ev.push({ id: 'e' + ev.length, ts: Math.round(NOW - f.removed * D), type: 'pass_removed', patientId: id, patientName: f.name, text: '' });
  return { id, name: f.name, phone: '0100' + String(i + 1).padStart(7, '0'), token: 'T'.repeat(20) + String(i).padStart(4, '0'), cardCode: 'C'.repeat(20) + String(i).padStart(4, '0'),
    createdAt: Math.round(NOW - f.created * D), pass: f.pass || 'none', platform: f.platform || null, addedAt: f.pass ? Math.round(NOW - f.created * D) : null,
    visits: vs.length, lastVisitAt: vs.length ? Math.max(...vs) : null, stamps: 0, redeemed: 0, noContact: !!f.noContact,
    appts: (f.appts || []).map(a => ({ at: Math.round(NOW + a.at * D), superseded: a.superseded })),
    contacts: (f.contacts || []).map(c => ({ ts: Math.round(NOW - c.ago * D), channel: c.channel, outcome: c.outcome })) };
});
const demo = { settings: { clinicName: 'x', baseUrl: 'https://x.example', program: fx.program }, patients, events: ev.sort((a, b) => a.ts - b.ts) };
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ timezoneId: 'Africa/Cairo' });
  await ctx.route(/^https?:/, r => r.abort());
  await ctx.addInitScript(s => localStorage.setItem('wallet-console.v1', s), JSON.stringify(demo));
  const page = await ctx.newPage();
  await page.goto('file://' + path.resolve(here, '..', '..', 'wallet-console', 'index.html'));
  const js = await page.evaluate(n => window.__walletBehavior(n), NOW);
  await b.close();
  const byName = {}; patients.forEach(p => { byName[p.name] = js.patients[p.id]; }); js.patients = byName;
  let fail = 0;
  const cmp = (label, a, c) => { const ok = JSON.stringify(a) === JSON.stringify(c); if (!ok) fail++; console.log((ok ? '  ok   ' : '  FAIL ') + label + (ok ? '' : '\n     php: ' + JSON.stringify(a) + '\n     js : ' + JSON.stringify(c))); };
  for (const k of ['thresholds', 'funnel', 'segments', 'notify', 'appointments', 'drift']) cmp(k, php[k], js[k]);
  const keys = ['segment', 'drift', 'daysSinceAnchor', 'dueSoon', 'neverVisited', 'contactsSinceLastVisit', 'noContact', 'daysSinceVisit', 'linkOpened', 'pastAppts', 'missedAppts', 'lastApptMissed'];
  for (const name of Object.keys(php.patients)) {
    const pick = o => keys.map(k => o[k]);
    cmp('patient ' + name, pick(php.patients[name]), pick(js.patients[name]));
  }
  // sanity: the fixture actually exercises every bucket
  cmp('fixture covers drift reasons', [php.drift.missed > 0, php.drift.overdue > 0, php.drift.lost > 0, php.drift.dueSoon > 0, php.drift.noContact > 0], [true, true, true, true, true]);
  console.log(fail ? `\n${fail} mismatches` : '\nPARITY OK');
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
