import { performance } from 'node:perf_hooks';

const address = new URL(process.argv[2] ?? 'http://127.0.0.1:8864');
if (!['127.0.0.1', 'localhost', '[::1]'].includes(address.hostname)) {
  throw new Error('Use an isolated local server for this performance test.');
}

for (const concurrency of [10, 50]) {
  const total = 100;
  const elapsed = [];
  let next = 0;
  let errors = 0;
  const start = performance.now();
  async function worker() {
    while (next < total) {
      next++;
      const requestStart = performance.now();
      try {
        const response = await fetch(address, { signal: AbortSignal.timeout(10000) });
        await response.arrayBuffer();
        if (response.status !== 200) errors++;
      } catch {
        errors++;
      } finally {
        elapsed.push(performance.now() - requestStart);
      }
    }
  }
  await Promise.all(Array.from({ length: concurrency }, worker));
  elapsed.sort((a, b) => a - b);
  const rounded = number => Math.round(number * 100) / 100;
  console.log(JSON.stringify({
    requests: total, concurrency, success: total - errors, errors,
    rps: rounded(total / ((performance.now() - start) / 1000)),
    mean_ms: rounded(elapsed.reduce((sum, value) => sum + value, 0) / total),
    p95_ms: rounded(elapsed[Math.ceil(total * 0.95) - 1]),
  }));
  if (errors) process.exitCode = 1;
}
