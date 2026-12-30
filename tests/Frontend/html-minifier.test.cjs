'use strict';

const assert = require('node:assert/strict');
const { createRequire } = require('node:module');
const test = require('node:test');

test('Mix HTML loader uses the local bridge and minifies production templates', async () => {
  const fromLoader = createRequire(require.resolve('html-loader'));
  assert.equal(fromLoader('html-minifier-terser/package.json').name, '@ct/html-minifier-compat');

  const output = await require('html-loader').call({
    getOptions: () => ({}),
    mode: 'production',
    resourcePath: 'example.html',
    context: process.cwd(),
    emitError(error) { throw error; }
  }, '<p>Hello   tennis</p><!--remove-->');

  assert.match(output, /<p>Hello tennis<\/p>/);
  assert.doesNotMatch(output, /<!--remove-->/);
});

test('glob uses the patched modern minimatch with brace expansion', () => {
  const fromBridge = createRequire(require.resolve('glob'));
  const fromGlob = createRequire(fromBridge.resolve('glob-modern'));
  assert.equal(fromGlob('minimatch/package.json').version, '11.0.25');
  const { minimatch } = fromGlob('minimatch');
  assert.equal(minimatch('app.js', '*.{css,js}'), true);
  assert.equal(minimatch('app.php', '*.{css,js}'), false);
});
