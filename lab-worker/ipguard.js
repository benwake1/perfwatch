// Keeps lab runs away from private and internal addresses (SSRF). The lab's
// Chrome loads URLs that signed-in users supply, so without this a page could
// reach the Docker services (postgres, redis, clickhouse, app), localhost or
// the cloud metadata address. Pure functions plus a per-run guard; tasks.js
// plugs the guard into Chrome through CDP request interception.
import { isIP } from 'node:net';
import { lookup } from 'node:dns/promises';

// IPv4 ranges as [network, prefix length].
const V4_BLOCKED = [
  ['0.0.0.0', 8],        // "this network"
  ['10.0.0.0', 8],       // RFC 1918
  ['100.64.0.0', 10],    // carrier-grade NAT
  ['127.0.0.0', 8],      // loopback
  ['169.254.0.0', 16],   // link-local, including cloud metadata
  ['172.16.0.0', 12],    // RFC 1918
  ['192.0.0.0', 24],     // IETF protocol assignments
  ['192.0.2.0', 24],     // documentation
  ['192.88.99.0', 24],   // old 6to4 relay
  ['192.168.0.0', 16],   // RFC 1918
  ['198.18.0.0', 15],    // benchmarking
  ['198.51.100.0', 24],  // documentation
  ['203.0.113.0', 24],   // documentation
  ['224.0.0.0', 4],      // multicast
  ['240.0.0.0', 4],      // reserved, and 255.255.255.255 broadcast
];

function v4ToInt(ip) {
  const p = ip.split('.').map(Number);
  return ((p[0] << 24) | (p[1] << 16) | (p[2] << 8) | p[3]) >>> 0;
}

function blockedV4(ip) {
  const n = v4ToInt(ip);
  return V4_BLOCKED.some(([net, bits]) => {
    const mask = bits === 0 ? 0 : (0xffffffff << (32 - bits)) >>> 0;
    return (n & mask) === (v4ToInt(net) & mask);
  });
}

/** The eight 16-bit groups of an IPv6 address, or null if it isn't one. */
function v6Groups(ip) {
  ip = ip.split('%')[0]; // zone id
  let tail = [];
  const dot = ip.lastIndexOf('.');
  if (dot !== -1) {
    // An embedded IPv4 tail (::ffff:1.2.3.4) is two groups.
    const cut = ip.lastIndexOf(':');
    const v4 = ip.slice(cut + 1);
    if (isIP(v4) !== 4) return null;
    const n = v4ToInt(v4);
    tail = [(n >>> 16).toString(16), (n & 0xffff).toString(16)];
    ip = ip.slice(0, cut + 1) + tail.join(':');
  }
  const halves = ip.split('::');
  if (halves.length > 2) return null;
  const head = halves[0] ? halves[0].split(':') : [];
  const rest = halves.length === 2 && halves[1] ? halves[1].split(':') : [];
  const fill = halves.length === 2 ? 8 - head.length - rest.length : 0;
  if (fill < 0 || (halves.length === 1 && head.length !== 8)) return null;
  const groups = [...head, ...Array(fill).fill('0'), ...rest].map((g) => parseInt(g, 16));
  return groups.length === 8 && groups.every((g) => Number.isInteger(g) && g >= 0 && g <= 0xffff) ? groups : null;
}

const embeddedV4 = (hi, lo) => `${hi >> 8}.${hi & 255}.${lo >> 8}.${lo & 255}`;

function blockedV6(ip) {
  const g = v6Groups(ip);
  if (!g) return true; // can't read it, so don't trust it
  const [a, b, c, d, e, f, x, y] = g;
  const zero5 = !a && !b && !c && !d && !e;
  if (zero5 && f === 0xffff) return blockedV4(embeddedV4(x, y)); // IPv4-mapped
  if (!a && !b && !c && !d && !e && !f) return true;              // ::, ::1 and IPv4-compatible ::/96
  if (a === 0x64 && b === 0xff9b && !c && !d && !e && !f) return blockedV4(embeddedV4(x, y)); // NAT64
  if (a === 0x64 && b === 0xff9b && c === 1) return true;        // local-use NAT64 64:ff9b:1::/48
  if (a === 0x2002) return blockedV4(embeddedV4(b, c));           // 6to4 carries an IPv4 address
  if (a === 0x2001 && b === 0) return true;                       // Teredo
  if (a === 0x2001 && b === 0xdb8) return true;                   // documentation
  if (a === 0x100 && !b && !c && !d) return true;                 // discard-only 100::/64
  if ((a & 0xfe00) === 0xfc00) return true;                       // unique local fc00::/7
  if ((a & 0xffc0) === 0xfe80) return true;                       // link-local fe80::/10
  if ((a & 0xffc0) === 0xfec0) return true;                       // old site-local fec0::/10
  if ((a & 0xff00) === 0xff00) return true;                       // multicast
  return false;
}

/** True when an IP address (v4 or v6) is somewhere a public page has no business reaching. */
export function isBlockedIp(ip) {
  const s = String(ip ?? '').trim().replace(/^\[|\]$/g, '');
  const v = isIP(s.split('%')[0]);
  if (v === 4) return blockedV4(s);
  if (v === 6) return blockedV6(s);
  return true; // not an address at all
}

/** Hostnames from LAB_ALLOW_PRIVATE_HOSTS: comma separated, lower case. */
export function parseAllowList(value) {
  return String(value ?? '').split(',').map((h) => h.trim().toLowerCase()).filter(Boolean);
}

const BLOCKED = 'Blocked: private address';

/**
 * A guard for one run. decide(url) says whether Chrome may request a URL:
 * literal IPs are checked as they are; a hostname is resolved here and is
 * blocked if ANY address it resolves to is blocked. Lookups are cached for
 * the run. Everything blocked is kept in `blocked` for the error message.
 */
export function createGuard({ allow = parseAllowList(process.env.LAB_ALLOW_PRIVATE_HOSTS), resolve = (h) => lookup(h, { all: true }) } = {}) {
  const cache = new Map();
  const blocked = [];

  async function hostBlocked(host) {
    if (allow.includes(host)) return false;
    if (host === 'localhost' || host.endsWith('.localhost')) return true;
    if (isIP(host.split('%')[0])) return isBlockedIp(host);
    try {
      const addrs = await resolve(host);
      return addrs.some((a) => isBlockedIp(a.address));
    } catch {
      return false; // doesn't resolve: Chrome will fail it on its own
    }
  }

  async function decide(url, type = '') {
    let u;
    try { u = new URL(url); } catch { u = null; }
    if (!u || u.protocol === 'file:' || u.protocol === 'ftp:') {
      const host = u ? u.protocol : 'bad URL';
      blocked.push({ host, type, url: String(url).slice(0, 100) });
      return { blocked: true, reason: `${BLOCKED} (${host})`, host };
    }
    if (!['http:', 'https:', 'ws:', 'wss:'].includes(u.protocol)) return { blocked: false }; // data:, blob:, about:
    const host = u.hostname.replace(/^\[|\]$/g, '').toLowerCase();
    if (!cache.has(host)) cache.set(host, hostBlocked(host));
    if (!(await cache.get(host))) return { blocked: false };
    const verdict = { blocked: true, reason: `${BLOCKED} (${host})`, host };
    blocked.push({ host, type, url: u.origin });
    return verdict;
  }

  return { decide, blocked };
}

/** The error to show for a run that hit a blocked address, or '' if none did. */
export function blockedMessage(guard) {
  if (!guard?.blocked.length) return '';
  const hosts = [...new Set(guard.blocked.map((b) => b.host))].slice(0, 3).join(', ');
  return `${BLOCKED} (${hosts}). The lab only tests public addresses; an admin can list a private staging host in LAB_ALLOW_PRIVATE_HOSTS.`;
}
