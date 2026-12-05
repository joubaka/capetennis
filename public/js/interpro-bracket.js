/* Read-only adapter for the actual Flexible Monrad layout, DOM and theme. */
(function (root) {
  'use strict';
  if (root.customElements.get('ct-interpro-bracket')) return;
  const create = (tag, className, text) => {
    const node = document.createElement(tag);
    node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const playerIdentity = (player, className) => root.TennisBracketLayout.createIdentity(player, className);
  class InterproBracket extends HTMLElement {
    connectedCallback() {
      queueMicrotask(() => {
        if (this.render()) return;
        this.observer = new MutationObserver(() => { if (this.render()) this.observer.disconnect(); });
        this.observer.observe(this, { childList: true, subtree: true });
      });
    }
    disconnectedCallback() { this.observer?.disconnect(); }
    render() {
      if (this.dataset.rendered === 'true') return true;
      const payload = this.querySelector('[data-interpro-payload]');
      if (!payload?.textContent.trim()) return false;
      try {
        const data = JSON.parse(payload.textContent), layout = root.TennisBracketLayout;
        this.querySelector('[data-bracket-loading]')?.remove();
        this.classList.add('fm-surface');
        data.boards.forEach(boardDefinition => this.append(this.board(boardDefinition, data.matches, layout)));
        this.dataset.rendered = 'true';
        root.TennisBracket?.refresh();
      } catch (error) {
        this.append(create('p', 'alert alert-warning', 'The playoff bracket could not be displayed. Please refresh the page.'));
        this.dataset.rendered = 'error';
      }
      return true;
    }
    board(definition, matches, engine) {
      const scroll = create('div', 'fm-scroll interpro-bracket-scroll');
      scroll.tabIndex = 0;
      scroll.setAttribute('role', 'region');
      scroll.setAttribute('aria-label', definition.title);
      const board = create('div', 'fm-board');
      board.dataset.board = definition.key;
      engine.renderScene(board, definition.sections, matches, {
        printMaxHeight:definition.key === 'standard' ? false : 650,
        identity: (player, slot) => player ? playerIdentity(player, slot === null ? 'fm-player-identity-winner' : 'fm-slot-name') : null,
        decorateIdentity: (label, player, slot, match) => {
          if (Number(player?.id) > 0) label.dataset.familyRegistration = String(player.id);
          if (!player || !match.can_lucky_loser || !match.fixture_id) return;
          label.setAttribute('role', 'button'); label.setAttribute('tabindex', '0');
          label.setAttribute('aria-haspopup', 'menu'); label.setAttribute('aria-expanded', 'false');
          Object.assign(label.dataset, {llFixture:String(match.fixture_id), llSlot:String(slot+1), llRegistration:String(player.id), llName:label.textContent});
          label.style.cursor = 'pointer';
        },
        decorateMatch: (card, match) => {
          if (match.fixture_id) { card.dataset.familyFixture = String(match.fixture_id); card.id = 'fixture-' + match.fixture_id; }
          if (!match.can_score || !match.fixture_id) return;
          const button = create('button', 'fm-score-button bracket-score-btn', 'Enter result');
          button.type = 'button';
          Object.assign(button.dataset, {fixtureId:String(match.fixture_id), home:match.players[0]?.name || '', away:match.players[1]?.name || ''});
          card.append(button);
        },
        endpointLabel: match => match.stage === 'CHALLENGE' && match.round > 5 ? 'Challenge winner' : null,
        endpointIdentity: match => {
          const retained = match.players.find(player => player && Number(player.id) === Number(match.retained_position_registration_id));
          return retained ? playerIdentity(retained, 'fm-player-identity-winner') : null;
        },
      });
      scroll.append(board);
      return scroll;
    }
  }
  root.customElements.define('ct-interpro-bracket', InterproBracket);
})(window);
