/* Bounded sponsorship picker; selecting an identity never creates a player link or order. */
(() => {
  'use strict';
  function boot() {
    const form = document.querySelector('[data-plus-player-search]');
    const picker = document.querySelector('[data-plus-player-picker]');
    const wrapper = document.querySelector('[data-plus-player-picker-wrap]');
    const status = document.querySelector('[data-plus-search-status]');
    const $ = window.jQuery;
    if (!form || !picker || !wrapper || !status || !$?.fn?.select2 || !window.fetch || !window.AbortController) return;
    let sequence = 0, pending;
    const urls = new Map();
    $(picker).select2({
      width:'100%', placeholder:'Type a player name…', allowClear:true, minimumInputLength:3, maximumInputLength:100,
      dropdownParent:$(wrapper),
      dropdownCssClass:'plus-player-picker-dropdown',
      language:{
        inputTooShort:() => 'Type at least 3 characters to search.',
        noResults:() => 'No players found.',
        errorLoading:() => 'Unable to search players. Please try again.',
      },
      ajax:{
        delay:300,
        data:params => ({search:(params.term || '').trim(), page:params.page || 1}),
        transport(params, success, failure) {
          const current = ++sequence;
          pending?.abort();
          const term = (params.data.search || '').trim();
          if ([...term].length < 3) {
            status.textContent = 'Type at least 3 characters to search.';
            success({results:[],pagination:{more:false}});
            return {abort() {}};
          }
          const controller = new AbortController(); pending = controller;
          const url = new URL(form.action, location.href);
          url.searchParams.set('search', term); url.searchParams.set('page', String(params.data.page));
          status.textContent = 'Searching players…'; picker.setAttribute('aria-busy', 'true');
          fetch(url, {headers:{Accept:'application/json','X-Player-Plus-Picker':'1'}, credentials:'same-origin', cache:'no-store', signal:controller.signal})
            .then(async response => {
              const data = await response.json();
              if (current !== sequence) return;
              if (!response.ok || !Array.isArray(data.results) || typeof data.pagination?.more !== 'boolean') throw new Error('unavailable');
              const results = data.results.map(item => {
                if (!Number.isSafeInteger(item.id) || item.id < 1 || typeof item.text !== 'string' || typeof item.url !== 'string') throw new Error('unavailable');
                const target = new URL(item.url, location.href);
                const expected = new URL(picker.dataset.playerUrl.replace('__PLAYER__', String(item.id)), location.href);
                if (target.origin !== location.origin || target.href !== expected.href) throw new Error('unavailable');
                urls.set(String(item.id), target.href);
                return {id:item.id,text:item.text};
              });
              status.textContent = results.length ? 'Choose a player to continue.' : 'No players found.';
              success({results,pagination:data.pagination});
            })
            .catch(error => {
              if (error.name === 'AbortError' || current !== sequence) return;
              status.textContent = 'Unable to search players. Please try again, or use the full search form.';
              form.querySelector('[name="search"]').value = term;
              form.hidden = false;
              failure(error);
            })
            .finally(() => { if (current === sequence) picker.removeAttribute('aria-busy'); });
          return {abort() { controller.abort(); if (current === sequence) { ++sequence; picker.removeAttribute('aria-busy'); } }};
        },
        processResults:data => data,
      },
    });
    $(picker).on('select2:select', event => {
      const target = urls.get(String(event.params.data.id));
      if (target) window.location.assign(target);
    });
    $(picker).on('select2:close', () => {
      ++sequence; pending?.abort(); picker.removeAttribute('aria-busy');
    });
    $(picker).on('select2:open', () => {
      $('.select2-container--open .select2-search__field').off('input.plusPlayerPicker').on('input.plusPlayerPicker', function () {
        ++sequence; pending?.abort(); picker.removeAttribute('aria-busy');
        if ([...this.value.trim()].length < 3) status.textContent = 'Type at least 3 characters to search.';
      });
    });
    form.hidden = true; wrapper.hidden = false;
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, {once:true});
  else boot();
})();
