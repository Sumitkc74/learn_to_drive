// Lightweight load check (no dependencies): N concurrent GETs, reports
// latency percentiles and error rate. Keep N modest on free hosting.
// Usage: node scripts/load-test.mjs [base-url] [requests] [concurrency]
const base = (process.argv[2] || 'https://learn-to-drive.sumitkc74.com.np').replace(/\/$/, '');
const total = Number(process.argv[3] || 50);
const concurrency = Number(process.argv[4] || 5);
const paths = ['/', '/learn/schools', '/learn/driving-lessons', '/learn/library'];
const times = [];
let errors = 0, next = 0;
async function worker() {
  while (next < total) {
    const path = paths[next++ % paths.length];
    const start = performance.now();
    try {
      const res = await fetch(base + path);
      await res.text();
      if (res.status >= 500) errors++;
    } catch { errors++; }
    times.push(performance.now() - start);
  }
}
await Promise.all(Array.from({ length: concurrency }, worker));
times.sort((a, b) => a - b);
const pct = p => Math.round(times[Math.min(times.length - 1, Math.floor(p * times.length))]);
console.log(`requests=${total} concurrency=${concurrency} errors=${errors} p50=${pct(0.5)}ms p95=${pct(0.95)}ms max=${Math.round(times.at(-1))}ms`);
process.exit(errors ? 1 : 0);
