#!/usr/bin/env node
/*
 * Lightweight WebSocket relay for RemoteAccesor.
 * Agents and panel clients connect here to exchange status updates and logs
 * without HTTP heartbeats.
 */

const WebSocket = require('ws');
const axios = require('axios');

const WS_PORT = parseInt(process.env.WS_PORT || '8081', 10);
const API_BASE_URL = process.env.API_BASE_URL || 'http://localhost/API';
const PANEL_SHARED_TOKEN = process.env.PANEL_SHARED_TOKEN || 'panel-secret';

const agents = new Map(); // applicationId -> socket
const panels = new Set();

function buildApiUrl(path) {
  const trimmed = path.startsWith('/') ? path : `/${path}`;
  return `${API_BASE_URL}${trimmed}`;
}

function safeSend(socket, payload) {
  if (!socket || socket.readyState !== WebSocket.OPEN) {
    return;
  }
  try {
    socket.send(JSON.stringify(payload));
  } catch (err) {
    console.error('Unable to send payload', err);
  }
}

function broadcastToPanels(payload) {
  panels.forEach((panel) => safeSend(panel, payload));
}

async function pushStatusToApi(applicationId, token, status) {
  try {
    await axios.post(buildApiUrl('/status.php'), {
      application_id: applicationId,
      token,
      status,
      heartbeat_interval: null,
      heartbeat_at: new Date().toISOString(),
      timestamp: new Date().toISOString(),
    }, {
      timeout: 5000,
    });
  } catch (err) {
    console.error('Unable to propagate status to API', err?.message || err);
  }
}

function registerAgent(ws, payload) {
  const { application_id: applicationId, token, agent_version: agentVersion } = payload;
  if (!applicationId || !token) {
    safeSend(ws, { type: 'error', error: 'missing_credentials' });
    ws.close(1008, 'missing credentials');
    return;
  }
  agents.set(applicationId, { socket: ws, token, agentVersion });
  ws.agentId = applicationId;
  broadcastToPanels({ type: 'agent-online', applicationId, agentVersion, at: Date.now() });
  pushStatusToApi(applicationId, token, 'ONLINE').catch(() => {});
  console.log(`[ws] agent ${applicationId} authenticated`);
}

function registerPanel(ws, payload) {
  const { panel_token: panelToken } = payload;
  if (panelToken && panelToken !== PANEL_SHARED_TOKEN) {
    safeSend(ws, { type: 'error', error: 'forbidden' });
    ws.close(1008, 'forbidden');
    return;
  }
  panels.add(ws);
  ws.isPanel = true;
  safeSend(ws, { type: 'hello', role: 'panel', agents: Array.from(agents.keys()) });
  console.log('[ws] panel connected');
}

function handleAgentMessage(ws, payload) {
  const { application_id: applicationId, token } = payload;
  const existing = agents.get(applicationId);
  if (!existing || existing.token !== token) {
    safeSend(ws, { type: 'error', error: 'unauthorized' });
    ws.close(1008, 'unauthorized');
    return;
  }

  switch (payload.type) {
    case 'status': {
      broadcastToPanels({
        type: 'status',
        applicationId,
        status: payload.status || 'ONLINE',
        at: payload.at || Date.now(),
      });
      pushStatusToApi(applicationId, token, (payload.status || 'ONLINE').toUpperCase()).catch(() => {});
      break;
    }
    case 'log': {
      broadcastToPanels({
        type: 'log',
        applicationId,
        level: payload.level || 'INFO',
        message: payload.message || '',
        at: payload.at || Date.now(),
      });
      break;
    }
    default:
      safeSend(ws, { type: 'error', error: 'unknown_type' });
  }
}

function setupSocket(server) {
  server.isAlive = true;
  server.on('pong', () => {
    server.isAlive = true;
  });

  server.on('message', (data) => {
    let payload;
    try {
      payload = JSON.parse(data.toString('utf8'));
    } catch (err) {
      safeSend(server, { type: 'error', error: 'invalid_json' });
      return;
    }

    if (!payload || typeof payload !== 'object') {
      safeSend(server, { type: 'error', error: 'invalid_payload' });
      return;
    }

    if (payload.type === 'hello' && payload.role === 'agent') {
      registerAgent(server, payload);
      return;
    }
    if (payload.type === 'hello' && payload.role === 'panel') {
      registerPanel(server, payload);
      return;
    }
    if (server.agentId) {
      handleAgentMessage(server, payload);
    }
  });

  server.on('close', () => {
    if (server.agentId) {
      const { agentId } = server;
      const stored = agents.get(agentId);
      if (stored && stored.socket === server) {
        agents.delete(agentId);
        broadcastToPanels({ type: 'agent-offline', applicationId: agentId, at: Date.now() });
        if (stored.token) {
          pushStatusToApi(agentId, stored.token, 'OFFLINE').catch(() => {});
        }
      }
    } else if (server.isPanel) {
      panels.delete(server);
    }
  });
}

const wss = new WebSocket.Server({ port: WS_PORT }, () => {
  console.log(`[ws] RemoteAccesor relay listening on :${WS_PORT}`);
  console.log(`[ws] Using API_BASE_URL=${API_BASE_URL}`);
});

wss.on('connection', (ws) => setupSocket(ws));

const interval = setInterval(() => {
  wss.clients.forEach((ws) => {
    if (ws.isAlive === false) {
      ws.terminate();
      return;
    }
    ws.isAlive = false;
    ws.ping();
  });
}, 30000);

wss.on('close', () => clearInterval(interval));
