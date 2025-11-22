(() => {
  const cfg = window.remoteSocketConfig;
  if (!cfg || !cfg.wsUrl) {
    return;
  }
  const statusTarget = document.querySelector('[data-ws-status]');
  const statusChip = document.querySelector('[data-status-chip]');
  const heartbeatValue = document.querySelector('[data-status-heartbeat-value]');
  const heartbeatDiff = document.querySelector('[data-status-heartbeat-diff]');

  const setStatus = (text, tone) => {
    if (statusTarget) {
      statusTarget.textContent = text;
      statusTarget.dataset.state = tone || '';
    }
    if (statusChip) {
      statusChip.className = `status-chip status-chip--${tone || 'unknown'}`;
      statusChip.textContent = text;
    }
  };

  const updateHeartbeat = (iso) => {
    if (!iso) return;
    if (heartbeatValue) {
      heartbeatValue.textContent = new Date(iso).toLocaleString();
      heartbeatValue.classList.remove('is-hidden');
    }
    if (heartbeatDiff) {
      heartbeatDiff.textContent = '';
      heartbeatDiff.classList.remove('is-hidden');
    }
  };

  let socket;
  const connect = () => {
    setStatus('Łączenie…', 'connecting');
    socket = new WebSocket(cfg.wsUrl);

    socket.onopen = () => {
      setStatus('Połączono (WS)', 'online');
      socket.send(JSON.stringify({
        type: 'panel_hello',
        application_id: cfg.applicationId,
        session: cfg.sessionId,
        correlation_id: crypto.randomUUID(),
      }));
    };

    socket.onmessage = (event) => {
      try {
        const message = JSON.parse(event.data);
        if (message.type === 'agent_status' && message.payload) {
          updateHeartbeat(message.payload.heartbeat_at);
          setStatus('Online (WS)', message.payload.status || 'online');
        }
        if (message.type === 'hello_ack' && message.heartbeat_at) {
          updateHeartbeat(message.heartbeat_at);
        }
      } catch (error) {
        console.error('WS parse error', error);
      }
    };

    socket.onclose = () => {
      setStatus('Rozłączono (WS)', 'offline');
      setTimeout(connect, 3000);
    };

    socket.onerror = () => {
      setStatus('Błąd WS', 'error');
    };
  };

  connect();
})();
