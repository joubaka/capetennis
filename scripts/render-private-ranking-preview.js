'use strict';

const fs = require('node:fs');
const [, , source, destination] = process.argv;
if (!source || !destination) {
  throw new Error('Usage: node scripts/render-private-ranking-preview.js <test-preview.html> <output.html>');
}

const original = fs.readFileSync(source, 'utf8');
const mixedRows = /    const grid=make\('div','','test-grid'\);[\s\S]*?(?=\r?\n  \}else\{slide\.src)/;
if (!mixedRows.test(original)) {
  throw new Error('Expected the private carousel with mixed ranking and estimate rows.');
}

const separatedRows = `    const groups = ['Boys', 'Girls'].map(sex => ({
      sex,
      players: [...data[age + ' ' + sex]].sort((a, b) => Number(b.score) - Number(a.score)),
    }));

    function gridFor(lowConfidence) {
      const grid = make('div', '', 'test-grid');
      for (const {sex, players} of groups) {
        const column = make('div');
        const list = make('ol');
        const rows = players.filter(player => player.low === lowConfidence);
        rows.forEach(({name, score}, position) => {
          const row = make('li');
          row.append(make('span', String(position + 1)), make('span', name), make('span', score, 'score'));
          list.append(row);
        });
        column.append(make('h3', sex), rows.length ? list : make('small', 'No players'));
        grid.append(column);
      }
      return grid;
    }

    card.replaceChildren(make('h2', title), make('small', 'Saved ratings · 27 December 2026'), gridFor(false));
    if (groups.some(({players}) => players.some(player => player.low))) {
      const estimates = make('div', '', 'estimate-section');
      estimates.append(make('h3', 'Low Confidence Estimates'), gridFor(true));
      card.append(estimates, make('footer', 'Low confidence means limited recorded results. Ratings may change with more matches.'));
    }`;

const preview = original.replace(mixedRows, separatedRows)
  .replace('Include low confidence', 'Rankings and separate estimates')
  .replace('Rows marked (low confidence) are suggested ratings.', 'Low Confidence Estimates appear separately in score order.')
  .replace('</style>', '.estimate-section{border-top:1px solid #dbe3ec;margin-top:14px;padding-top:6px}\n</style>');
fs.writeFileSync(destination, preview, {flag: 'wx'});
