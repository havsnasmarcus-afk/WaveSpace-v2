// Stories page (SPEC US7): stories from Writy, fetched by OUR backend (api/stories.php) – the browser never calls Writy.
import { api, ApiError } from './api.js';
import { initNav } from './nav.js';
import { $, esc, fmtDate } from './ui.js';

const time = (iso) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });

async function load() {
  const list = $('#stories');
  list.setAttribute('aria-busy', 'true');
  $('#notice').innerHTML = '';
  // beaches are only used to label stories; the page still works if they fail
  const [res, beaches] = await Promise.allSettled([api.stories(12), api.locations()]);
  const beachName = new Map(beaches.status === 'fulfilled' ? beaches.value.map((b) => [b.id, b.name]) : []);
  list.setAttribute('aria-busy', 'false');

  if (res.status === 'rejected') {
    const err = res.reason;
    const notConnected = err instanceof ApiError && /not connected/i.test(err.message);
    list.innerHTML = `<div class="card p-6 sm:col-span-2 lg:col-span-3">
      <p class="display text-lg">${notConnected ? 'Stories are coming soon' : 'Writy is not answering right now'}</p>
      <p class="mt-2 text-sm text-muted">${notConnected
        ? 'The connection to Writy has not been switched on yet.'
        : 'Writy may be waking up – this can take up to a minute. Your lockers are not affected.'}</p>
      ${notConnected ? '' : '<button id="retry" class="btn btn-ocean mt-4" type="button">Try again</button>'}</div>`;
    $('#retry')?.addEventListener('click', load);
    return;
  }

  const { stories, stale, fetched_at: fetchedAt } = res.value;
  if (stale) {
    $('#notice').innerHTML = `<p class="rounded-xl px-4 py-3 text-sm" style="background:var(--pill)">
      Writy is not answering right now, so these are the stories we saved at ${esc(time(fetchedAt))}.
      <button id="retry" class="link font-bold" type="button">Try again</button></p>`;
    $('#retry').addEventListener('click', load);
  }
  if (!stories.length) {
    list.innerHTML = '<div class="card p-6 sm:col-span-2 lg:col-span-3"><p class="display text-lg">No stories yet</p><p class="mt-2 text-sm text-muted">Be the first to write about your session on Writy.</p></div>';
    return;
  }
  list.innerHTML = stories.map((s) => `
    <article class="card flex flex-col p-6">
      ${s.beach_id && beachName.has(s.beach_id) ? `<span class="self-start rounded-full px-3 py-1 text-xs font-bold" style="background:var(--mist)">${esc(beachName.get(s.beach_id))}</span>` : ''}
      <h2 class="display mt-3 text-xl leading-tight">${esc(s.title)}</h2>
      <p class="mt-1 text-sm text-muted">${esc(s.author)}${s.created_at ? ` · ${esc(fmtDate(s.created_at))}` : ''}</p>
      <p class="mt-3 flex-1 text-[0.97rem]">${esc(s.excerpt)}</p>
      ${s.url ? `<a class="link mt-4 self-start font-bold" href="${esc(s.url)}" target="_blank" rel="noopener">Read on Writy<span class="sr-only"> – ${esc(s.title)}</span> →</a>` : ''}
    </article>`).join('');
}

initNav();
load();
