import assert from 'node:assert/strict';
import { randomBytes, randomInt } from 'node:crypto';

const origin = new URL(process.argv[2] ?? 'http://127.0.0.1:8864').origin;
const readOnly = process.argv.includes('--read-only');
let passed = 0;
const test = async (label, run) => {
  try {
    await run();
    passed++;
    console.log('PASS:', label);
  } catch (error) {
    console.error('FAIL:', label, error.message);
    process.exitCode = 1;
  }
};

const request = (path, options = {}) => fetch(new URL(path, origin), {
  signal: AbortSignal.timeout(20000), redirect: 'error', ...options,
});
const pages = [
  '/', '/index.html', '/about.html', '/admin.html', '/cart.html', '/catalog.html',
  '/contacts.html', '/login.html', '/privacy.html', '/product.html?model=city-one',
  '/profile.html', '/register.html', '/terms.html',
];
let cookie = '';
let csrf = '';
async function api(path, { method = 'GET', body, expected = 200, withCsrf = true } = {}) {
  const headers = { Accept: 'application/json' };
  if (cookie) headers.Cookie = cookie;
  if (method !== 'GET') {
    headers.Origin = origin;
    headers['Content-Type'] = 'application/json';
    if (withCsrf) headers['X-CSRF-Token'] = csrf;
  }
  const response = await request(path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
  assert.equal(response.status, expected);
  assert.match(response.headers.get('content-type'), /application\/json/);
  const setCookie = response.headers.getSetCookie().at(-1);
  if (setCookie) cookie = setCookie.split(';')[0];
  const result = await response.json();
  if (result.csrf) csrf = result.csrf;
  return { result, response };
}

for (const page of pages) {
  await test('page ' + page, async () => {
    const response = await request(page);
    assert.equal(response.status, 200);
    assert.match(response.headers.get('content-type'), /text\/html/);
    const html = await response.text();
    assert.match(html, /Fateh/i);
    const markup = page.startsWith('/product.html')
      ? /<section\s+data-product>/i
      : /<h1(?:\s|>)/i;
    assert.ok(markup.test(html), 'Expected page content is present');
  });
}
for (const asset of ['/assets/style.css', '/assets/lab3.css', '/assets/lab3.js', '/assets/hero.webp', '/favicon.ico']) {
  await test('resource ' + asset, async () => {
    const response = await request(asset);
    assert.equal(response.status, 200);
    assert.ok((await response.arrayBuffer()).byteLength > 100);
  });
}
await test('database health', async () => assert.equal((await api('/api/health')).result.database, 'connected'));
await test('HTML security headers and secure session on HTTPS', async () => {
  const response = await request('/');
  assert.equal(response.headers.get('x-content-type-options'), 'nosniff');
  assert.equal(response.headers.get('x-frame-options'), 'DENY');
  assert.match(response.headers.get('content-security-policy'), /frame-ancestors 'none'/);
  const session = await api('/api/session');
  const options = session.response.headers.getSetCookie().join(';');
  assert.match(options, /HttpOnly/i);
  assert.match(options, /SameSite=Lax/i);
  if (origin.startsWith('https:')) {
    assert.match(options, /;\s*Secure\b/i);
    assert.match(response.headers.get('strict-transport-security'), /max-age=/);
  }
});
await test('empty session cannot access profile or administration', async () => {
  await api('/api/profile', {expected: 401});
  await api('/api/admin/products', {expected: 401});
});
await test('catalog, category search and product details', async () => {
  const full = (await api('/api/search')).result.products;
  assert.ok(full.length >= 9);
  const subset = (await api('/api/search?q=volt&category=electric')).result.products;
  assert.equal(subset.length, 3);
  assert.ok(subset.every(p => p.category_alias === 'electric'));
  assert.equal((await api('/api/product?alias=city-one')).result.product.alias, 'city-one');
});

if (!readOnly) {
  const sample = randomBytes(6).toString('hex');
  const password = randomBytes(18).toString('hex');
  const identity = {
    first_name: 'Lab', last_name: 'Test',
    email: 'lab4-' + sample + '@example.test',
    phone: '+700' + randomInt(10000000, 100000000),
    password, password_confirm: password,
    privacy: 'on', terms: 'on',
  };
  await test('invalid form is rejected', async () => {
    await api('/api/register', {method: 'POST', body: {...identity, phone: '+700'}, expected: 422});
  });
  await test('state change requires CSRF protection', async () => {
    await api('/api/register', {method: 'POST', body: identity, expected: 403, withCsrf: false});
  });
  await test('registration and unique account', async () => {
    await api('/api/register', {method: 'POST', body: identity, expected: 201});
    await api('/api/register', {method: 'POST', body: identity, expected: 409});
  });
  await test('incorrect password rejected', async () => {
    await api('/api/login', {method: 'POST', body: {login: identity.email, password: 'IncorrectPassword'}, expected: 401});
  });
  await test('login, protected profile and admin role', async () => {
    const login = await api('/api/login', {method: 'POST', body: {login: identity.email, password}});
    assert.equal(login.result.user.role, 'user');
    assert.equal((await api('/api/profile')).result.user.email, identity.email);
    await api('/api/admin/products', {expected: 403});
  });
  await test('feedback saved to the user account', async () => {
    await api('/api/feedback', {method: 'POST', body: {subject: 'Lab 4 test', message: 'A fictional lab feedback test.', rating: 5, privacy: 'on', terms: 'on'}, expected: 201});
    assert.equal((await api('/api/feedback')).result.feedback[0].status, 'new');
  });
  await test('cart and simulated order', async () => {
    await api('/api/cart/item', {method: 'PUT', body: {product_id: 1, quantity: 2}});
    assert.equal(Number((await api('/api/cart')).result.items[0].quantity), 2);
    await api('/api/orders', {method: 'POST', body: {}, expected: 201});
    assert.equal(Number((await api('/api/orders')).result.orders[0].items[0].quantity), 2);
    assert.deepEqual((await api('/api/cart')).result.items, []);
  });
  await test('logout invalidates authenticated access', async () => {
    await api('/api/logout', {method: 'POST', body: {}});
    await api('/api/profile', {expected: 401});
  });
}
console.log(passed + ' checks passed');
