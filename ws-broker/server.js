/* eslint-disable no-console */
/* global process */
require('dotenv').config();
const express = require('express');
const http = require('http');
const {timingSafeEqual} = require('crypto');
const {Server} = require('socket.io');
const jwt = require('jsonwebtoken');
const cors = require('cors');

if (!process.env.BACS_WS_SECRET || !process.env.MOODLE_URL) {
    console.error('[CRITICAL] Set BACS_WS_SECRET and MOODLE_URL before starting the broker.');
    process.exit(1);
}

const CONFIG = {
    port: process.env.PORT || 3000,
    secret: process.env.BACS_WS_SECRET,
    moodleUrl: process.env.MOODLE_URL.replace(/\/+$/, '') + '/mod/bacs/ajax_check_sybon.php',
    origin: process.env.ALLOWED_ORIGIN || '*',
    interval: Math.max(1000, parseInt(process.env.WORKER_INTERVAL, 10) || 10000)
};

const app = express();
app.use(cors({origin: CONFIG.origin}));
app.use(express.json());

const server = http.createServer(app);
const io = new Server(server, {
    cors: {
        origin: CONFIG.origin,
        methods: ['GET', 'POST']
    }
});

const secret = Buffer.from(CONFIG.secret);
const batchSize = 100;
let polling = false;

io.use((socket, next) => {
    const token = socket.handshake.auth.token;
    if (!token) {
        return next(new Error('Authentication failed: No token provided'));
    }

    jwt.verify(token, CONFIG.secret, {algorithms: ['HS256']}, (err, decoded) => {
        const userId = Number(decoded?.user_id);
        if (err || !Number.isSafeInteger(userId) || userId <= 0) {
            return next(new Error('Authentication failed: Invalid token'));
        }
        socket.data.userId = userId;
        next();
    });
});

io.on('connection', socket => {
    socket.join('user_room_' + socket.data.userId);
    socket.data.watches = new Map();
    socket.data.delivered = new Map();

    socket.on('watch_submits', (submissions, replace) => {
        if (!Array.isArray(submissions)) return;

        const {watches, delivered} = socket.data;
        if (replace === true) watches.clear();
        for (const submission of submissions.slice(0, batchSize)) {
            const id = Number(submission?.submit_id ?? submission);
            const attempt = Number(submission?.judge_attempt ?? 1);
            if (!Number.isSafeInteger(id) || id <= 0 || !Number.isSafeInteger(attempt) || attempt <= 0) {
                continue;
            }
            if (attempt > (delivered.get(id) ?? 0) && (watches.has(id) || watches.size < batchSize)) {
                watches.set(id, Math.max(attempt, watches.get(id) ?? 0));
            }
        }
        pollWatches();
    });
});

/**
 * Delivers a saved verdict once per socket and judging attempt.
 */
function deliverUpdate(update, watchedOnly = false) {
    const {user_id: userId, submit_id: submitId, judge_attempt: attempt} = update;
    const room = io.sockets.adapter.rooms.get('user_room_' + userId);
    for (const socketId of room ?? []) {
        const socket = io.sockets.sockets.get(socketId);
        const {watches, delivered} = socket.data;
        const expected = watches.get(submitId);
        if ((watchedOnly && expected === undefined) || attempt < (expected ?? 1) ||
            attempt <= (delivered.get(submitId) ?? 0)) {
            continue;
        }
        watches.delete(submitId);
        delivered.delete(submitId);
        delivered.set(submitId, attempt);
        if (delivered.size > 512) {
            delivered.delete(delivered.keys().next().value);
        }
        socket.emit('submit_update', update);
    }
}

app.post('/internal/notify', (req, res) => {
    const provided = Buffer.from(req.get('X-Auth-Secret') ?? '');
    if (provided.length !== secret.length || !timingSafeEqual(provided, secret)) {
        return res.sendStatus(403);
    }
    const updates = req.body?.updated_submits;
    if (!Array.isArray(updates) || updates.length > batchSize || !updates.every(update =>
        update && [update.user_id, update.contest_id, update.task_id, update.submit_id, update.judge_attempt]
            .every(id => Number.isSafeInteger(id) && id > 0))) {
        return res.sendStatus(400);
    }
    updates.forEach(update => deliverUpdate(update));
    res.sendStatus(204);
});

/**
 * Reads results for pending subscriptions, with at most one poll in flight.
 */
async function pollWatches() {
    if (polling) return;
    const pending = new Set();
    for (const socket of io.sockets.sockets.values()) {
        for (const id of socket.data.watches.keys()) {
            pending.add(id);
        }
    }
    if (pending.size === 0) return;

    polling = true;
    try {
        const ids = [...pending];
        for (let offset = 0; offset < ids.length; offset += batchSize) {
            const response = await fetch(CONFIG.moodleUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Auth-Secret': CONFIG.secret
                },
                body: JSON.stringify({submit_ids: ids.slice(offset, offset + batchSize)}),
                signal: AbortSignal.timeout(5000)
            });

            if (!response.ok) {
                throw new Error('Moodle API responded with status ' + response.status);
            }

            const data = await response.json();
            if (data.status !== 'ok' || !Array.isArray(data.updated_submits)) {
                throw new Error('Invalid Moodle result response');
            }
            data.updated_submits.forEach(update => deliverUpdate(update, true));
        }
    } catch (error) {
        console.error('[Worker Error] Synchronization failed:', error.message);
    } finally {
        polling = false;
    }
}

setInterval(pollWatches, CONFIG.interval);

server.listen(CONFIG.port, () => {
    console.log('BACS WS Broker Service running on port ' + CONFIG.port);
});
