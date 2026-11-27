import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const corePath = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  '../../public/workforce/js/schedule-keyboard-core.js',
);

function loadCore() {
  const code = fs.readFileSync(corePath, 'utf8');
  const sandbox = { module: { exports: {} }, exports: {}, globalThis: {} };
  sandbox.globalThis = sandbox;
  sandbox.root = sandbox;
  vm.runInNewContext(code, sandbox, { filename: corePath });
  return sandbox.FintraxScheduleKeyboard || sandbox.module.exports;
}

const Kbd = loadCore();

function fakeCell(id) {
  return { id, __cell: true };
}

function grid3x3() {
  return [
    [fakeCell('r0c0'), fakeCell('r0c1'), fakeCell('r0c2')],
    [fakeCell('r1c0'), fakeCell('r1c1'), fakeCell('r1c2')],
    [fakeCell('r2c0'), fakeCell('r2c1'), fakeCell('r2c2')],
  ];
}

describe('schedule-keyboard-core', () => {
  it('exposes keyboard helpers', () => {
    assert.equal(typeof Kbd.neighborCell, 'function');
    assert.equal(typeof Kbd.cellsInRect, 'function');
  });

  it('moves in four directions and stops at borders', () => {
    const grid = grid3x3();
    const start = grid[1][1];
    assert.equal(Kbd.neighborCell(grid, start, 'left'), grid[1][0]);
    assert.equal(Kbd.neighborCell(grid, start, 'right'), grid[1][2]);
    assert.equal(Kbd.neighborCell(grid, start, 'up'), grid[0][1]);
    assert.equal(Kbd.neighborCell(grid, start, 'down'), grid[2][1]);
    assert.equal(Kbd.neighborCell(grid, grid[0][0], 'left'), null);
    assert.equal(Kbd.neighborCell(grid, grid[0][0], 'up'), null);
    assert.equal(Kbd.neighborCell(grid, grid[2][2], 'right'), null);
    assert.equal(Kbd.neighborCell(grid, grid[2][2], 'down'), null);
  });

  it('builds rectangular selection across employees and days', () => {
    const grid = grid3x3();
    const cells = Kbd.cellsInRect(grid, grid[0][0], grid[1][2]);
    assert.equal(cells.length, 6);
    assert.ok(cells.includes(grid[0][1]));
    assert.ok(cells.includes(grid[1][0]));
    assert.ok(!cells.includes(grid[2][0]));
  });

  it('moveCoords returns null outside grid', () => {
    const grid = grid3x3();
    assert.equal(Kbd.moveCoords(grid, { row: 0, col: 0 }, 'left'), null);
    const next = Kbd.moveCoords(grid, { row: 0, col: 0 }, 'right');
    assert.ok(next);
    assert.equal(next.row, 0);
    assert.equal(next.col, 1);
  });

  it('does not handle keys while typing or dialogs are open', () => {
    const input = { tagName: 'INPUT', closest: () => null };
    assert.equal(Kbd.shouldHandleCalendarKeys(input, {}), false);
    const cell = {
      tagName: 'TD',
      classList: { contains: (c) => c === 'schedule-cell' },
      closest: () => null,
      isContentEditable: false,
    };
    assert.equal(Kbd.shouldHandleCalendarKeys(cell, { dialogOpen: true }), false);
    assert.equal(Kbd.shouldHandleCalendarKeys(cell, { dialogOpen: false }), true);
  });

  it('blocks calendar shortcuts inside drawer inputs', () => {
    const drawerInput = {
      tagName: 'INPUT',
      isContentEditable: false,
      closest: (sel) => (sel === '#schedule-drawer' ? {} : null),
    };
    assert.equal(
      Kbd.shouldHandleCalendarKeys(drawerInput, { drawerOpen: true }),
      false,
    );
  });
});
