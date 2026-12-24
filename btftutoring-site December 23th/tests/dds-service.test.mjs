import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createServer } from 'node:net';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = fileURLToPath(new URL('..', import.meta.url));
const reservation = createServer();
await new Promise(resolve => reservation.listen(0, '127.0.0.1', resolve));
const port = reservation.address().port;
await new Promise(resolve => reservation.close(resolve));
const token = 'local-dds-test-token';
const child = spawn(process.execPath, [path.join(root, 'dds-service/server.js')], {
  cwd: root, env: { ...process.env, PORT: String(port), DDS_API_TOKEN: token }, stdio: ['ignore', 'pipe', 'pipe']
});
let output = '';
child.stdout.on('data', data => { output += data; });
child.stderr.on('data', data => { output += data; });

try {
  await new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(new Error(`DDS service startup timed out: ${output}`)), 15000);
    child.stdout.on('data', data => {
      if (String(data).includes('listening on port')) { clearTimeout(timeout); resolve(); }
    });
    child.on('error', error => { clearTimeout(timeout); reject(error); });
    child.on('exit', code => { clearTimeout(timeout); reject(new Error(`DDS service exited (${code}): ${output}`)); });
  });
  const base = `http://127.0.0.1:${port}`;
  async function request(route, input, authenticated = true) {
    const response = await fetch(base + route, {
      method: 'POST', headers: { 'Content-Type': 'application/json', ...(authenticated ? { Authorization: `Bearer ${token}` } : {}) }, body: JSON.stringify(input)
    });
    return { status: response.status, body: await response.json() };
  }
  const ranks = [...'AKQJT98765432'];
  const hands = Object.fromEntries(['north', 'east', 'south', 'west'].map((seat, index) => [seat, ranks.map(rank => ['S', 'H', 'D', 'C'][index] + rank)]));
  const input = { hands, board: 1, vulnerability: 'none' };
  assert.equal((await request('/analyze', input, false)).status, 401);
  const dedicated = await request('/analyze', input);
  assert.equal(dedicated.status, 200, JSON.stringify(dedicated.body));
  const analysis = dedicated.body.analysis;
  assert.equal(analysis.engine, 'dds');
  assert.deepEqual(analysis.tricks, {
    north: { S: 13, H: 0, D: 13, C: 0, NT: 0 }, east: { S: 0, H: 13, D: 0, C: 13, NT: 0 },
    south: { S: 13, H: 0, D: 13, C: 0, NT: 0 }, west: { S: 0, H: 13, D: 0, C: 13, NT: 0 }
  });
  assert.equal(analysis.par.score_ns, 1510);
  assert.equal(analysis.par.score_ew, -1510);
  assert.ok(analysis.par.contracts.length > 0);
  assert.equal(analysis.par.dealer, 'north');
  assert.deepEqual(await request('/solve', { ...input, action: 'analyze' }), dedicated);
  const incomplete = { ...input, hands: { ...hands, north: hands.north.slice(1) } };
  assert.equal((await request('/analyze', incomplete)).status, 400);
  const duplicate = { ...input, hands: { ...hands, east: ['SA', ...hands.east.slice(1)] } };
  assert.equal((await request('/analyze', duplicate)).status, 400);
  const legacy = await request('/solve', {
    hands: { north: ['S2'], east: ['H2'], south: ['D2'], west: ['C2'] }, turn: 'north', contract: { strain: 'NT' }, current_trick: []
  });
  assert.equal(legacy.status, 200, JSON.stringify(legacy.body));
  assert.equal(legacy.body.card, 'S2');
  assert.equal(legacy.body.engine, 'dds');
  console.log('DDS HTTP: complete trick table/par, both routes, authentication, invalid deals and legacy robot play passed.');
} finally {
  if (child.exitCode === null) {
    const stopped = new Promise(resolve => child.once('exit', resolve));
    child.kill();
    await stopped;
  }
}
