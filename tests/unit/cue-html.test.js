'use strict';
// Subs lives inside player.js's closure and nothing exposes it: the real _renderCueHtml source is cut out of the file and run alone.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', '..', 'player.js'), 'utf8');
const start = SRC.indexOf('_renderCueHtml: function(txt) {');
const end = SRC.indexOf('\n        },', start);
assert.ok(start > 0 && end > start, '_renderCueHtml not found in player.js');
const renderCueHtml = vm.runInNewContext('({' + SRC.slice(start, end + '\n        }'.length) + '})')._renderCueHtml;

test('allowed tags still render', () => {
  assert.ok(renderCueHtml('a <i>b</i> <b>c</b>').includes('a <i>b</i> <b>c</b>'));
});

test('other tags are shown as text', () => {
  const html = renderCueHtml('<img src=x onerror=alert(1)>');
  assert.ok(!html.includes('<img'));
  assert.ok(html.includes('&lt;img'));
});

test('control characters in the cue text cannot rebuild a tag', () => {
  // \x00 and \x01 are the placeholders for the allowed tags: a cue carrying them would come out as '<' and '>'.
  const html = renderCueHtml('\x00img src=x onerror=alert(1)\x01');
  assert.ok(!html.includes('<img'), html);
  assert.ok(!/[\x00\x01]/.test(html.replace(/<span[^>]*>|<\/span>/g, '')));
});
