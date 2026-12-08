'use strict';

// Dev UI: privilege parents. Every text from the database goes in with
// textContent, never as HTML.
(() => {
  const csrf = document.querySelector('meta[name="devui-csrf"]').content;
  const out = document.getElementById('out');
  const q = document.getElementById('q');
  const count = document.getElementById('count');
  const status = document.getElementById('status');
  const saveBtn = document.getElementById('save');
  const discardBtn = document.getElementById('discard');

  let state = null; // the server's answer
  let saved = {}; // page => {parent, why}, as the file holds it
  let draft = {}; // the same, with this page's changes
  let byPage = {}; // page => {item, resource}
  let filter = '';

  const el = (tag, props = {}, ...kids) => {
    const node = document.createElement(tag);
    Object.entries(props).forEach(([k, v]) => {
      if (k === 'class') node.className = v;
      else if (k === 'text') node.textContent = v;
      else if (k.startsWith('data-') || k.startsWith('aria-')) node.setAttribute(k, v);
      else node[k] = v;
    });
    kids.flat().forEach(kid => kid && node.append(kid));
    return node;
  };
  const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
  const nameOf = page => (page && byPage[page] ? byPage[page].item.name : 'no parent');
  const parentOf = page => (page in draft ? draft[page].parent : byPage[page]?.item.ruleParent ?? null);
  const changedPages = () => [...new Set([...Object.keys(draft), ...Object.keys(saved)])].filter(p => !same(draft[p], saved[p]));
  const missingWhy = () => Object.keys(draft).filter(p => !same(draft[p], saved[p]) && !draft[p].why.trim());

  function load(data) {
    state = data;
    byPage = {};
    saved = {};
    data.resources.forEach(r => r.items.forEach(item => {
      byPage[item.page] ??= { item, resource: r };
    }));
    // From the file itself, not from the rows: an entry for a page this database lacks stays.
    Object.entries(data.exceptions || {}).forEach(([page, entry]) => {
      saved[page] = { parent: entry.parent, why: entry.why };
    });
    draft = structuredClone(saved);
    render();
    sync();
  }

  function say(message, bad = false, list = []) {
    status.className = 'status' + (bad ? ' bad' : '');
    status.replaceChildren(message, list.length ? el('ul', {}, list.map(t => el('li', { text: t }))) : '');
  }

  function sync() {
    const changed = changedPages().length;
    saveBtn.textContent = changed ? `Save ${changed} ${changed === 1 ? 'change' : 'changes'}` : 'Save';
    saveBtn.disabled = changed === 0;
    discardBtn.disabled = changed === 0;
  }

  function matches(item, resource) {
    const words = q.value.toLowerCase().split(/\s+/).filter(Boolean);
    const hay = [item.name, item.page, resource.name, resource.module, nameOf(parentOf(item.page))].join(' ').toLowerCase();
    if (!words.every(w => hay.includes(w))) return false;
    if (filter === 'hand') return item.page in draft;
    if (filter === 'changed') return !same(draft[item.page], saved[item.page]);
    return true;
  }

  function row(item, resource) {
    const changed = !same(draft[item.page], saved[item.page]);
    const hand = item.page in draft;
    const select = el('select', { 'aria-label': `Parent of ${item.name}` },
      el('option', { value: '', text: 'no parent' }),
      resource.items.filter(o => o.page !== item.page).map(o => el('option', { value: o.page, text: o.name })));
    select.value = parentOf(item.page) ?? '';
    const oops = el('span', { class: 'oops', hidden: true });
    const side = el('div', { class: 'side' }, select);
    if (hand) {
      const why = el('input', {
        type: 'text', maxLength: 500, value: draft[item.page].why,
        placeholder: 'Why? Reviewers read this', 'aria-label': `Why ${item.name} is set by hand`,
      });
      why.classList.toggle('missing', changed && !why.value.trim());
      why.addEventListener('input', () => {
        draft[item.page].why = why.value;
        why.classList.toggle('missing', !why.value.trim());
        li.classList.toggle('changed', !same(draft[item.page], saved[item.page]));
        sync();
      });
      side.append(why);
    }
    side.append(oops);

    const tags = [];
    if (item.mode !== 'always') tags.push(el('span', { class: 'tag', text: `${item.mode.toUpperCase()} only` }));
    if (hand) tags.push(el('span', { class: 'tag hand', text: 'set by hand' }));
    const was = changed ? el('span', { class: 'was', text: ` was: ${nameOf(item.page in saved ? saved[item.page].parent : item.ruleParent)}` }) : '';
    const nm = el('div', { class: 'nm' }, el('b', { text: item.name }), tags, was, el('span', { class: 'pg', text: item.page }));
    nm.style.setProperty('--d', String(item.depth));
    const li = el('li', { class: changed ? 'changed' : '', 'data-page': item.page }, nm, side);

    select.addEventListener('change', () => {
      const value = select.value || null;
      for (let p = value, n = 0; p && n < 100; p = parentOf(p), n++) {
        if (p === item.page) {
          oops.textContent = `${nameOf(value)} already sits under ${item.name}, so it cannot be its parent.`;
          oops.hidden = false;
          select.value = parentOf(item.page) ?? '';
          return;
        }
      }
      status.replaceChildren();
      if (value === item.ruleParent) delete draft[item.page];
      else draft[item.page] = { parent: value, why: draft[item.page]?.why ?? saved[item.page]?.why ?? '' };
      render();
      sync();
      const again = [...out.querySelectorAll('li[data-page]')].find(n => n.dataset.page === item.page);
      (again?.querySelector('input') ?? again?.querySelector('select'))?.focus();
    });
    return li;
  }

  function render() {
    const modules = new Map();
    let shown = 0;
    let total = 0;
    state.resources.forEach(r => {
      const items = r.items.filter(i => matches(i, r));
      total += r.items.length;
      shown += items.length;
      if (!items.length) return;
      if (!modules.has(r.module)) modules.set(r.module, []);
      modules.get(r.module).push(el('section', { class: 'res' },
        el('h3', {}, r.name, el('small', { text: r.id })),
        el('ul', {}, items.map(i => row(i, r)))));
    });
    count.textContent = `${shown} of ${total}`;
    const parts = [];
    modules.forEach((sections, module) => parts.push(el('h2', { text: module }), ...sections));
    out.replaceChildren(...(parts.length ? parts : [el('p', { class: 'empty', text: 'Nothing matches.' })]));
  }

  async function save() {
    const missing = missingWhy();
    if (missing.length) {
      say('Give the reason for each change first:', true, missing.map(nameOf));
      return;
    }
    saveBtn.disabled = true;
    // No edits while saving: the answer replaces the page's state.
    out.inert = true;
    discardBtn.disabled = true;
    try {
      const res = await fetch('/api/parents', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-DevUI-CSRF': csrf },
        body: JSON.stringify({ base: state.hash, exceptions: draft }),
      });
      const body = await res.json();
      if (!res.ok) {
        say(body.error || 'Nothing was saved.', true, body.problems || []);
        sync();
        return;
      }
      const n = changedPages().length;
      load(body);
      say(`Saved ${n} ${n === 1 ? 'change' : 'changes'} to ${body.file}. Commit that file to share it. `
        + 'To use it in your database: php bin/setup/update-privileges.php');
    } catch {
      // The server is gone, or it answered with an error page instead of JSON.
      say('Could not save. Check the terminal running composer dev-ui.', true);
      sync();
    } finally {
      out.inert = false;
    }
  }

  document.querySelectorAll('.chip').forEach(chip => chip.addEventListener('click', () => {
    filter = chip.dataset.f;
    document.querySelectorAll('.chip').forEach(c => c.setAttribute('aria-pressed', String(c === chip)));
    render();
  }));
  q.addEventListener('input', render);
  saveBtn.addEventListener('click', save);
  discardBtn.addEventListener('click', () => {
    draft = structuredClone(saved);
    status.replaceChildren();
    render();
    sync();
  });
  window.addEventListener('beforeunload', e => {
    if (changedPages().length) e.preventDefault();
  });

  fetch('/api/privileges')
    .then(res => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
    .then(data => {
      load(data);
      if (data.fileError) say(`${data.file} could not be read: ${data.fileError}`, true);
      else if (data.problems.length) say(`${data.file} has entries that cannot be used:`, true, data.problems);
    })
    .catch(() => say('Could not load the privileges. Check the terminal running composer dev-ui.', true));
})();
