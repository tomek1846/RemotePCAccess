(function () {
  const protocol = window.location.protocol === 'https:' ? 'wss' : 'ws';
  const wsBase = window.REMOTEACCESOR_WS || `${protocol}://${window.location.host}/API/WebSocket`;
  let socket;
  let reconnectTimer;

  function log(message, data) {
    // eslint-disable-next-line no-console
    console.debug(`[ws-panel] ${message}`, data || '');
  }

  function connect() {
    socket = new WebSocket(wsBase);
    socket.addEventListener('open', () => {
      log('connected');
      socket.send(JSON.stringify({ type: 'hello', role: 'panel', panel_token: window.PANEL_WS_TOKEN || 'panel-secret' }));
    });

    socket.addEventListener('message', (event) => {
      try {
        const payload = JSON.parse(event.data);
        document.dispatchEvent(new CustomEvent('remoteaccesor:ws', { detail: payload }));
        log('message', payload);
      } catch (err) {
        log('parse-error', err);
      }
    });

    socket.addEventListener('close', () => {
      log('closed – scheduling reconnect');
      reconnectTimer = setTimeout(connect, 5000);
    });

    socket.addEventListener('error', (e) => {
      log('error', e);
      socket.close();
    });
  }

  if ('WebSocket' in window) {
    connect();
  }
})();
