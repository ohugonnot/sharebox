'use strict';
// Runs the real launchTmdbScan/pollTmdbLog of admin.php with a fake fetch: every poll must carry the pid
// of the worker just started, so the server can tell "not started yet" from "finished".
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', '..', 'admin.php'), 'utf8');

function between(start, end) {
  const a = SRC.indexOf(start);
  const b = SRC.indexOf(end, a);
  assert.ok(a >= 0 && b > a, 'marker not found: ' + start);
  return SRC.slice(a, b);
}

test('every poll of the scan log carries the pid returned by tmdb_scan', async () => {
  const code = between('async function launchTmdbScan', 'function closeTmdbPanel');
  const urls = [];
  const answers = [
    { lines: [], next_offset: 0, done: false },
    { lines: [], next_offset: 0, done: false },
    { lines: [], next_offset: 0, done: false },
    { lines: [], next_offset: 0, done: true },
  ];
  const el = () => ({ style: {}, textContent: '', disabled: false });
  const sandbox = {
    document: { getElementById: () => el() },
    api: async () => ({ ok: true, message: 'x', pid: 4242 }),
    toast() {}, loadTmdbStatus() {},
    fetch: async (url) => { urls.push(url); return { json: async () => answers.shift() }; },
    setTimeout: (fn) => { Promise.resolve().then(fn); return 0; },
    clearTimeout() {},
  };
  vm.createContext(sandbox);
  vm.runInContext(code + '\nthis.launchTmdbScan = launchTmdbScan;', sandbox);
  await sandbox.launchTmdbScan();
  await new Promise((r) => setImmediate(r));

  const polls = urls.slice(1);
  assert.equal(polls.length, 3);
  for (const url of polls) assert.match(url, /[?&]pid=4242(&|$)/);
});
