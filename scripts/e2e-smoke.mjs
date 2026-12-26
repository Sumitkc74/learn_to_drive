// End-to-end smoke checks against a running instance (no dependencies).
// Usage: node scripts/e2e-smoke.mjs [base-url]
const base = (process.argv[2] || 'https://learn-to-drive.sumitkc74.com.np').replace(/\/$/, '');
const checks = [
  ['/healthz', '"status":"ok"'],
  ['/', 'Learn to drive well'],
  ['/learn/schools', 'Find your driving school'],
  ['/learn/driving-lessons?view=calendar', 'Agenda'],
  ['/learn/practice', 'mock exam'],
  ['/learn/library', 'Library'],
  ['/learn/library-search?q=stop', 'Search resources'],
  ['/learn/premium', 'Premium'],
  ['/learn/offline', 'offline study pack'],
  ['/learn/demo', 'Open demo student'],
  ['/manifest.webmanifest', 'Learn to Drive'],
];
let failed = 0;
for (const [path, needle] of checks) {
  const res = await fetch(base + path);
  const body = await res.text();
  const ok = res.status === 200 && body.includes(needle);
  console.log(`${ok ? 'PASS' : 'FAIL'} ${path} (${res.status})`);
  if (!ok) failed++;
}
process.exit(failed ? 1 : 0);
