<?php
// Absolute path of the PRIVATE folder. It must be OUTSIDE the web root.
// 1) cPanel layout from the upload zip: /home/USER/public_html/wallet -> /home/USER/wallet-private
// 2) local testing: `private` next to `public`
// To force a path, replace everything below with e.g.: return '/home/YOURUSER/wallet-private';
if (is_dir(dirname(__DIR__, 2) . '/wallet-private')) return dirname(__DIR__, 2) . '/wallet-private';
return __DIR__ . '/../private';
