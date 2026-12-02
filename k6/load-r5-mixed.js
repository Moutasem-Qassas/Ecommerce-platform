import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter } from 'k6/metrics';

const BASE = __ENV.BASE_URL || 'http://web/api/v1';
const LABEL = __ENV.LABEL || 'mixed';
const RATE = Number(__ENV.RATE || 50);
const DURATION = __ENV.DURATION || '10s';
const SHOPPERS = Number(__ENV.SHOPPERS || 10);
const VUS = Number(__ENV.VUS || 30);
const INSTANCES = (__ENV.INSTANCES || '').split(',').filter(Boolean).map((pair) => pair.split('='));
const NAME_BY_IP = Object.fromEntries(INSTANCES.map(([name, ip]) => [ip, name]));

const MIX = [
  ['products_page', 0.6],
  ['product_details', 0.8],
  ['my_orders', 0.95],
  ['place_order', 1.0],
];
const ENDPOINTS = MIX.map(([name]) => name);

const servedBy = new Counter('served_by');
const retried = new Counter('retried_on_another_instance');

const thresholds = {
  'http_req_failed{scenario:shoppers}': ['rate<0.01'],
  retried_on_another_instance: ['count>=0'],
};
for (const [name] of INSTANCES) {
  thresholds[`served_by{instance:${name}}`] = ['count>=0'];
}
for (const name of ENDPOINTS) {
  thresholds[`http_reqs{name:${name}}`] = ['count>=0'];
  thresholds[`http_req_failed{name:${name}}`] = ['rate>=0'];
  thresholds[`http_req_duration{name:${name}}`] = ['max>=0'];
}

export const options = {
  scenarios: {
    shoppers: {
      executor: 'constant-arrival-rate',
      rate: RATE,
      timeUnit: '1s',
      duration: DURATION,
      preAllocatedVUs: VUS,
      maxVUs: VUS,
    },
  },
  summaryTrendStats: ['avg', 'med', 'p(95)', 'max'],
  thresholds,
};

const json = { 'Content-Type': 'application/json', Accept: 'application/json' };
const rand = (min, max) => Math.floor(Math.random() * (max - min + 1)) + min;

function retrying(send) {
  let res = send();
  for (let attempt = 1; attempt < 4 && res.status >= 500; attempt++) {
    sleep(1);
    res = send();
  }
  return res;
}

function login(email) {
  const res = retrying(() => http.post(`${BASE}/auth/login`, JSON.stringify({ email, password: 'secret123' }), { headers: json, tags: { name: 'setup' } }));
  if (res.status !== 200) {
    throw new Error(`login failed for ${email}: HTTP ${res.status}`);
  }
  return res.json('access_token');
}

export function setup() {
  const probe = http.get(`${BASE}/ping`, { tags: { name: 'setup' } });
  if (probe.status === 429) {
    throw new Error('API rate limit is active (HTTP 429). Set API_RATE_LIMIT=1000000 in app/.env and recreate the app containers.');
  }

  const admin = login('admin@test.com');
  const product = http.post(
    `${BASE}/products`,
    JSON.stringify({ name: `R5 Load Mug ${Date.now()}`, price: '5.00', category: 'load', stock: 1000000 }),
    { headers: { ...json, Authorization: `Bearer ${admin}` }, tags: { name: 'setup' } },
  );
  if (product.status !== 201) {
    throw new Error(`could not create the load product: HTTP ${product.status}`);
  }
  const productId = product.json('product.id');

  const page = http.get(`${BASE}/products?page=1`, { headers: json, tags: { name: 'setup' } });
  const ids = (page.json('data.#.id') || []).filter(Boolean);
  ids.push(productId);

  const tokens = [];
  for (let i = 1; i <= SHOPPERS; i++) {
    const email = `r5-shopper-${i}@test.local`;
    retrying(() => http.post(`${BASE}/auth/register`, JSON.stringify({ name: `R5 Shopper ${i}`, email, password: 'secret123' }), {
      headers: json,
      tags: { name: 'setup' },
      responseCallback: http.expectedStatuses(201, 422),
    }));
    tokens.push(login(email));
  }

  return { productId, ids, tokens };
}

export default function (data) {
  const roll = Math.random();
  const name = MIX.find(([, upTo]) => roll < upTo)[0];
  const auth = { ...json, Authorization: `Bearer ${data.tokens[rand(0, data.tokens.length - 1)]}` };
  let res;

  if (name === 'products_page') {
    res = http.get(`${BASE}/products?page=${rand(1, 20)}`, { headers: json, tags: { name } });
  } else if (name === 'product_details') {
    res = http.get(`${BASE}/products/${data.ids[rand(0, data.ids.length - 1)]}`, { headers: json, tags: { name } });
  } else if (name === 'my_orders') {
    res = http.get(`${BASE}/orders`, { headers: auth, tags: { name } });
  } else {
    const body = JSON.stringify({ items: [{ product_id: data.productId, quantity: 1 }] });
    res = http.post(`${BASE}/orders`, body, { headers: auth, tags: { name } });
  }

  check(res, { 'status 2xx': (r) => r.status >= 200 && r.status < 300 });

  const hops = (res.headers['X-Upstream'] || '').split(',').map((h) => h.trim()).filter(Boolean);
  if (hops.length > 1) {
    retried.add(1);
  }
  const ip = hops.length ? hops[hops.length - 1].split(':')[0] : 'none';
  servedBy.add(1, { instance: NAME_BY_IP[ip] || ip });
}

export function handleSummary(data) {
  const metric = (key) => data.metrics[key];
  const count = (key) => (metric(key) ? metric(key).values.count : 0);
  const loadTotal = ENDPOINTS.reduce((sum, name) => sum + count(`http_reqs{name:${name}}`), 0);
  const dropped = count('dropped_iterations');
  const retries = count('retried_on_another_instance');
  const shopperFailures = metric('http_req_failed{scenario:shoppers}');
  const failedTotal = Math.round((shopperFailures ? shopperFailures.values.rate : 0) * loadTotal);

  const lines = [
    '',
    `R5 mixed load (${LABEL})`,
    '------------------------------------------------------------------',
    `requests     ${loadTotal}   (dropped by k6: ${dropped})`,
    `users        ${VUS} virtual users, ${RATE} req/s for ${DURATION}`,
    `failed       ${failedTotal}`,
    `retried      ${retries} (nginx moved the request to another instance)`,
    '',
    'endpoint             requests   failed     p50 ms     p95 ms',
  ];
  for (const name of ENDPOINTS) {
    const total = count(`http_reqs{name:${name}}`);
    const failedRate = metric(`http_req_failed{name:${name}}`) ? metric(`http_req_failed{name:${name}}`).values.rate : 0;
    const duration = metric(`http_req_duration{name:${name}}`);
    const p50 = duration ? duration.values.med.toFixed(1) : '-';
    const p95 = duration ? duration.values['p(95)'].toFixed(1) : '-';
    lines.push(`${name.padEnd(20)} ${String(total).padStart(8)} ${String(Math.round(failedRate * total)).padStart(8)} ${p50.padStart(10)} ${p95.padStart(10)}`);
  }

  lines.push('', 'served by:');
  for (const [name] of INSTANCES) {
    const served = count(`served_by{instance:${name}}`);
    const share = loadTotal ? ((served / loadTotal) * 100).toFixed(1) : '0.0';
    lines.push(`  ${name.padEnd(28)} ${String(served).padStart(5)}  ${share.padStart(5)}%`);
  }
  lines.push('');

  return {
    stdout: lines.join('\n'),
    [`/results/r5-${LABEL}.json`]: JSON.stringify(data, null, 2),
  };
}
