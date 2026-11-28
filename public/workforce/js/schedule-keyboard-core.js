/**
 * Núcleo puro de navegación/selección rectangular del calendario de horarios.
 * Compatible con navegador (window.FintraxScheduleKeyboard) y Node (module.exports).
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  root.FintraxScheduleKeyboard = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  /**
   * @param {HTMLElement[][]} grid
   * @param {HTMLElement} cell
   * @returns {{row: number, col: number}|null}
   */
  function findCoords(grid, cell) {
    if (!grid || !cell) return null;
    for (let row = 0; row < grid.length; row++) {
      const col = grid[row].indexOf(cell);
      if (col >= 0) return { row, col };
    }
    return null;
  }

  /**
   * @param {HTMLElement[][]} grid
   * @param {{row: number, col: number}} pos
   * @param {'left'|'right'|'up'|'down'} dir
   * @returns {{row: number, col: number}|null}
   */
  function moveCoords(grid, pos, dir) {
    if (!grid?.length || !pos) return null;
    const maxRow = grid.length - 1;
    const maxCol = (grid[pos.row] || []).length - 1;
    if (maxCol < 0) return null;
    let { row, col } = pos;
    if (dir === 'left') col -= 1;
    if (dir === 'right') col += 1;
    if (dir === 'up') row -= 1;
    if (dir === 'down') row += 1;
    if (row < 0 || col < 0 || row > maxRow) return null;
    const rowLen = (grid[row] || []).length;
    if (col >= rowLen) return null;
    return { row, col };
  }

  /**
   * @param {HTMLElement[][]} grid
   * @param {HTMLElement} from
   * @param {HTMLElement} to
   * @returns {HTMLElement[]}
   */
  function cellsInRect(grid, from, to) {
    const a = findCoords(grid, from);
    const b = findCoords(grid, to);
    if (!a || !b) return from && to && from === to ? [from] : (from ? [from] : []);
    const r0 = Math.min(a.row, b.row);
    const r1 = Math.max(a.row, b.row);
    const c0 = Math.min(a.col, b.col);
    const c1 = Math.max(a.col, b.col);
    const out = [];
    for (let r = r0; r <= r1; r++) {
      const row = grid[r] || [];
      for (let c = c0; c <= c1; c++) {
        if (row[c]) out.push(row[c]);
      }
    }
    return out;
  }

  /**
   * @param {HTMLElement[][]} grid
   * @param {HTMLElement} cell
   * @param {'left'|'right'|'up'|'down'} dir
   * @returns {HTMLElement|null}
   */
  function neighborCell(grid, cell, dir) {
    const pos = findCoords(grid, cell);
    if (!pos) return null;
    const next = moveCoords(grid, pos, dir);
    if (!next) return null;
    return grid[next.row][next.col] || null;
  }

  /**
   * @param {HTMLTableElement|null} table
   * @returns {HTMLElement[][]}
   */
  function buildGridFromTable(table) {
    if (!table) return [];
    const rows = [];
    table.querySelectorAll('tbody tr').forEach((tr) => {
      const cells = Array.from(tr.querySelectorAll('td.schedule-cell'));
      if (cells.length) rows.push(cells);
    });
    return rows;
  }

  function isTypingTarget(el) {
    if (!el) return false;
    const tag = (el.tagName || '').toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || !!el.isContentEditable;
  }

  /**
   * @param {Element|null} active
   * @param {{drawerOpen?: boolean, dialogOpen?: boolean}} flags
   */
  function shouldHandleCalendarKeys(active, flags = {}) {
    if (flags.dialogOpen) return false;
    if (flags.drawerOpen && active && (active.closest?.('#schedule-drawer') || isTypingTarget(active))) {
      return false;
    }
    if (isTypingTarget(active)) return false;
    if (!active) return false;
    return !!(
      active.classList?.contains('schedule-cell')
      || active.closest?.('#schedule-grid')
    );
  }

  return {
    findCoords,
    moveCoords,
    cellsInRect,
    neighborCell,
    buildGridFromTable,
    isTypingTarget,
    shouldHandleCalendarKeys,
  };
});
