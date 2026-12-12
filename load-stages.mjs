import { performance } from 'node:perf_hooks';
import { setTimeout as sleep } from 'node:timers/promises';

const target = new URL(process.argv[2] ?? 'http://127.0.0.1:8864/');
if (target.protocol !== 'http:' || target.hostname !== '127.0.0.1' || target.pathname !== '/') {
  throw new Error('Use the isolated local home page at http://127.0.0.1.');
}

const stages = [
  { stage: 'warmup', seconds: 30, from: 0, to: 10 },
  { stage: 'increase', seconds: 60, from: 10, to: 50 },
  { stage: 'rampdown', seconds: 30, from: 50, to: 0 },
];

async function request() {
  const start = performance.now();
  try {
    const response = await fetch(target, { signal: AbortSignal.timeout(3000) });
    await response.arrayBuffer();
    return { ms: performance.now() - start, ok: response.status === 200 };
  } catch {
    return { ms: performance.now() - start, ok: false };
  }
}

function summarize(results, seconds) {
  const times = results.map(result => result.ms).sort((a, b) => a - b);
  const errors = results.filter(result => !result.ok).length;
  const round = number => Math.round(number * 100) / 100;
  return {
    requests: results.length,
    success: results.length - errors,
    errors,
    error_rate: errors / results.length,
    rps: round(results.length / seconds),
    mean_ms: round(times.reduce((sum, ms) => sum + ms, 0) / times.length),
    p95_ms: round(times[Math.ceil(times.length * 0.95) - 1]),
    under_1s: times.filter(ms => ms < 1000).length,
  };
}

const all = [];
for (const stage of stages) {
  const results = [];
  const pending = [];
  const start = performance.now();
  for (let second = 0; second < stage.seconds; second++) {
    await sleep(Math.max(0, start + second * 1000 - performance.now()));
    const users = Math.round(stage.from + (stage.to - stage.from) * (second + 1) / stage.seconds);
    for (let user = 0; user < users; user++) {
      pending.push(request().then(result => results.push(result)));
    }
  }
  await sleep(Math.max(0, start + stage.seconds * 1000 - performance.now()));
  await Promise.all(pending);
  all.push(...results);
  console.log(JSON.stringify({ ...stage, ...summarize(results, stage.seconds) }));
}
const totals = summarize(all, stages.reduce((seconds, stage) => seconds + stage.seconds, 0));
const passed = totals.p95_ms < 500 && totals.error_rate < 0.01;
console.log(JSON.stringify({ stage: 'total', ...totals, passed }));
if (!passed) process.exitCode = 1;
