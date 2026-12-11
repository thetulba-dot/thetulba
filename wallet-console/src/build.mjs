// Build: node src/build.mjs  → writes ../index.html (single offline file, QR library inlined)
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
const here = path.dirname(fileURLToPath(import.meta.url));
const t = fs.readFileSync(path.join(here, 'template.html'), 'utf8');
const lib = fs.readFileSync(path.join(here, 'qr.min.js'), 'utf8').replace(/\s*;?\s*$/, '');
const header = '/* QR Code Generator for JavaScript — Copyright (c) 2009 Kazuhiko Arase — MIT license (http://www.opensource.org/licenses/mit-license.php). QR Code is a registered trademark of DENSO WAVE INCORPORATED. */\n';
const out = t.replace('/*QRLIB*/', () => header + lib);
fs.writeFileSync(path.join(here, '..', 'index.html'), out);
// the PHP server serves the same file at /admin (it injects window.WALLET_API at <!--WALLET_BOOT-->)
const adminDir = path.join(here, '..', '..', 'wallet-server', 'private');
if (fs.existsSync(adminDir)) fs.writeFileSync(path.join(adminDir, 'admin.html'), out);
console.log('built', out.length, 'bytes');
