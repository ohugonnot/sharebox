'use strict';
// Runs the real inline scripts of admin.php (extracted from the file) with a fake DOM and a hostile
// torrent name / user name, and checks what ends up in the page and what a click opens.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', '..', 'admin.php'), 'utf8');
const HOSTILE = '<img src=x onerror=alert(1)>"\'';

function between(start, end) {
  const a = SRC.indexOf(start);
  const b = SRC.indexOf(end, a);
  assert.ok(a >= 0 && b > a, 'marker not found: ' + start);
  return SRC.slice(a, b);
}

function fakeDom() {
  const els = {};
  const getEl = (id) => (els[id] = els[id] || {
    innerHTML: '', textContent: '', style: {}, dataset: {}, listeners: {},
    classList: { toggle() {}, add() {}, remove() {}, contains: () => false },
    addEventListener(type, fn) { this.listeners[type] = fn; },
  });
  const document = {
    getElementById: getEl, querySelectorAll: () => [], querySelector: () => null,
  };
  return { els, getEl, document };
}

const ESC = between('function formatBytes(bytes) {', '\nfunction toast');

test('seed table: a torrent name is text, and clicking a row opens that torrent', async () => {
  const dom = fakeDom();
  const iife = between("(function() {\n    const BASE = 'api/torrent_stats.php';", '\n})();\n<?php endif; ?>\n</script>') + '\n})();';
  const torrents = [{ hash: 'h1" onmouseover="x', name: HOSTILE, total_up: 5, avg_rate_kbps: 1, size_bytes: 1, finished_ts: 0, location: 'nvme' }];
  const sandbox = {
    document: dom.document, localStorage: { getItem: () => null, setItem() {} }, Date,
    fetch: (url) => (url.includes('action=list')
      ? Promise.resolve({ json: () => Promise.resolve({ data: torrents }) })
      : new Promise(() => {})),
  };
  sandbox.window = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(ESC + '\n' + iife + '\nwindow.seedInit();', sandbox);
  await new Promise((r) => setTimeout(r, 10));

  const html = dom.getEl('seed-tbody').innerHTML;
  assert.match(html, /<tr/, 'the table was rendered');
  assert.ok(!html.includes('<img'), 'no tag from the torrent name: ' + html);
  assert.ok(!/onclick=/.test(html), 'no inline handler carries torrent data');
  assert.ok(!html.includes('" onmouseover="x'), 'the hash cannot break out of its attribute');

  const row = { dataset: { hash: torrents[0].hash } };
  dom.getEl('seed-tbody').listeners.click({ target: { closest: () => row } });
  assert.equal(sandbox.seedModalHash, torrents[0].hash);
  assert.equal(dom.getEl('seed-modal-title').textContent, HOSTILE, 'the modal title is set as text');
});

test('user list: a user name is text in the cell, and reaches stop/start only through data-username', async () => {
  const dom = fakeDom();
  const fn = between('async function loadUsers() {', '\n// ── Create ──');
  const users = [{ id: 1, username: HOSTILE, role: 'user', private: 0, created_at: '2024-01-01 00:00:00',
    has_system_user: true, rtorrent_status: 'active', disk_used: null }];
  const calls = [];
  const sandbox = { document: dom.document, Date, api: async () => ({ users, seedbox_mode: true }),
    stopRtorrent: (n) => calls.push(['stop', n]), restartRtorrent: (n) => calls.push(['start', n]) };
  vm.createContext(sandbox);
  vm.runInContext(ESC + '\n' + fn + '\nloadUsers();', sandbox);
  await new Promise((r) => setTimeout(r, 10));

  const wrap = dom.getEl('user-table-wrap');
  assert.match(wrap.innerHTML, /username-cell">&lt;img/, 'the cell shows the name as text');
  assert.ok(!/(stop|restart)Rtorrent\(/.test(wrap.innerHTML), 'no JS string built from the name');

  // esc() leaves ' alone: the attribute is double-quoted, so the quote cannot end it either.
  assert.match(wrap.innerHTML, /data-rtorrent="stop" data-username="&lt;img[^"]*'"/);

  const btn = { dataset: { rtorrent: 'stop', username: HOSTILE } };
  wrap.onclick({ target: { closest: (sel) => (sel.includes('data-rtorrent') ? btn : null) } });
  assert.deepEqual(calls, [['stop', HOSTILE]]);
});

test('user list: no inline handler carries user data, and the edit/delete buttons find the user by id', async () => {
  const dom = fakeDom();
  const fn = between('async function loadUsers() {', '\n// ── Create ──');
  const users = [{ id: 7, username: "x' onmouseover='alert(1)", role: 'user', private: 0, created_at: '2024-01-01 00:00:00',
    has_system_user: false, rtorrent_status: null, disk_used: null }];
  const opened = [];
  const sandbox = { document: dom.document, Date, api: async () => ({ users, seedbox_mode: false }),
    openEditModal: (u) => opened.push(['edit', u]), openDeleteModal: (u) => opened.push(['delete', u]) };
  vm.createContext(sandbox);
  vm.runInContext(ESC + '\n' + fn + '\nloadUsers();', sandbox);
  await new Promise((r) => setTimeout(r, 10));

  const wrap = dom.getEl('user-table-wrap');
  assert.ok(!/onclick=/.test(wrap.innerHTML), 'no inline handler: ' + wrap.innerHTML);
  assert.ok(!/ onmouseover=/.test(wrap.innerHTML.replace(/>[^<]*</g, '><')), 'the name cannot add an attribute');

  wrap.onclick({ target: { closest: () => ({ dataset: { userAction: 'edit', userId: '7' } }) } });
  wrap.onclick({ target: { closest: () => ({ dataset: { userAction: 'delete', userId: '7' } }) } });
  assert.deepEqual(opened, [['edit', users[0]], ['delete', users[0]]]);
});
