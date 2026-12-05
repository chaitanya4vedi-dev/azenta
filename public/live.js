const messages = document.querySelector('#messages');
if (messages && messages.dataset.history === '0') {
  const status = document.querySelector('#delivery');
  const form = status.nextElementSibling;
  const peer = messages.dataset.peer;
  let busy = false, live = false, socket, reconnect, sending = false;
  let cursor = Number(messages.querySelector('article:last-child')?.dataset.id || 0);
  messages.scrollTop = messages.scrollHeight;
  async function refresh() {
    if (busy || document.hidden) return;
    busy = true;
    try {
      const result = await fetch('/?p=messages&id=' + peer + '&after=' + cursor);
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
      status.textContent = live ? 'Live connection' : 'Connected · checking for updates';
    } catch { status.textContent = 'Connection interrupted · retrying'; }
    finally { busy = false; }
  }
  function connect() {
    if (!messages.dataset.key || document.hidden || socket) return;
    socket = new WebSocket('wss://ws-' + messages.dataset.cluster + '.pusher.com/app/' + messages.dataset.key + '?protocol=7&client=js-azenta&version=1.0');
    socket.onmessage = async ({data}) => {
      try {
        const event = JSON.parse(data);
        if (event.event === 'pusher:connection_established') {
          const params = new URLSearchParams({action:'subscribe', recipient:peer, csrf:form.elements.csrf.value, socket:JSON.parse(event.data).socket_id});
          const result = await fetch('/', {method:'POST',body:params});
          if (!result.ok) throw Error();
          const {auth} = await result.json();
          socket.send(JSON.stringify({event:'pusher:subscribe',data:{channel:messages.dataset.channel,auth}}));
        } else if (event.event === 'pusher:ping') socket.send('{"event":"pusher:pong","data":{}}');
        else if (event.event === 'pusher_internal:subscription_succeeded') { live = true; refresh(); }
        else if (event.event === 'message-saved') refresh();
      } catch { socket?.close(); }
    };
    socket.onclose = () => { live=false; socket=null; clearTimeout(reconnect); reconnect=setTimeout(connect,5000); };
  }
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (sending) return;
    sending = true;
    const button = form.querySelector('button');
    const draft = form.elements.body;
    button.disabled = true; draft.readOnly = true;
    try {
      const response = await fetch('/', {method:'POST',body:new FormData(form),headers:{Accept:'application/json'}});
      if (!response.ok) throw Error();
      const result = await response.json();
      form.elements.nonce.value = result.nonce; draft.value = ''; await refresh();
    } catch { status.textContent = 'Message unconfirmed. Your draft is here. Retry to confirm delivery.'; }
    finally { sending=false; button.disabled=false; draft.readOnly=false; }
  });
  document.addEventListener('visibilitychange', () => { if (document.hidden) socket?.close(); else { connect(); refresh(); } });
  setInterval(refresh, 5000); connect(); refresh();
}

