/**
 * RR Matrix module — render the round-robin grid and update cells on score.
 *
 * Listens for rr:fixtures:updated and score:saved events from AdminState.
 * Exposes RRMatrix.render() for tab activation / manual refresh.
 *
 * Depends on: AdminState
 */

(function ($, root) {
  'use strict';

  // ─── Fixture normalizer (shared util) ────────────────────────────
  function normalizeFixture(f) {
    if (!f) return f;
    f.id    = parseInt(f.id    || 0, 10);
    f.r1_id = parseInt(f.r1_id || 0, 10);
    f.r2_id = parseInt(f.r2_id || 0, 10);
    f.time  = f.time || null;

    if ((f.home_score == null || f.away_score == null) && f.score) {
      var parts = String(f.score).trim().split(' ');
      var last  = parts[parts.length - 1];
      if (last && last.includes('-')) {
        var ns = last.split('-').map(Number);
        if (!isNaN(ns[0]) && !isNaN(ns[1])) { f.home_score = ns[0]; f.away_score = ns[1]; }
      }
    }

    if (!f.all_sets || !Array.isArray(f.all_sets)) {
      f.all_sets = f.score
        ? String(f.score).trim().split(' ').filter(function (s) { return s.includes('-'); })
        : [];
    }

    return f;
  }

  function normalizeAll(fixtures) {
    var out = {};
    for (var gid in fixtures) {
      out[gid] = (fixtures[gid] || []).map(normalizeFixture);
    }
    return out;
  }

  // ─── Score cell formatter ─────────────────────────────────────────
  function formatScoreCell(fx, rowPlayerId) {
    if (!fx || !fx.all_sets || !fx.all_sets.length) return fx && fx.retired ? 'RET' : '';

    var display = fx.all_sets.map(function (setStr) {
      var p = setStr.split('-').map(Number);
      return fx.r2_id === rowPlayerId ? (p[1] + '-' + p[0]) : (p[0] + '-' + p[1]);
    });

    var last = display[display.length - 1];
    var ab   = last.split('-').map(Number);
    var cls  = ab[0] > ab[1] ? 'rr-win' : ab[1] > ab[0] ? 'rr-loss' : '';

    return '<span class="' + cls + '">' + display.join(', ') + '</span>';
  }

  function _formatTime(dtString) {
    if (!dtString) return '';
    try {
      var dt = new Date(dtString.replace(' ', 'T'));
      return dt.toLocaleString('en-GB', { weekday: 'short', hour: '2-digit', minute: '2-digit' }).replace(',', '');
    } catch (e) { return dtString; }
  }

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[char];
    });
  }

  function findPlayer(players, id, fallback) {
    return players.find(function (player) { return player.id === parseInt(id || 0, 10); }) || {
      id: parseInt(id || 0, 10),
      name: fallback || 'Player'
    };
  }

  function pendingMatch(fx) {
    return '<div class="card card-body p-3 mb-2 rr-pending-match" data-pending-fixture-id="' + fx.id + '">' +
      '<div class="d-flex justify-content-between gap-2 mb-2"><strong>Match #' + escapeHtml(fx.match_nr || fx.id) + '</strong>' +
      '<span class="badge bg-label-secondary">Qualification pending</span></div>' +
      '<span>' + escapeHtml(fx.name1 || 'Qualifier to confirm') + ' <span class="text-muted">vs</span> ' +
      escapeHtml(fx.name2 || 'Qualifier to confirm') + '</span></div>';
  }

  function scoreButton(fx, rowPlayer, columnPlayer, mobile) {
    if (root.RR_QUALIFICATION_PENDING) return pendingMatch(fx);
    if (!fx.r1_id || !fx.r2_id) return pendingMatch(fx);
    var scoreHtml = formatScoreCell(fx, rowPlayer.id);
    if (fx.voided) return '<span class="rr-void-score" style="text-decoration:line-through;text-decoration-color:#b91c1c;text-decoration-thickness:2px">' + scoreHtml + '</span><strong class="d-block text-danger">Void</strong>';
    if (fx.carried) return '<span class="rr-cell-score">' + scoreHtml + '</span><span class="rr-cell-hint">Carried result</span>';
    var resultText = (fx.all_sets || []).join(', ');
    var content;
    var actionLabel;

    if (scoreHtml) {
      content = mobile
        ? '<span class="rr-mobile-status">Result: ' + scoreHtml + '</span>'
        : '<span class="rr-cell-score">' + scoreHtml + '</span><span class="rr-cell-hint">Update result</span>';
      actionLabel = 'Update score for ' + rowPlayer.name + ' versus ' + columnPlayer.name + '. Current result ' + resultText;
    } else if (fx.time) {
      var time = escapeHtml(_formatTime(fx.time));
      content = mobile
        ? '<span class="rr-mobile-status">Scheduled ' + time + ' · Enter result</span>'
        : '<span class="rr-cell-time">' + time + '</span><span class="rr-cell-hint">Enter result</span>';
      actionLabel = 'Enter score for ' + rowPlayer.name + ' versus ' + columnPlayer.name + ', scheduled ' + _formatTime(fx.time);
    } else {
      content = mobile
        ? '<span class="rr-mobile-status">Enter score</span>'
        : '<span class="rr-cell-action">Enter score</span>';
      actionLabel = 'Enter score for ' + rowPlayer.name + ' versus ' + columnPlayer.name;
    }

    var classes = mobile ? 'rr-score-cell rr-mobile-match' : 'rr-score-cell rr-score-action';
    var players = mobile
      ? '<span class="rr-mobile-players"><span>' + escapeHtml(rowPlayer.name) + (root.CTPlayerRatings?.marker({registrationId:rowPlayer.id}) || '') + '</span><span class="rr-mobile-versus">vs</span><span>' + escapeHtml(columnPlayer.name) + (root.CTPlayerRatings?.marker({registrationId:columnPlayer.id}) || '') + '</span></span>'
      : '';

    return '<button type="button" class="' + classes + '"' +
      ' data-fixture-id="' + fx.id + '"' +
      ' data-home="' + escapeHtml(rowPlayer.name) + '"' +
      ' data-away="' + escapeHtml(columnPlayer.name) + '"' +
      ' aria-label="' + escapeHtml(actionLabel) + '">' + players + content + '</button>';
  }

  // ─── Render full matrix ───────────────────────────────────────────
  function render() {
    var fixtures = AdminState.getFixtures();
    var groups   = AdminState.getGroups();

    var $wrapper = $('#rr-matrix-wrapper');
    if (!$wrapper.length) return;

    $wrapper.empty().addClass('rr-matrix-scroll');

    if (!groups || !groups.length) {
      $wrapper.html('<div class="text-muted text-center py-4">No groups configured yet.</div>');
      return;
    }

    // Normalize once
    fixtures = normalizeAll(fixtures);
    // Rendering must not dispatch another fixture update (which recursively renders).

    var totalFixtures = 0;
    var completedFixtures = 0;

    groups.forEach(function (group) {
      var gid      = group.id;
      var gFix     = (fixtures && fixtures[gid]) ? fixtures[gid] : [];

      var players = (group.registrations || []).map(function (r) {
        return { id: r.id, name: r.display_name || 'N/A', seed: r.seed || (r.pivot ? (r.pivot.seed || 9999) : 9999) };
      }).sort(function (a, b) { return a.seed - b.seed; });

      var completed = gFix.filter(function (fx) { return fx.all_sets && fx.all_sets.length; }).length;
      var hasPending = gFix.some(function (fx) { return !fx.r1_id || !fx.r2_id; });
      var pendingOnly = !players.length && hasPending;
      totalFixtures += gFix.length;
      completedFixtures += completed;

      var html = '<section class="rr-group-section" aria-labelledby="rr-group-' + gid + '">' +
        '<div class="rr-group-heading"><h6 id="rr-group-' + gid + '" class="fw-bold">Box ' + escapeHtml(group.name) + '</h6>' +
        '<span class="rr-group-meta">' + (pendingOnly ? 'Qualifiers pending' : players.length + ' players') + ' · ' + gFix.length + ' matches · ' + completed + ' completed</span></div>';
      if (hasPending) html += '<p class="small text-muted">' + (group.qualification_pending ? 'Qualifier 1 is reserved for the winner of the qualification draw. Confirm that winner before main-draw score entry.' : 'Group positions refer to first-stage finishing places, not seeds. Players are filled after review and confirmation. These matches cannot be scored yet.') + '</p>';
      if (pendingOnly) {
        $wrapper.append(html + '<div class="rr-pending-match-list">' + gFix.map(pendingMatch).join('') + '</div></section>');
        return;
      }
      html +=
        '<div class="rr-matrix-scroll rr-matrix-table-shell"><table class="table table-bordered table-sm rr-matrix-table" aria-describedby="rr-matrix-help">' +
        '<caption class="visually-hidden">Round robin results for Box ' + escapeHtml(group.name) + '</caption>' +
        '<thead><tr><th scope="col" aria-label="Player"></th>' +
        players.map(function (p) { return '<th scope="col" class="text-center" title="' + escapeHtml(p.name) + '">' + escapeHtml(p.name) + (root.CTPlayerRatings?.marker({registrationId:p.id}) || '') + '</th>'; }).join('') +
        '</tr></thead><tbody>';

      players.forEach(function (rowP) {
        html += '<tr><th scope="row" class="small" title="' + escapeHtml(rowP.name) + '">' + escapeHtml(rowP.name) + (root.CTPlayerRatings?.marker({registrationId:rowP.id}) || '') + '</th>';

        players.forEach(function (colP) {
          if (rowP.id === colP.id) { html += '<td class="bg-diagonal" aria-label="Same player; no match"></td>'; return; }

          var fx = gFix.find(function (f) {
            return (f.r1_id === rowP.id && f.r2_id === colP.id) ||
                   (f.r1_id === colP.id && f.r2_id === rowP.id);
          });

          if (!fx) { html += '<td class="text-center text-muted" aria-label="Match not generated">Not generated</td>'; return; }

          html += '<td class="rr-match-cell">' + scoreButton(fx, rowP, colP, false) + '</td>';
        });

        html += '</tr>';
      });

      html += '</tbody></table></div><div class="rr-mobile-match-list">';
      gFix.forEach(function (fx) {
        var p1 = findPlayer(players, fx.r1_id, fx.name1);
        var p2 = findPlayer(players, fx.r2_id, fx.name2);
        html += scoreButton(fx, p1, p2, true);
      });
      if (!gFix.length) html += '<p class="text-muted small mb-0">No matches have been generated for this box.</p>';
      html += '</div></section>';
      $wrapper.append(html);
    });

    $('#rr-matrix-status').text(completedFixtures + ' of ' + totalFixtures + ' matches completed');
  }

  // ─── Live cell update (no full re-render) ─────────────────────────
  function updateCell(fx) {
    render();
  }

  // ─── Bind ─────────────────────────────────────────────────────────
  function bind() {
    // Re-render matrix on tab activation (once)
    $('button[data-bs-toggle="tab"]').on('shown.bs.tab', function (e) {
      if ($(e.target).attr('id') === 'matrix-tab') {
        if (!root.__RR_MATRIX_RENDERED) {
          render();
          root.__RR_MATRIX_RENDERED = true;
        }
      }
    });

    AdminState.on('rr:groups:updated', render);

    // Full re-render after any fixture update
    AdminState.on('rr:fixtures:updated', function () {
      render();
    });

    // Lightweight cell update after score save
    AdminState.on('score:saved', function (e) {
      if (e.detail && e.detail.mode === 'RR' && e.detail.fixture) {
        // Full re-render is simplest and avoids stale cell state
        render();
        $('#rr-matrix-status').prepend('Result saved. ');
      }
    });
  }

  function init() {
    bind();
    // Expose for legacy compatibility and tab event
    root.renderMatrixFallback = render;
    root.RR_INIT = function () { render(); root.__RR_MATRIX_RENDERED = true; };
  }

  root.RRMatrix = { init: init, render: render, updateCell: updateCell, formatScoreCell: formatScoreCell, normalizeFixture: normalizeFixture };

}(jQuery, window));
