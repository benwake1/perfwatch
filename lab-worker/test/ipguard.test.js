import { test } from 'node:test';
import assert from 'node:assert/strict';
import { blockedMessage, createGuard, isBlockedIp, parseAllowList } from '../ipguard.js';

test('private, loopback, link-local and reserved IPv4 addresses are blocked', () => {
  for (const ip of ['0.0.0.0', '0.1.2.3', '10.0.0.1', '10.255.255.255', '127.0.0.1', '127.8.8.8', '169.254.169.254', '172.16.0.1', '172.31.255.255',
    '192.168.1.1', '100.64.0.1', '100.127.255.255', '192.0.0.8', '192.0.2.5', '198.18.0.1', '198.19.255.255', '198.51.100.7', '203.0.113.9', '224.0.0.1', '239.1.1.1', '240.0.0.1', '255.255.255.255']) {
    assert.ok(isBlockedIp(ip), ip);
  }
});

test('public IPv4 addresses next to the blocked ranges are allowed', () => {
  for (const ip of ['8.8.8.8', '1.1.1.1', '93.184.216.34', '172.15.255.255', '172.32.0.1', '100.63.255.255', '100.128.0.1', '169.253.1.1', '192.169.0.1', '198.17.0.1', '198.20.0.1', '223.255.255.255']) {
    assert.ok(!isBlockedIp(ip), ip);
  }
});

test('IPv6 loopback, unspecified, unique-local, link-local and multicast are blocked', () => {
  for (const ip of ['::1', '::', '0:0:0:0:0:0:0:1', 'fc00::1', 'fd12:3456::1', 'fe80::1', 'febf::1', 'ff02::1', 'fec0::1', '2001:db8::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '100::1', 'fe80::1%eth0', '[::1]']) {
    assert.ok(isBlockedIp(ip), ip);
  }
  for (const ip of ['2606:4700:4700::1111', '2a00:1450:4009::200e', '2001:4860:4860::8888']) assert.ok(!isBlockedIp(ip), ip);
});

test('IPv4 hidden inside IPv6 (mapped, NAT64, 6to4) is judged by the IPv4 address', () => {
  assert.ok(isBlockedIp('::ffff:127.0.0.1'));
  assert.ok(isBlockedIp('::ffff:7f00:1'));
  assert.ok(isBlockedIp('::ffff:169.254.169.254'));
  assert.ok(isBlockedIp('::ffff:10.0.0.1'));
  assert.ok(!isBlockedIp('::ffff:8.8.8.8'));
  assert.ok(isBlockedIp('64:ff9b::a00:1'));
  assert.ok(isBlockedIp('64:ff9b::169.254.169.254'));
  assert.ok(!isBlockedIp('64:ff9b::808:808'));
  assert.ok(isBlockedIp('64:ff9b:1::1'));
  assert.ok(isBlockedIp('2002:7f00:1::'));
  assert.ok(!isBlockedIp('2002:808:808::'));
  assert.ok(isBlockedIp('::127.0.0.1'));
});

test('something that is not an address is blocked', () => {
  for (const x of ['', 'nope', '1.2.3', '1.2.3.4.5', '::g', null, undefined]) assert.ok(isBlockedIp(x), String(x));
});

const resolver = (table) => async (host) => {
  if (!(host in table)) throw new Error('ENOTFOUND');
  return table[host].map((address) => ({ address, family: address.includes(':') ? 6 : 4 }));
};

test('the guard checks literal IPs directly and resolves names', async () => {
  const guard = createGuard({
    allow: [],
    resolve: resolver({ 'www.shop.example': ['93.184.216.34'], 'postgres': ['172.20.0.2'], 'mixed.example': ['93.184.216.34', '10.0.0.9'], 'v6.example': ['::ffff:127.0.0.1'] }),
  });
  assert.equal((await guard.decide('https://www.shop.example/a.js', 'Script')).blocked, false);
  assert.equal((await guard.decide('http://127.0.0.1:5432/')).blocked, true);
  assert.equal((await guard.decide('http://[::1]:6379/')).blocked, true);
  assert.equal((await guard.decide('http://169.254.169.254/latest/meta-data/')).blocked, true);
  assert.equal((await guard.decide('http://2130706433/')).blocked, true); // Chrome-style number form
  assert.equal((await guard.decide('http://postgres:5432/')).blocked, true);
  assert.equal((await guard.decide('https://mixed.example/')).blocked, true, 'any blocked address blocks the name');
  assert.equal((await guard.decide('https://v6.example/')).blocked, true);
  assert.equal((await guard.decide('http://localhost:8080/')).blocked, true);
  assert.equal((await guard.decide('http://thing.localhost/')).blocked, true);
  assert.equal((await guard.decide('file:///etc/passwd')).blocked, true);
  assert.equal((await guard.decide('not a url')).blocked, true);
  assert.equal((await guard.decide('data:text/plain,hi')).blocked, false);
  assert.equal((await guard.decide('about:blank')).blocked, false);
  assert.equal((await guard.decide('https://gone.example/')).blocked, false, 'a name that does not resolve fails in Chrome, not here');
});

test('the guard keeps a verdict and looks a name up once per run', async () => {
  let calls = 0;
  const guard = createGuard({ allow: [], resolve: async () => { calls++; return [{ address: '10.0.0.1', family: 4 }]; } });
  const v = await guard.decide('http://intranet.example/x', 'Document');
  assert.deepEqual([v.blocked, v.reason], [true, 'Blocked: private address (intranet.example)']);
  await guard.decide('http://intranet.example/y', 'Script');
  assert.equal(calls, 1);
  assert.equal(guard.blocked.length, 2);
  assert.equal(guard.blocked[0].type, 'Document');
  assert.match(blockedMessage(guard), /^Blocked: private address \(intranet\.example\)/);
  assert.equal(blockedMessage(createGuard({ allow: [] })), '');
});

test('the allow list lets named private hosts through, and nothing else', async () => {
  assert.deepEqual(parseAllowList(' Staging.Internal, ,10.0.0.5 '), ['staging.internal', '10.0.0.5']);
  assert.deepEqual(parseAllowList(undefined), []);
  const guard = createGuard({ allow: ['staging.internal', '10.0.0.5'], resolve: resolver({ 'staging.internal': ['10.0.0.8'], 'other.internal': ['10.0.0.9'] }) });
  assert.equal((await guard.decide('https://staging.internal/')).blocked, false);
  assert.equal((await guard.decide('http://10.0.0.5/')).blocked, false);
  assert.equal((await guard.decide('http://10.0.0.6/')).blocked, true);
  assert.equal((await guard.decide('https://other.internal/')).blocked, true);
});
