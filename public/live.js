const messages = document.querySelector('#messages');
if (messages && messages.dataset.history === '0') {
  const status = document.querySelector('#delivery');
  const form = status.nextElementSibling?.matches('form') ? status.nextElementSibling : null;
  const peer = messages.dataset.peer;
  let busy = false, pending = false, live = false, socket, reconnect, sending = false, attemptedBody;
  let cursor = Number(messages.querySelector('article:last-child')?.dataset.id || 0);
  messages.scrollTop = messages.scrollHeight;

  async function refresh() {
    if (document.hidden) return;
    if (busy) { pending = true; return; }
    busy = true;
    try {
      do {
        pending = false;
        const result = await fetch('/?p=messages&id=' + peer + '&after=' + cursor, { signal: AbortSignal.timeout(8000) });
        if (result.status === 401) { location.reload(); return; }
        if (!result.ok) throw Error();
        const page = document.createElement('template');
        page.innerHTML = await result.text();
        const atEnd = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 50;
        for (const item of page.content.querySelectorAll('article[data-id]')) {
          const id = Number(item.dataset.id);
          if (id > cursor) { messages.append(item); cursor = id; }
        }
        if (atEnd) messages.scrollTop = messages.scrollHeight;
        pending ||= result.headers.get('X-Azenta-More') === '1';
        if (!status.dataset.draftError) status.textContent = live ? 'Live connection' : 'Connected · checking for updates';
      } while (pending && !document.hidden);
    } catch {
      if (!status.dataset.draftError) status.textContent = 'Connection interrupted · retrying';
    } finally {
      busy = false;
    }
  }

  function connect() {
    if (!messages.dataset.key || document.hidden || socket) return;
    const current = new WebSocket('wss://ws-' + messages.dataset.cluster + '.pusher.com/app/' + messages.dataset.key + '?protocol=7&client=js-azenta&version=1.0');
    socket = current;
    const handshake = setTimeout(() => current.close(), 10000);
    current.onmessage = async ({data}) => {
      try {
        const event = JSON.parse(data);
        if (event.event === 'pusher:connection_established') {
          const params = new URLSearchParams({action:'subscribe', recipient:peer, csrf:messages.dataset.csrf, socket:JSON.parse(event.data).socket_id});
          const result = await fetch('/', {method:'POST',body:params,signal:AbortSignal.timeout(5000)});
          if (!result.ok) throw Error();
          const {auth} = await result.json();
          if (socket === current) current.send(JSON.stringify({event:'pusher:subscribe',data:{channel:messages.dataset.channel,auth}}));
        } else if (event.event === 'pusher:ping') current.send('{"event":"pusher:pong","data":{}}');
        else if (event.event === 'pusher_internal:subscription_succeeded') {
          clearTimeout(handshake);
          live = true;
          refresh();
        } else if (event.event === 'message-saved') refresh();
        else if (event.event === 'pusher:error') current.close();
      } catch { current.close(); }
    };
    current.onclose = () => {
      clearTimeout(handshake);
      if (socket !== current) return;
      live = false;
      socket = null;
      clearTimeout(reconnect);
      reconnect = setTimeout(connect, 5000);
    };
  }

  form?.addEventListener('submit', async event => {
    event.preventDefault();
    if (sending) return;
    sending = true;
    delete status.dataset.draftError;
    const button = form.querySelector('button');
    const draft = form.elements.body;
    const body = draft.value.trim();
    if (attemptedBody !== undefined && body !== attemptedBody) {
      form.elements.nonce.value = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    }
    attemptedBody = body;
    status.textContent = 'Sending…';
    button.disabled = true;
    draft.readOnly = true;
    try {
      const response = await fetch('/', {method:'POST',body:new FormData(form),headers:{Accept:'application/json'},signal:AbortSignal.timeout(10000)});
      const result = await response.json();
      if (!response.ok) {
        status.dataset.draftError = '1';
        status.textContent = result.error || 'Could not send this message. Your draft is here.';
        return;
      }
      form.elements.nonce.value = result.nonce;
      attemptedBody = undefined;
      draft.value = '';
      status.textContent = 'Message sent';
      refresh();
    } catch {
      status.dataset.draftError = '1';
      status.textContent = 'Delivery unconfirmed. Retry to confirm your message.';
    } finally {
      sending = false;
      button.disabled = false;
      draft.readOnly = false;
    }
  });
  form?.elements.body.addEventListener('input', () => {
    if (status.dataset.draftError) delete status.dataset.draftError;
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) socket?.close();
    else { connect(); refresh(); }
  });
  setInterval(refresh, 2500);
  connect();
  refresh();
}

const activityBadges = document.querySelectorAll('.activity-count');
if (activityBadges.length) {
  let reading = false;
  async function refreshActivity() {
    if (reading || document.hidden) return;
    reading = true;
    try {
      const response = await fetch('/?p=native', { signal: AbortSignal.timeout(8000) });
      if (!response.ok) return;
      const {unread} = await response.json();
      for (const badge of activityBadges) {
        badge.hidden = !unread;
        badge.textContent = unread > 99 ? '99+' : unread;
        badge.setAttribute('aria-label', unread + ' unread');
      }
    } catch {
      // The next poll will refresh the badge.
    } finally { reading = false; }
  }
  setInterval(refreshActivity, 5000);
  document.addEventListener('visibilitychange', refreshActivity);
  refreshActivity();
}

document.querySelectorAll('[data-print]').forEach((button) => {
  button.addEventListener('click', () => window.print());
});

const businessFeed = document.querySelector('[data-business-refresh]');
if (businessFeed) {
  const {businessId, businessRefresh} = businessFeed.dataset;
  const endpoint = '/?p=business_revision&id=' + encodeURIComponent(businessId)
    + '&kind=' + encodeURIComponent(businessRefresh);
  let refreshing = false;
  async function refreshBusinessRecord() {
    if (refreshing || document.hidden) return;
    refreshing = true;
    try {
      const response = await fetch(endpoint, {signal: AbortSignal.timeout(6500)});
      if (response.status === 401 || response.status === 422) {
        location.reload();
        return;
      }
      if (!response.ok) return;
      const {revision} = await response.json();
      if (revision <= Number(businessFeed.dataset.businessRevision)) return;
      const page = await fetch(location.pathname + location.search, {signal: AbortSignal.timeout(6500)});
      if (!page.ok) return;
      const updated = new DOMParser().parseFromString(await page.text(), 'text/html');
      const next = updated.querySelector('[data-business-refresh]');
      if (!next || next.dataset.businessId !== businessId || next.dataset.businessRefresh !== businessRefresh) return;
      for (const section of document.querySelectorAll('[data-refresh-section]')) {
        const fresh = updated.querySelector('[data-refresh-section="' + section.dataset.refreshSection + '"]');
        if (fresh) section.replaceChildren(...fresh.childNodes);
      }
      businessFeed.dataset.businessRevision = next.dataset.businessRevision;
      if (businessId !== '0') {
        businessFeed.hidden = false;
        businessFeed.textContent = 'New activity loaded. Refresh the page to use updated values in an open form.';
      }
    } catch {
      // A temporary connection issue is retried on the next poll.
    } finally {
      refreshing = false;
    }
  }
  setInterval(refreshBusinessRecord, 5000);
  document.addEventListener('visibilitychange', refreshBusinessRecord);
}
(() => {
  const pickers = new WeakMap();
  function setup() {
    for (const picker of document.querySelectorAll('[data-catalog-picker]')) {
      if (pickers.has(picker)) continue;
      const label = picker.querySelector('[data-catalog-query]');
      const input = label.querySelector('input');
      const select = picker.querySelector('select');
      const status = picker.querySelector('[data-catalog-status]');
      const original = [...select.options].map(option => [option.text, option.value]);
      let timer, request;
      label.hidden = false;
      pickers.set(picker, true);
      input.addEventListener('input', () => {
        clearTimeout(timer);
        request?.abort();
        const q = input.value.trim();
        const selected = select.selectedOptions[0];
        if (!q) {
          select.replaceChildren(...original.map(([text, value]) => new Option(text, value)));
          if (selected && ![...select.options].some(option => option.value === selected.value)) select.add(selected);
          if (selected) select.value = selected.value;
          status.textContent = '';
          return;
        }
        timer = setTimeout(async () => {
          const controller = new AbortController();
          request = controller;
          try {
            const params = new URLSearchParams({p: 'business_lookup', mode: 'picker', q,
              company: picker.dataset.company, kinds: picker.dataset.kinds, job: picker.dataset.job});
            const response = await fetch('/?' + params, {signal: controller.signal});
            if (!response.ok) throw new Error('Search failed');
            const {items} = await response.json();
            if (controller.signal.aborted || input.value.trim() !== q) return;
            const current = select.selectedOptions[0];
            const placeholder = new Option('Choose a matching record', '', true, true);
            placeholder.disabled = true;
            select.replaceChildren(placeholder);
            if (original.some(([, value]) => value === '0')) select.add(new Option('None', '0'));
            for (const item of items) {
              select.add(new Option([item.name, item.sku, item.source].filter(Boolean).join(' · '), item.id));
            }
            if (current?.value && ![...select.options].some(option => option.value === current.value)) {
              select.add(new Option(current.text, current.value));
            }
            if (current?.value) select.value = current.value;
            status.textContent = items.length ? items.length + ' matches. Choose a record below.' : 'No matches.';
          } catch (error) {
            if (error.name !== 'AbortError') status.textContent = 'Could not search. Try again.';
          }
        }, 250);
      });
    }
  }
  setup();
  new MutationObserver(records => {
    if (records.some(record => [...record.addedNodes].some(node => node.nodeType === 1 &&
      (node.matches('[data-catalog-picker]') || node.querySelector('[data-catalog-picker]'))))) setup();
  }).observe(document.body, {childList: true, subtree: true});
})();
