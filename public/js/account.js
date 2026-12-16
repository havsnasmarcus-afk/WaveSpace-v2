// My locker: status, current access code, subscription controls and help (SPEC 3.3 / 3.4),
// open/close the locker (US8) and the "How was your session?" reflection that can go to Writy (US9).
import { api, ApiError } from './api.js';
import { initNav } from './nav.js';
import { openAuth } from './auth.js';
import { SIZE_INFO, termLabel, HELP_TOPICS } from './catalog.js';
import { $, esc, money, fmtDate, toast, renderErrors, withBusy, formatCardInput, formatExpiryInput } from './ui.js';

const root = $('#locker');
const query = new URLSearchParams(location.search);
const state = { user: null, subs: [], payments: [], writyMock: false, editor: null,
  // "Update in WaveSpace" (US10): Writy sends the owner here with ?update=<id> to confirm or reject
  pendingUpdate: Number(query.get('update')) || null, update: null,
  currentId: Number(query.get('sub')) || null };
const autoChecked = new Set(); // reflections already re-checked with Writy during this page view
let billingSubId = null;

const current = () => state.subs.find((s) => s.id === state.currentId) || state.subs[0];
const STATUS_LABEL = { active: 'Active', revoked: 'Revoked', ended: 'Ended' };

function loggedOut() {
  state.subs = [];
  root.innerHTML = `
    <h1 class="display text-[2.2rem] sm:text-5xl">My locker</h1>
    <div class="card mt-8 p-8 text-center">
      <p class="display text-xl">Log in to see your locker</p>
      <p class="mx-auto mt-2 max-w-md text-muted">Your access code and subscription live here once you are signed in.</p>
      <button id="login-btn" class="btn btn-ocean mt-5">Log in / Register</button>
    </div>`;
  $('#login-btn').addEventListener('click', () => openAuth());
}

function empty() {
  root.innerHTML = `
    <h1 class="display text-[2.2rem] sm:text-5xl">My locker</h1>
    <div class="card mt-8 p-8 text-center">
      <p class="display text-xl">No locker yet</p>
      <p class="mx-auto mt-2 max-w-md text-muted">Pick a beach on the map and your access code will show up here.</p>
      <a href="index.html" class="btn btn-coral mt-5">Find a beach</a>
    </div>`;
}


// ---- Surf sessions + reflections (US8 / US9) -------------------------------------------------
const fmtTime = (iso) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
const fmtWhen = (iso) => `${new Date(iso).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })}, ${fmtTime(iso)}`;
function duration(a, b) {
  const min = Math.max(0, Math.round((new Date(b) - new Date(a)) / 60000));
  return min < 60 ? `${min} min` : `${Math.floor(min / 60)} h ${String(min % 60).padStart(2, '0')} min`;
}
const counts = (text) => {
  const t = text.trim();
  const words = t ? t.split(/\s+/).length : 0;
  return `${words} ${words === 1 ? 'word' : 'words'} · ${text.length} ${text.length === 1 ? 'character' : 'characters'}`;
};
const WRITY_STATUS = { imported: 'In Writy', sent: 'Not confirmed by Writy', not_sent: 'Saved in WaveSpace' };

function sessionPanel(s) {
  if (s.status !== 'active') return '';
  const o = s.open_session;
  return o
    ? `<div class="session-open mt-5 p-4" aria-live="polite">
         <p class="flex items-center gap-2.5 font-bold"><span class="pulse" aria-hidden="true"></span>Locker #${esc(s.locker)} is open</p>
         <p class="mt-1 text-[0.95rem] text-muted">Opened ${esc(fmtWhen(o.opened_at))}. Enjoy the waves!</p>
         <button id="close-locker" class="btn btn-ocean mt-3 w-full sm:w-auto">Close locker – I've finished surfing</button>
       </div>`
    : `<div class="mt-5" aria-live="polite">
         <button id="open-locker" class="btn btn-coral w-full sm:w-auto">Open locker</button>
         <p class="mt-2 text-[0.9rem] text-muted">Simulated: unlocks Locker #${esc(s.locker)} and starts your surf session.</p>
       </div>`;
}

function editorHtml(s) {
  const e = state.editor;
  if (!e || e.subId !== s.id) return '';
  const target = state.writyMock ? 'Writy (demo stand-in)' : 'Writy';
  return `
    <section class="writy mt-6" aria-labelledby="refl-h">
      <div class="writing-paper">
        <h2 id="refl-h">How was your session?</h2>
        <p class="w-muted">${esc(s.location)} · ${esc(e.when)}. Write it down while it is fresh – or skip, it's optional.</p>
        <form id="refl-form" class="grid gap-2 mt-2" novalidate>
          <div id="refl-errors" aria-live="assertive"></div>
          ${e.note ? `<p class="w-note" role="status">${esc(e.note)}</p>` : ''}
          <label for="refl-title">Title</label>
          <input id="refl-title" name="title" class="w-title" maxlength="200" placeholder="Give your session a title" value="${esc(e.title)}" required>
          <label for="refl-body" class="mt-2">Your story</label>
          <textarea id="refl-body" name="body" class="w-body" maxlength="20000" placeholder="Start writing here…" required>${esc(e.body)}</textarea>
          <p class="writing-counts" id="refl-counts" aria-live="polite">${counts(e.body)}</p>
          <div class="writing-actions">
            <button type="button" id="refl-skip" class="button-quiet">Skip</button>
            <button type="submit" id="refl-save" class="button button-outline" value="save">Save</button>
            <button type="submit" id="refl-writy" class="button" value="send_to_writy">Save to ${esc(target)}</button>
          </div>
          <p class="w-muted text-[0.85rem]">"Save" keeps it in WaveSpace only. "Save to Writy" saves it here first, then opens Writy where you can keep writing. Edits made in Writy stay in Writy.</p>
        </form>
      </div>
    </section>`;
}

function sessionsHtml(s) {
  const list = s.sessions || [];
  if (!list.length) return '';
  return `
    <section class="card mt-6" aria-labelledby="ses-h">
      <h2 id="ses-h" class="display p-6 pb-2 text-xl">Surf sessions</h2>
      <p class="px-6 text-[0.95rem] text-muted">Every time you opened Locker #${esc(s.locker)}, with what you wrote afterwards.</p>
      <ul class="mt-3">${list.map((x) => {
        const r = x.reflection;
        const time = x.is_open
          ? `<span class="font-semibold" style="color:#2f8a4b">Open now</span> · since ${esc(fmtTime(x.opened_at))}`
          : `${esc(fmtTime(x.opened_at))}–${esc(fmtTime(x.closed_at))} · ${duration(x.opened_at, x.closed_at)}`;
        let actions = '';
        if (!x.is_open && !r) {
          actions = `<button class="link text-[0.95rem]" data-write="${x.id}">Write a reflection</button>`;
        } else if (r && r.writy_status === 'imported') {
          actions = r.continue_url ? `<a class="writy-link" href="${esc(r.continue_url)}">Continue writing in Writy →</a>` : '';
        } else if (r && r.writy_status === 'sent') {
          // Writy fetched it but never confirmed the import (e.g. its save failed): the way forward is a FRESH transfer
          actions = `<button class="link text-[0.95rem]" data-check="${r.id}">Check Writy again</button>
                     <button class="writy-link" data-send="${x.id}" style="background:none;border:0;padding:0;font:inherit;cursor:pointer">Save to Writy again →</button>
                     <button class="link text-[0.95rem]" data-write="${x.id}">Edit</button>`;
        } else if (r) {
          actions = `<button class="link text-[0.95rem]" data-write="${x.id}">Edit</button>
                     <button class="writy-link" data-send="${x.id}" style="background:none;border:0;padding:0;font:inherit;cursor:pointer">Save to Writy →</button>`;
        }
        return `<li class="session-row px-6 py-4">
          <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <p class="font-semibold">${esc(new Date(x.opened_at).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }))}</p>
            <p class="text-[0.93rem] text-muted">${time}</p>
          </div>
          ${r ? `<div class="mt-2">
              <p class="font-semibold">${esc(r.title)} <span class="writy-chip ml-1">${esc(WRITY_STATUS[r.writy_status] || '')}</span></p>
              <p class="mt-1 text-[0.95rem] text-muted" style="display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">${esc(r.body)}</p>
            </div>` : ''}
          ${actions ? `<div class="mt-2 flex flex-wrap gap-x-5 gap-y-1">${actions}</div>` : ''}
        </li>`;
      }).join('')}</ul>
    </section>`;
}

// ---- "Update in WaveSpace" (US10) --------------------------------------------------------------
const UPDATE_STATUS = {
  applied: 'Updated. Your reflection in WaveSpace now has the text from Writy.',
  rejected: 'You kept your current version. Nothing was changed.',
  conflict: 'Not updated: this reflection changed in WaveSpace after Writy read it. Send the update again from Writy.',
  expired: 'This update request has expired. Send it again from Writy.',
  superseded: 'A newer update from Writy replaced this one.',
};

function backToWrityUrl(u) {
  if (!u.return_url) return null;
  try {
    const url = new URL(u.return_url);
    if (!/^https?:$/.test(url.protocol)) return null;
    url.searchParams.set('wavespace_update', String(u.update.update_id));
    return url.href;
  } catch { return null; }
}

function updateHtml() {
  const u = state.update;
  if (!u) return '';
  if (u.error) {
    return `<section class="card mt-6 p-6" role="alert"><h2 class="display text-xl">Update from Writy</h2>
      <p class="mt-2 text-muted">${esc(u.error)}</p></section>`;
  }
  const waiting = u.update.status === 'awaiting_confirmation';
  const back = backToWrityUrl(u);
  const col = (label, t) => `<div class="rounded-xl p-4" style="background:var(--cream);border:1px solid var(--line)">
      <p class="text-[0.9rem] font-semibold text-muted">${label}</p>
      <p class="mt-1 font-bold">${esc(t.title)}</p>
      <p class="mt-1 whitespace-pre-wrap text-[0.95rem]" style="overflow-wrap:anywhere;max-height:16rem;overflow:auto">${esc(t.body)}</p></div>`;
  return `
    <section class="card mt-6 p-6" aria-labelledby="upd-h" aria-live="polite">
      <h2 id="upd-h" class="display text-xl">Update from Writy</h2>
      <p class="mt-1 text-[0.95rem] text-muted">Your reflection from ${esc(u.beach)}, ${esc(fmtWhen(u.session_opened_at))}.
        ${waiting ? 'Writy asks to replace it with the text you wrote there. Nothing changes unless you confirm.' : ''}</p>
      <div class="mt-4 grid gap-4 md:grid-cols-2">${col('Now in WaveSpace', u.current)}${col('From Writy', u.proposed)}</div>
      ${waiting
        ? `<div class="mt-4 flex flex-wrap gap-3">
             <button id="upd-apply" class="btn btn-ocean w-full sm:w-auto">Update in WaveSpace</button>
             <button id="upd-reject" class="btn btn-outline w-full sm:w-auto">Keep current version</button></div>`
        : `<p class="mt-4 font-semibold" role="status">${esc(UPDATE_STATUS[u.update.status] || u.update.status)}</p>`}
      ${back && !waiting ? `<a class="btn btn-outline mt-4" href="${esc(back)}">Back to Writy</a>` : ''}
    </section>`;
}

async function openUpdate() {
  const id = state.pendingUpdate;
  state.pendingUpdate = null;
  try {
    state.update = await api.reflection('update_preview', { update_id: id });
    state.currentId = state.update.subscription_id;
  } catch (err) {
    state.update = { error: err instanceof ApiError ? err.message : 'Could not load the update.' };
  }
  render();
  $('#upd-h')?.scrollIntoView({ block: 'start', behavior: 'smooth' });
}

async function decideUpdate(btn, decision) {
  root.querySelectorAll('#upd-apply, #upd-reject').forEach((b) => { b.disabled = true; });
  await withBusy(btn, async () => {
    try {
      const res = await api.reflection('update_decide', { update_id: state.update.update.update_id, decision });
      state.update.update = res.update;
      toast(res.message, res.update.status === 'applied' || res.update.status === 'rejected' ? 'success' : 'error');
      await load();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Unexpected error.', 'error');
      root.querySelectorAll('#upd-apply, #upd-reject').forEach((b) => { b.disabled = false; });
    }
  });
}

// The surfer may stay in Writy after importing, so reflections that were sent but not confirmed yet are re-checked
// quietly (server-side) when this page loads.
async function quietWrityChecks() {
  const sent = state.subs.flatMap((s) => (s.sessions || []).map((x) => x.reflection))
    .filter((r) => r && r.writy_status === 'sent' && !autoChecked.has(r.id));
  let changed = false;
  for (const r of sent) {
    autoChecked.add(r.id);
    try {
      const res = await api.reflection('check_writy', { reflection_id: r.id });
      if (res.status === 'imported') changed = true;
    } catch { /* Writy asleep: the "Check Writy again" link stays */ }
  }
  if (changed) await load();
}

function openEditor(s, sessionId, note = '') {
  const x = (s.sessions || []).find((y) => y.id === sessionId);
  if (!x) return;
  state.editor = { subId: s.id, sessionId, title: x.reflection?.title || '', body: x.reflection?.body || '',
    when: fmtWhen(x.opened_at), errors: [], note };
  render();
  $('#refl-title')?.focus();
}

function bindSessions(s) {
  $('#open-locker')?.addEventListener('click', (e) => lockerAction(e.currentTarget, 'open', s));
  $('#close-locker')?.addEventListener('click', (e) => lockerAction(e.currentTarget, 'close', s));
  root.querySelectorAll('[data-write]').forEach((b) => b.addEventListener('click', () => openEditor(s, Number(b.dataset.write))));
  root.querySelectorAll('[data-send]').forEach((b) => b.addEventListener('click', () => {
    const x = s.sessions.find((y) => y.id === Number(b.dataset.send));
    saveReflection(b, 'send_to_writy', { session_id: x.id, title: x.reflection.title, body: x.reflection.body });
  }));
  root.querySelectorAll('[data-check]').forEach((b) => b.addEventListener('click', () => checkWrity(Number(b.dataset.check), b)));

  const form = $('#refl-form');
  if (!form) return;
  renderErrors($('#refl-errors'), state.editor.errors);
  const sync = () => {
    state.editor.title = $('#refl-title').value;
    state.editor.body = $('#refl-body').value;
    $('#refl-counts').textContent = counts(state.editor.body);
    if (state.editor.errors.length) { state.editor.errors = []; renderErrors($('#refl-errors'), []); }
  };
  $('#refl-title').addEventListener('input', sync);
  $('#refl-body').addEventListener('input', sync);
  $('#refl-skip').addEventListener('click', () => { state.editor = null; render(); toast('No problem – you can write it later from "Surf sessions".'); });
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    sync();
    const action = e.submitter?.value || 'save';
    const errors = [];
    if (!state.editor.title.trim()) errors.push('Give your reflection a title.');
    if (!state.editor.body.trim()) errors.push('Write something about your session.');
    if (errors.length) { state.editor.errors = errors; return renderErrors($('#refl-errors'), errors); }
    saveReflection(e.submitter, action, { session_id: state.editor.sessionId, title: state.editor.title, body: state.editor.body });
  });
}

async function lockerAction(btn, action, s) {
  await withBusy(btn, async () => {
    try {
      const res = await api.lockerSession(action, s.id);
      toast(res.message);
      await load();
      // right after closing: ask "How was your session?" (only if it has no reflection yet)
      if (action === 'close' && res.changed) {
        const sub = state.subs.find((x) => x.id === s.id);
        const x = sub?.sessions.find((y) => y.id === res.session.id);
        if (x && !x.reflection) openEditor(sub, x.id);
      }
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Unexpected error.', 'error');
      await load();
    }
  });
}

async function saveReflection(btn, action, payload) {
  // both buttons stay disabled while saving, so a double click cannot send twice
  const others = [...root.querySelectorAll('#refl-form button')].filter((b) => b !== btn);
  others.forEach((b) => { b.disabled = true; });
  await withBusy(btn, async () => {
    try {
      const res = await api.reflection(action, payload);
      if (res.redirect_url) {
        toast(res.message);
        location.href = res.redirect_url; // to Writy's import page; Writy sends the user back to account.html
        return;
      }
      state.editor = null;
      toast(res.continue_url ? 'This reflection is already in Writy – continue writing it there.' : res.message);
      await load();
    } catch (err) {
      const msgs = err instanceof ApiError ? err.messages : ['Unexpected error.'];
      if (err instanceof ApiError && err.status === 503) {
        // Writy is asleep: the reflection IS saved in WaveSpace – keep the editor open with a friendly note
        if (state.editor) { state.editor.errors = []; state.editor.note = err.message; }
        await load();
        if (!state.editor) toast(err.message, 'error');
      } else if (state.editor) {
        state.editor.errors = msgs;
        renderErrors($('#refl-errors'), msgs);
        $('#refl-errors')?.scrollIntoView({ block: 'center', behavior: 'smooth' });
      } else {
        toast(msgs[0], 'error');
      }
    } finally {
      others.forEach((b) => { b.disabled = false; });
    }
  });
}

async function checkWrity(reflectionId, btn = null) {
  const run = async () => {
    try {
      const res = await api.reflection('check_writy', { reflection_id: reflectionId });
      toast(res.status === 'imported'
        ? 'Your reflection is in Writy. Use "Continue writing in Writy →" to keep going.'
        : 'Writy has not confirmed the import yet. You can try "Save to Writy" again.', res.status === 'imported' ? 'success' : 'error');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Unexpected error.', 'error');
    }
    await load();
  };
  return btn ? withBusy(btn, run) : run();
}

function render() {
  const s = current();
  if (!s) return empty();
  const active = s.status === 'active';
  const picker = state.subs.length > 1 ? `
    <div class="mt-6 flex flex-wrap gap-2" role="tablist" aria-label="Your lockers">
      ${state.subs.map((x) => `<button type="button" class="tab" data-sub="${x.id}" ${x.id === s.id ? 'aria-current="page"' : ''}>
        ${esc(x.location)} #${esc(x.locker)}${x.status === 'active' ? '' : ` · ${STATUS_LABEL[x.status] || x.status}`}</button>`).join('')}
    </div>` : '';
  const digits = active && s.pin ? [...s.pin].map((d) => `<span>${esc(d)}</span>`).join('') : '';
  const renewLine = active
    ? (s.auto_renew ? `Renews on ${fmtDate(s.renewal_date)}` : `Cancelled · access ends on ${fmtDate(s.renewal_date)}`)
    : `Started ${fmtDate(s.start_date)}`;

  root.innerHTML = `
    <h1 class="display text-[2.2rem] sm:text-5xl">My locker</h1>
    ${picker}
    <div class="mt-8 grid gap-6 md:grid-cols-2">
      <section class="card p-6" aria-labelledby="st-h">
        <p id="st-h" class="text-[0.95rem] text-muted">Status</p>
        <p class="mt-1 flex items-center gap-2.5 text-[1.45rem] font-bold"><span class="dot" data-s="${esc(s.status)}"></span>${esc(STATUS_LABEL[s.status] || s.status)}</p>
        <p class="mt-4">${esc(s.location)}, ${esc(s.region)} — Locker #${esc(s.locker)}</p>
        <p class="mt-1">${esc(SIZE_INFO[s.size]?.label || s.size)} · ${termLabel(s.term_months)}</p>
        <p class="mt-1 text-muted">${renewLine}</p>
        ${sessionPanel(s)}
      </section>
      <section class="rounded-2xl p-6 text-white" style="background:var(--ocean)" aria-labelledby="code-h">
        <p id="code-h" class="text-[0.95rem]" style="color:#d6e8ef">Current access code</p>
        ${active
          ? `<div class="code-digits mt-3" aria-label="Access code ${esc(s.pin.split('').join(' '))}">${digits}</div>
             <button id="new-code" class="link mt-4 text-[0.95rem]" style="color:#e8f3f7">Generate new code</button>`
          : `<p class="mt-4 text-lg font-bold">Code disabled</p>
             <p class="mt-1 text-[0.95rem]" style="color:#d6e8ef">This locker is no longer active.</p>`}
      </section>
    </div>
    ${updateHtml()}
    ${editorHtml(s)}
    ${sessionsHtml(s)}

    <section class="card mt-6 p-6" aria-labelledby="sub-h">
      <h2 id="sub-h" class="display text-xl">Subscription</h2>
      ${active ? `
        <p class="mt-2 text-[0.97rem] text-muted">${money(s.amount_cents)} every ${termLabel(s.term_months).replace(/^1 /, '')} · card •••• ${esc(s.card_last4)}</p>
        <div class="mt-4 flex flex-wrap gap-3">
          <button id="renew" class="btn btn-ocean">Renew</button>
          ${s.auto_renew
            ? '<button id="cancel" class="btn btn-outline">Cancel subscription</button>'
            : '<button class="btn btn-outline" disabled>Cancelled</button>'}
          <button id="card" class="btn btn-outline">Update billing method</button>
          <button id="fail" class="btn btn-outline" title="Demo control: revokes the code and frees the locker, as if a renewal payment failed">Simulate failed payment</button>
        </div>`
      : `<p class="mt-2 text-muted">This subscription is not active. <a class="link" href="index.html">Book a new locker</a></p>`}
    </section>

    <section class="card mt-6 p-6" aria-labelledby="help-h">
      <h2 id="help-h" class="display text-xl">Need help?</h2>
      <form id="help" class="mt-4 space-y-3" novalidate>
        <div id="help-errors"></div>
        <select class="input" name="topic" aria-label="Topic">${HELP_TOPICS.map((t) => `<option>${esc(t)}</option>`).join('')}</select>
        <textarea class="input" name="message" placeholder="Tell us what's going on" aria-label="Message" maxlength="2000"></textarea>
        <button id="help-send" class="btn btn-coral">Send request</button>
      </form>
    </section>

    ${state.payments.length ? `
    <section class="card mt-6 overflow-hidden" aria-labelledby="pay-h">
      <h2 id="pay-h" class="display p-6 pb-3 text-xl">Payment history</h2>
      <div class="overflow-x-auto"><table class="w-full text-[0.95rem]">
        <thead class="text-left text-muted"><tr><th class="px-6 py-2 font-normal">Date</th><th class="py-2 font-normal">Beach</th><th class="py-2 font-normal">Amount</th><th class="px-6 py-2 font-normal">Status</th></tr></thead>
        <tbody>${state.payments.map((p) => `
          <tr class="border-t" style="border-color:var(--line)"><td class="whitespace-nowrap px-6 py-2.5">${fmtDate(p.created_at)}</td><td>${esc(p.location)}</td>
          <td>${money(p.amount_cents)}</td><td class="px-6 font-semibold" style="color:${p.status === 'paid' ? 'var(--ocean)' : '#b3402a'}">${p.status === 'paid' ? 'Paid' : 'Failed'}</td></tr>`).join('')}
        </tbody></table></div>
    </section>` : ''}`;

  bind(s);
}

function bind(s) {
  root.querySelectorAll('[data-sub]').forEach((b) => b.addEventListener('click', () => { state.currentId = Number(b.dataset.sub); render(); }));
  bindSessions(s);
  $('#upd-apply')?.addEventListener('click', (e) => decideUpdate(e.currentTarget, 'apply'));
  $('#upd-reject')?.addEventListener('click', (e) => decideUpdate(e.currentTarget, 'reject'));
  $('#new-code')?.addEventListener('click', (e) => act(e.currentTarget, { action: 'new_code', subscription_id: s.id }));
  $('#renew')?.addEventListener('click', (e) => act(e.currentTarget, { action: 'renew', subscription_id: s.id }));
  // SPEC 3.4: cancelling is one click; access stays until the end of the paid period (and "Renew" undoes it)
  $('#cancel')?.addEventListener('click', (e) => act(e.currentTarget, { action: 'cancel_renewal', subscription_id: s.id }));
  $('#fail')?.addEventListener('click', (e) => {
    if (!confirm('Simulate a failed payment? Your code will be revoked and the locker released immediately.')) return;
    act(e.currentTarget, { action: 'simulate_failure', subscription_id: s.id });
  });
  $('#card')?.addEventListener('click', () => {
    billingSubId = s.id;
    $('#billing-form').reset();
    renderErrors($('#billing-errors'), []);
    $('#billing').showModal();
  });
  $('#help').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = Object.fromEntries(new FormData(e.currentTarget));
    if (!String(f.message).trim()) return renderErrors($('#help-errors'), ['Please tell us what is going on.']);
    await withBusy($('#help-send'), async () => {
      try {
        const res = await api.manage({ action: 'support', subscription_id: s.id, topic: f.topic, message: f.message });
        toast(res.message);
        e.currentTarget.reset();
        renderErrors($('#help-errors'), []);
      } catch (err) {
        renderErrors($('#help-errors'), err instanceof ApiError ? err.messages : ['Unexpected error.']);
      }
    });
  });
}

async function act(btn, payload) {
  await withBusy(btn, async () => {
    try {
      const res = await api.manage(payload);
      toast(res.message);
      await load();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Unexpected error.', 'error');
    }
  });
}

async function load() {
  try {
    const data = await api.mySubscriptions();
    state.user = data.user;
    state.subs = data.subscriptions;
    state.payments = data.payments;
    state.writyMock = !!data.writy_mock;
    render();
    if (state.pendingUpdate) openUpdate();
    else quietWrityChecks();
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) return loggedOut();
    root.innerHTML = `<h1 class="display text-[2.2rem] sm:text-5xl">My locker</h1>
      <div class="card mt-8 p-6"><p class="display text-lg">We could not load your locker</p>
      <p class="mt-2 text-sm text-muted">${(err instanceof ApiError ? err.messages : ['Unexpected error.']).map(esc).join('<br>')}</p>
      <button class="btn btn-ocean mt-4" onclick="location.reload()">Try again</button></div>`;
  }
}

// Billing dialog (SPEC 3.4)
formatCardInput($('#billing-form [name=card_number]'));
formatExpiryInput($('#billing-form [name=expiry]'));
$('#billing-close').addEventListener('click', () => $('#billing').close());
$('#billing-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = Object.fromEntries(new FormData(e.currentTarget));
  await withBusy($('#billing-save'), async () => {
    try {
      const res = await api.manage({ action: 'update_card', subscription_id: billingSubId, ...f, expiry: String(f.expiry).replace(/\s/g, '') });
      $('#billing').close();
      toast(res.message);
      await load();
    } catch (err) {
      renderErrors($('#billing-errors'), err instanceof ApiError ? err.messages : ['Unexpected error.']);
    }
  });
});

async function init() {
  state.user = await initNav();
  window.addEventListener('auth:change', (e) => (e.detail ? load() : loggedOut()));
  if (new URLSearchParams(location.search).has('booked')) {
    toast('Payment successful! Your access code is ready.');
    history.replaceState(null, '', 'account.html');
  }
  if (!state.user) {
    loggedOut();
    openAuth({ message: state.pendingUpdate
      ? 'Log in to WaveSpace to review the update from Writy.'
      : 'Log in to see your locker and access code.' });
    history.replaceState(null, '', 'account.html');
    return;
  }
  // back from Writy's import page: ask Writy (server-side) whether the import really happened
  const q = new URLSearchParams(location.search);
  const back = q.get('writy') === 'check' ? Number(q.get('reflection')) : 0;
  history.replaceState(null, '', state.currentId ? `account.html?sub=${state.currentId}` : 'account.html');
  if (back) {
    await load();
    return checkWrity(back);
  }
  load();
}

init();
