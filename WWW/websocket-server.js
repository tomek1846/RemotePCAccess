/* eslint-disable no-console */
import fs from 'fs';
import https from 'https';
import { WebSocketServer } from 'ws';
import { createPool } from 'mysql2/promise';
import { v4 as uuid } from 'uuid';
import dotenv from 'dotenv';
import winston from 'winston';

dotenv.config();

const logger = winston.createLogger({
  level: 'info',
  format: winston.format.combine(
    winston.format.timestamp(),
    winston.format.simple(),
  ),
  transports: [new winston.transports.Console()],
});

const config = {
  port: Number(process.env.WS_PORT || 8443),
  certPath: process.env.WS_CERT_PATH,
  keyPath: process.env.WS_KEY_PATH,
  caPath: process.env.WS_CA_PATH,
  dbHost: process.env.DB_HOST || '127.0.0.1',
  dbUser: process.env.DB_USER || 'tomekfpl_remoteaccesor_db',
  dbPass: process.env.DB_PASS || 'xanGchaDBnbPkyQzqD9b',
  dbName: process.env.DB_NAME || 'tomekfpl_remoteaccesor_db',
};

if (!config.certPath || !config.keyPath) {
  logger.error('TLS cert/key paths are required (WS_CERT_PATH, WS_KEY_PATH).');
  process.exit(1);
}

const credentials = {
  cert: fs.readFileSync(config.certPath),
  key: fs.readFileSync(config.keyPath),
};
if (config.caPath) {
  credentials.ca = fs.readFileSync(config.caPath);
}

const server = https.createServer(credentials);
const wss = new WebSocketServer({ server });

const pool = createPool({
  host: config.dbHost,
  user: config.dbUser,
  password: config.dbPass,
  database: config.dbName,
  namedPlaceholders: true,
  waitForConnections: true,
  connectionLimit: 10,
});

const agents = new Map(); // applicationId -> ws
const panels = new Set();

async function persistSession(applicationId, token, payload, req) {
  const clientIp = req.headers['x-forwarded-for']?.split(',')[0]?.trim() || req.socket.remoteAddress;
  const meta = JSON.stringify(payload || {});
  await pool.execute(
    `INSERT INTO ws_sessions (application_id, token, last_hello, last_ip, status, last_payload)
     VALUES (:applicationId, :token, NOW(), :ip, 'online', :payload)
     ON DUPLICATE KEY UPDATE last_hello = NOW(), last_ip = VALUES(last_ip), status='online', last_payload = VALUES(last_payload)`,
    { applicationId, token, ip: clientIp, payload: meta },
  );
}

async function persistLog(applicationId, token, payload) {
  await pool.execute(
    `INSERT INTO ws_logs (application_id, token, level, message, context)
     VALUES (:applicationId, :token, :level, :message, :context)`,
    {
      applicationId,
      token,
      level: payload.level || 'info',
      message: payload.message || 'no-message',
      context: JSON.stringify(payload.context || {}),
    },
  );
}

async function persistModuleEvent(applicationId, token, payload) {
  await pool.execute(
    `INSERT INTO ws_module_events (application_id, token, module, action, meta)
     VALUES (:applicationId, :token, :module, :action, :meta)`,
    {
      applicationId,
      token,
      module: payload.module || 'unknown',
      action: payload.action || 'unknown',
      meta: JSON.stringify(payload.meta || {}),
    },
  );
}

async function persistData(applicationId, token, payload) {
  await pool.execute(
    `INSERT INTO ws_data_snapshots (application_id, token, payload)
     VALUES (:applicationId, :token, :payload)
     ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = NOW()`,
    { applicationId, token, payload: JSON.stringify(payload || {}) },
  );
}

function ack(ws, type, correlationId, extra = {}) {
  ws.send(JSON.stringify({
    type: `${type}_ack`,
    correlation_id: correlationId,
    received_at: new Date().toISOString(),
    ...extra,
  }));
}

function broadcastAgentUpdate(applicationId, payload) {
  panels.forEach((panelWs) => {
    if (panelWs.readyState === panelWs.OPEN) {
      panelWs.send(JSON.stringify({
        type: 'agent_status',
        application_id: applicationId,
        payload,
      }));
    }
  });
}

async function handleMessage(ws, raw, req) {
  let message;
  try {
    message = JSON.parse(raw.toString());
  } catch (error) {
    logger.warn(`Invalid JSON from client: ${error.message}`);
    return;
  }
  const { type, application_id: applicationId, token, payload = {}, correlation_id: cid } = message;

  if (!type) {
    return;
  }

  if (type === 'register') {
    const issuedId = payload.application_id || uuid();
    const issuedToken = payload.token || uuid();
    agents.set(issuedId, ws);
    await persistSession(issuedId, issuedToken, payload, req);
    ack(ws, 'register', cid, { application_id: issuedId, token: issuedToken });
    broadcastAgentUpdate(issuedId, { status: 'online', heartbeat_at: new Date().toISOString() });
    return;
  }

  if (type === 'hello') {
    if (!applicationId || !token) {
      ack(ws, 'hello', cid, { accepted: false, reason: 'missing_credentials' });
      return;
    }
    agents.set(applicationId, ws);
    await persistSession(applicationId, token, payload, req);
    ack(ws, 'hello', cid, { accepted: true, heartbeat_at: new Date().toISOString() });
    broadcastAgentUpdate(applicationId, { status: 'online', heartbeat_at: new Date().toISOString(), payload });
    return;
  }

  if (type === 'data') {
    if (!applicationId) {
      return;
    }
    await persistData(applicationId, token, payload);
    ack(ws, 'data', cid, { stored: true });
    broadcastAgentUpdate(applicationId, { status: 'online', data: payload });
    return;
  }

  if (type === 'modules') {
    await persistModuleEvent(applicationId, token, payload);
    ack(ws, 'modules', cid, { stored: true });
    broadcastAgentUpdate(applicationId, { status: 'online', module: payload });
    return;
  }

  if (type === 'log') {
    await persistLog(applicationId, token, payload);
    ack(ws, 'log', cid, { stored: true });
    return;
  }

  if (type === 'panel_hello') {
    panels.add(ws);
    ack(ws, 'panel_hello', cid, { accepted: true });
    return;
  }

  if (type === 'action') {
    const target = message.target_application_id || applicationId;
    const targetWs = agents.get(target);
    if (targetWs && targetWs.readyState === targetWs.OPEN) {
      targetWs.send(JSON.stringify({
        type: 'action',
        correlation_id: cid || uuid(),
        payload,
      }));
      ack(ws, 'action', cid, { delivered: true });
    } else {
      ack(ws, 'action', cid, { delivered: false, reason: 'agent_offline' });
    }
  }
}

wss.on('connection', (ws, req) => {
  ws.id = uuid();
  logger.info(`Client connected ${ws.id} from ${req.socket.remoteAddress}`);

  ws.on('message', (data) => {
    handleMessage(ws, data, req).catch((err) => {
      logger.error(`Failed to handle message: ${err.message}`);
    });
  });

  ws.on('close', () => {
    logger.info(`Client closed ${ws.id}`);
    panels.delete(ws);
    agents.forEach((client, appId) => {
      if (client === ws) {
        agents.delete(appId);
        broadcastAgentUpdate(appId, { status: 'offline' });
      }
    });
  });
});

server.listen(config.port, () => {
  logger.info(`Secure WebSocket server listening on wss://0.0.0.0:${config.port}`);
});
