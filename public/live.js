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

for (const picker of document.querySelectorAll('[data-quote-line-picker]')) {
  const fallback = picker.querySelector('[data-quote-line-fallback]');
  const list = picker.querySelector('[data-quote-line-list]');
  const lines = [...list.querySelectorAll('[data-quote-line]')];
  const add = picker.querySelector('[data-quote-add-line]');
  const status = picker.querySelector('[data-quote-line-status]');

  function updateAddButton() {
    add.disabled = lines.every(line => !line.hidden);
    status.textContent = add.disabled ? 'All ' + (lines.length + 1) + ' lines added.' : '';
  }

  for (const line of lines) {
    const fields = [...line.querySelectorAll('input, textarea')];
    line.hidden = !fields.some(field => field.value);
    for (const field of fields) field.disabled = line.hidden;
  }
  fallback.replaceWith(list);
  add.hidden = false;
  updateAddButton();

  add.addEventListener('click', () => {
    const line = lines.find(item => item.hidden);
    if (!line) return;
    line.hidden = false;
    line.open = true;
    const fields = line.querySelectorAll('input, textarea');
    for (const field of fields) field.disabled = false;
    fields[0].focus();
    updateAddButton();
  });
}

for (const group of document.querySelectorAll('[data-copy-value]')) {
  const button = group.querySelector('button');
  const value = group.querySelector('input');
  const status = group.querySelector('[role=status]');
  button.hidden = false;
  button.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(value.value);
      status.textContent = 'Copied.';
    } catch {
      value.focus();
      value.select();
      status.textContent = 'Use your device’s Copy command.';
    }
  });
}

if (navigator.share) for (const button of document.querySelectorAll('[data-share-quote]')) {
  button.hidden = false;
  button.addEventListener('click', async () => {
    try {
      await navigator.share({ title: button.dataset.shareTitle, url: button.dataset.shareQuote });
    } catch (error) {
      if (error.name !== 'AbortError') button.closest('section').querySelector('[role=status]').textContent = 'Copy the link to share it.';
    }
  });
}

for (const scheduler of document.querySelectorAll('[data-meeting-scheduler]')) {
  const dialog = scheduler.querySelector('[data-meeting-time-dialog]');
  if (typeof dialog.showModal !== 'function') continue;
  const schedule = scheduler.querySelector(':scope > form');
  const starts = schedule.elements.starts;
  const duration = schedule.elements.duration;
  const date = schedule.querySelector('[data-meeting-date]');
  const editTime = schedule.querySelector('[data-meeting-open-time]');
  const review = schedule.querySelector('[data-meeting-review]');
  const timeForm = dialog.querySelector('form');
  const hour = dialog.querySelector('[data-meeting-hour]');
  const minute = dialog.querySelector('[data-meeting-minute]');
  const period = dialog.querySelector('[data-meeting-period]');
  const dateLabel = new Intl.DateTimeFormat('en-IN', { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
  const timeLabel = new Intl.DateTimeFormat('en-IN', { timeZone: 'UTC', hour: 'numeric', minute: '2-digit', hour12: true });
  const pad = (value) => String(value).padStart(2, '0');
  let confirmed = starts.value.slice(11, 16);
  date.value = starts.value.slice(0, 10);
  starts.type = 'hidden';
  starts.required = false;
  date.required = true;
  schedule.querySelector('[data-meeting-start-fallback]').hidden = true;
  schedule.querySelector('[data-meeting-exact-start]').hidden = false;
  review.hidden = false;

  function updateReview() {
    starts.value = date.value && confirmed ? date.value + 'T' + confirmed : '';
    if (!confirmed) {
      review.textContent = 'Confirm a start time to review this meeting.';
      return;
    }
    const time = timeLabel.format(new Date('2000-01-01T' + confirmed + ':00Z'));
    editTime.textContent = time + ' · Edit';
    if (!starts.value) {
      review.textContent = 'Start at ' + time + ' IST. Choose a date to see the full schedule.';
      return;
    }
    // Represent wall time in UTC solely for time arithmetic. The server reads starts in IST.
    const start = new Date(starts.value + ':00Z');
    const end = new Date(start.getTime() + Number(duration.value) * 60000);
    const startDay = dateLabel.format(start);
    const endDay = dateLabel.format(end);
    review.textContent = startDay + ' · ' + timeLabel.format(start) + ' to '
      + (startDay === endDay ? '' : endDay + ', ') + timeLabel.format(end) + ' IST';
  }

  editTime.addEventListener('click', () => {
    if (confirmed) {
      const [h, m] = confirmed.split(':').map(Number);
      hour.value = String(h % 12 || 12);
      minute.value = pad(m);
      period.value = h < 12 ? 'AM' : 'PM';
    } else {
      hour.value = '';
      minute.value = '';
      period.value = '';
    }
    hour.setCustomValidity('');
    minute.setCustomValidity('');
    dialog.showModal();
    hour.select();
  });
  dialog.querySelector('[data-meeting-cancel-time]').addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target !== dialog) return;
    const bounds = dialog.getBoundingClientRect();
    if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
  });
  for (const field of [hour, minute]) field.addEventListener('input', () => field.setCustomValidity(''));
  timeForm.addEventListener('submit', (event) => {
    event.preventDefault();
    const h = Number(hour.value);
    const m = Number(minute.value);
    hour.setCustomValidity(h < 1 || h > 12 ? 'Enter an hour from 1 to 12.' : '');
    minute.setCustomValidity(m < 0 || m > 59 ? 'Enter a minute from 0 to 59.' : '');
    if (!timeForm.reportValidity()) return;
    confirmed = pad(h % 12 + (period.value === 'PM' ? 12 : 0)) + ':' + pad(m);
    updateReview();
    dialog.close();
  });
  date.addEventListener('input', updateReview);
  duration.addEventListener('change', updateReview);
  schedule.addEventListener('submit', (event) => {
    if (starts.value) return;
    event.preventDefault();
    review.textContent = 'Use Set time to confirm the start time before saving.';
    editTime.focus();
  });
  updateReview();
}

if (navigator.userAgent.includes('AzentaBusiness/') && typeof HTMLDialogElement.prototype.showModal === 'function') {
  const dialog = document.createElement('dialog');
  dialog.className = 'meeting-time-dialog';
  dialog.setAttribute('aria-labelledby', 'workspace-date-title');
  dialog.innerHTML = `<form method="dialog">
    <h3 id="workspace-date-title">Choose date</h3>
    <div class="meeting-time-entry">
      <label>Day<select name="day"></select></label>
      <label>Month<select name="month"></select></label>
      <label>Year<input name="year" type="number" inputmode="numeric" min="1" max="9999" required></label>
    </div>
    <p role="alert" hidden></p>
    <div class="meeting-dialog-actions">
      <button type="button" class="meeting-secondary" data-cancel>Cancel</button>
      <button type="submit">Set date</button>
    </div>
    <button type="button" class="meeting-secondary" data-clear hidden>Clear date</button>
  </form>`;
  const editor = dialog.querySelector('form');
  const {day, month, year} = editor.elements;
  const title = dialog.querySelector('h3');
  const error = dialog.querySelector('[role="alert"]');
  const clear = dialog.querySelector('[data-clear]');
  const isoDate = document.createElement('input');
  isoDate.type = 'date';
  const padDay = (value) => String(value).padStart(2, '0');
  for (let n = 1; n <= 31; n++) day.add(new Option(String(n), padDay(n)));
  const monthLabel = new Intl.DateTimeFormat('en-IN', {timeZone:'UTC', month:'short'});
  for (let n = 1; n <= 12; n++) month.add(new Option(monthLabel.format(Date.UTC(2000, n - 1, 1)), padDay(n)));
  const indianDate = new Intl.DateTimeFormat('en-IN', {timeZone:'Asia/Kolkata', year:'numeric', month:'2-digit', day:'2-digit'});
  let field;
  document.body.append(dialog);

  const openDate = (event) => {
    const target = event.target;
    if (!target.matches?.('input[type="date"]:enabled:not([readonly])') || dialog.open) return;
    event.preventDefault();
    field = target;
    const today = Object.fromEntries(indianDate.formatToParts().map(({type, value}) => [type, value]));
    const initial = field.value || field.min || [today.year, today.month, today.day].join('-');
    [year.value, month.value, day.value] = initial.split('-');
    title.textContent = field.labels?.[0]?.textContent.trim() || 'Choose date';
    clear.hidden = field.required || !field.value;
    error.hidden = true;
    dialog.showModal();
  };
  document.addEventListener('click', openDate);
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' || event.key === ' ') openDate(event);
  });
  editor.addEventListener('input', () => { error.hidden = true; });
  dialog.querySelector('[data-cancel]').addEventListener('click', () => dialog.close());
  const commit = (value) => {
    const target = field;
    dialog.close();
    if (!target.isConnected || target.value === value) return;
    target.value = value;
    target.dispatchEvent(new Event('input', {bubbles:true}));
    target.dispatchEvent(new Event('change', {bubbles:true}));
  };
  clear.addEventListener('click', () => commit(''));
  editor.addEventListener('submit', (event) => {
    event.preventDefault();
    const value = [String(year.valueAsNumber).padStart(4, '0'), month.value, day.value].join('-');
    isoDate.min = field.min;
    isoDate.max = field.max;
    isoDate.step = field.step;
    isoDate.defaultValue = field.defaultValue;
    isoDate.value = value;
    if (!isoDate.value || !isoDate.checkValidity()) {
      error.textContent = isoDate.value ? isoDate.validationMessage : 'Choose a valid day for this month.';
      error.hidden = false;
      return;
    }
    commit(value);
  });
}

const businessFeed = document.querySelector('[data-business-refresh]');
if (businessFeed) {
  const {businessId, businessRefresh} = businessFeed.dataset;
  const endpoint = '/?p=business_revision&id=' + encodeURIComponent(businessId)
    + '&kind=' + encodeURIComponent(businessRefresh);
  const refreshButton = businessFeed.querySelector('[data-business-refresh-button]');
  const status = businessFeed.querySelector('[data-business-refresh-status]');
  let refreshing = false;
  async function refreshBusinessRecord(manual = false) {
    if (refreshing || document.hidden) return;
    refreshing = true;
    if (manual) status.textContent = 'Refreshing…';
    refreshButton.disabled = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 12000);
    const options = {cache: 'no-store', signal: controller.signal};
    try {
      if (!manual) {
        const response = await fetch(endpoint, options);
        if (response.status === 401 || response.status === 422) {
          status.textContent = 'Reopen this screen to continue.';
          return;
        }
        if (!response.ok) throw new Error('Revision check failed');
        const {revision} = await response.json();
        if (revision <= Number(businessFeed.dataset.businessRevision)) return;
      }
      const page = await fetch(location.pathname + location.search, options);
      if (!page.ok) throw new Error('Page refresh failed');
      const updated = new DOMParser().parseFromString(await page.text(), 'text/html');
      const next = updated.querySelector('[data-business-refresh]');
      if (!next || next.dataset.businessId !== businessId || next.dataset.businessRefresh !== businessRefresh) {
        status.textContent = 'Reopen this screen to continue.';
        return;
      }
      for (const section of document.querySelectorAll('[data-refresh-section]')) {
        const fresh = updated.querySelector('[data-refresh-section="' + section.dataset.refreshSection + '"]');
        if (fresh) section.replaceChildren(...fresh.childNodes);
      }
      businessFeed.dataset.businessRevision = next.dataset.businessRevision;
      status.textContent = manual ? 'Up to date.' : 'Records updated.';
    } catch {
      if (manual) status.textContent = 'Could not refresh. Try again.';
    } finally {
      clearTimeout(timeout);
      refreshButton.disabled = false;
      refreshing = false;
    }
  }
  refreshButton.addEventListener('click', () => refreshBusinessRecord(true));
  const checkForChanges = () => refreshBusinessRecord();
  setInterval(checkForChanges, 5000);
  document.addEventListener('visibilitychange', checkForChanges);
  document.addEventListener('azenta-business-resume', checkForChanges);
  window.addEventListener('online', checkForChanges);
}
document.addEventListener('click', async event => {
  const link = event.target.closest?.('a[data-contact-tap]');
  if (!link || event.defaultPrevented) return;
  const {contactTap, contactJob, contactKind, contactCsrf, contactVendor, contactQuotation} = link.dataset;
  const requestId = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
  const status = link.closest('[data-catalog-picker], .panel')?.querySelector('[data-contact-feedback]');
  const body = new URLSearchParams({action: 'business_contact_tap', csrf: contactCsrf,
    job: contactJob, kind: contactKind, channel: contactTap, vendor: contactVendor || '0',
    quotation: contactQuotation || '0', request_id: requestId});
  try {
    const result = await fetch('/', {method: 'POST', body, keepalive: true, headers: {Accept: 'application/json'}});
    if (result.status !== 204) throw new Error();
    if (status) status.textContent = 'Contact tap recorded.';
  } catch {
    if (status) status.textContent = 'Tap log could not be saved. You can record a follow-up manually.';
  }
});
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
      const contact = picker.querySelector('[data-vendor-contact]');
      if (contact) {
        let pendingContact;
        const showContact = async () => {
          pendingContact?.abort();
          contact.replaceChildren();
          const vendor = select.value;
          if (!vendor) return;
          const controller = new AbortController();
          pendingContact = controller;
          const params = new URLSearchParams({p: 'business_lookup', mode: 'vendor_contact', job: picker.dataset.job, vendor});
          try {
            const response = await fetch('/?' + params, {signal: controller.signal});
            if (!response.ok) throw new Error();
            const {routes} = await response.json();
            if (controller.signal.aborted || !picker.isConnected || select.value !== vendor) return;
            for (const [label, href] of Object.entries(routes)) {
              const link = document.createElement('a');
              link.textContent = label + ' supplier';
              link.href = href;
              if (label === 'Call' || label === 'WhatsApp') {
                Object.assign(link.dataset, {contactTap: label.toLowerCase(), contactJob: picker.dataset.job,
                  contactKind: 'quote', contactCsrf: contact.dataset.contactCsrf, contactVendor: vendor});
              }
              contact.append(link);
            }
            if (!contact.childElementCount) contact.textContent = 'This supplier has no phone or email on file.';
          } catch (error) {
            if (error.name !== 'AbortError' && !controller.signal.aborted) contact.textContent = 'Supplier contact is unavailable.';
          }
        };
        select.addEventListener('change', showContact);
        picker.closest('details')?.addEventListener('toggle', event => { if (event.currentTarget.open) showContact(); });
      }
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
              select.add(new Option([item.name, item.sku, item.sourceLabel || item.source].filter(Boolean).join(' · '), item.id));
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
document.documentElement.classList.add('assignee-search-ready');
document.addEventListener('input', event => {
  const label = event.target.closest?.('[data-assignee-search]');
  if (!label) return;
  const fieldset = label.closest('fieldset');
  const query = event.target.value.trim().toLocaleLowerCase();
  let matches = 0;
  for (const member of fieldset.querySelectorAll('[data-assignee]')) {
    const matched = member.textContent.toLocaleLowerCase().includes(query);
    if (matched) matches++;
    member.hidden = !matched && !member.querySelector('input').checked;
  }
  fieldset.querySelector('[data-assignee-status]').textContent = query && !matches ? 'No teammates match.' : '';
});

function openBusinessSection() {
  const anchor = document.getElementById(window.location.hash.slice(1));
  if (!anchor?.matches('details.drawer')) return;
  anchor.open = true;
  anchor.scrollIntoView({block: 'start'});
}
window.addEventListener('hashchange', openBusinessSection);
openBusinessSection();


// Preview customer defaults using the same authorization as quotation issuance.
(() => {
  const initialized = new WeakSet();
  function setup() {
    for (const box of document.querySelectorAll('[data-quotation-customer-defaults]')) {
      if (initialized.has(box)) continue;
      const form = box.closest('form');
      const select = form?.elements.namedItem('customer');
      const address = form?.elements.namedItem('customer_address');
      const tax = form?.elements.namedItem('customer_tax_id');
      const status = box.querySelector('[data-quotation-customer-status]');
      if (!select || !address || !tax || !status) continue;
      initialized.add(box);
      let pending;
      async function load(changed) {
        pending?.abort();
        if (changed) { address.value = ''; tax.value = ''; }
        const customer = select.value;
        if (!customer || customer === '0') { status.textContent = ''; return; }
        const controller = new AbortController();
        pending = controller;
        status.textContent = 'Loading customer details…';
        try {
          const params = new URLSearchParams({p:'business_lookup', mode:'quotation_customer',
            company:box.dataset.company, job:box.dataset.job, customer});
          const response = await fetch('/?' + params, {signal:controller.signal, cache:'no-store'});
          if (!response.ok) throw new Error('lookup');
          const data = await response.json();
          if (controller.signal.aborted || select.value !== customer || !box.isConnected) return;
          if (!address.value) address.value = data.customer_address || '';
          if (!tax.value) tax.value = data.customer_tax_id || '';
          status.textContent = address.value || tax.value ? 'Catalog details loaded. Review before issuing.' : 'No billing address or valid GSTIN was reported.';
        } catch {
          if (!controller.signal.aborted) status.textContent = 'Customer details unavailable. Enter them manually.';
        }
      }
      select.addEventListener('change', () => load(true));
      load(false);
    }
  }
  setup();
  new MutationObserver(records => {
    if (records.some(record => [...record.addedNodes].some(node => node.nodeType === 1 &&
      (node.matches('[data-quotation-customer-defaults]') || node.querySelector('[data-quotation-customer-defaults]'))))) setup();
  }).observe(document.body, {childList:true, subtree:true});
})();
