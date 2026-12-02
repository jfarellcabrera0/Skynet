// Skynet model lab server: serves the built UI and proxies + times calls to the
// local model services. Zero runtime dependencies (Node >= 24 runs this .ts directly).
import { createReadStream, existsSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { extname, join, normalize, resolve } from 'node:path';
import { appChat, appHistory, appRunTool, appTools, appTts } from './app.ts';
import { decide, synthesize, transcribe } from './audio.ts';
import { brainChat } from './brain.ts';
import { config } from './config.ts';
import { HttpError, sendJson } from './http.ts';
import { servicesHealth, systemSnapshot } from './system.ts';

const distDir = resolve(import.meta.dirname, '..', 'dist');

const MIME: Record<string, string> = {
    '.html': 'text/html; charset=utf-8',
    '.js': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.svg': 'image/svg+xml',
    '.json': 'application/json',
    '.ico': 'image/x-icon',
    '.woff2': 'font/woff2',
};

type Handler = (req: IncomingMessage, res: ServerResponse, url: URL) => Promise<void>;

const routes: Record<string, Handler> = {
    'GET /api/health': async (_req, res) => sendJson(res, 200, { services: await servicesHealth(), config: config.services }),
    'GET /api/system': async (_req, res) => sendJson(res, 200, await systemSnapshot()),
    'POST /api/brain/chat': async (req, res) => brainChat(req, res),
    'POST /api/stt': async (req, res, url) => sendJson(res, 200, await transcribe(req, url)),
    'POST /api/tts': async (req, res) => sendJson(res, 200, await synthesize(req)),
    'POST /api/decision': async (req, res) => sendJson(res, 200, await decide(req)),
    'POST /api/app/chat': async (req, res) => appChat(req, res),
    'GET /api/app/history': async (_req, res, url) => appHistory(res, url),
    'POST /api/app/tts': async (req, res) => appTts(req, res),
    'GET /api/app/tools': async (_req, res) => appTools(res),
    'POST /api/app/tools/run': async (req, res) => appRunTool(req, res),
};

function serveStatic(res: ServerResponse, pathname: string): void {
    const safe = normalize(decodeURIComponent(pathname)).replace(/^([/\\])+/, '');
    let file = join(distDir, safe);

    if (!file.startsWith(distDir) || !existsSync(file) || statSync(file).isDirectory()) {
        file = join(distDir, 'index.html'); // SPA fallback
    }

    if (!existsSync(file)) {
        sendJson(res, 404, { error: 'UI not built. Run `npm run build` or use `npm run dev`.' });

        return;
    }

    res.writeHead(200, {
        'content-type': MIME[extname(file)] ?? 'application/octet-stream',
        'cache-control': file.includes(`${join('dist', 'assets')}`) ? 'public, max-age=31536000, immutable' : 'no-cache',
    });
    createReadStream(file).pipe(res);
}

const server = createServer(async (req, res) => {
    const url = new URL(req.url ?? '/', 'http://lab');
    const handler = routes[`${req.method} ${url.pathname}`];

    try {
        if (handler) {
            await handler(req, res, url);
        } else if (url.pathname.startsWith('/api/')) {
            sendJson(res, 404, { error: 'not found' });
        } else {
            serveStatic(res, url.pathname);
        }
    } catch (error) {
        const status = error instanceof HttpError ? error.status : 500;
        const message = error instanceof Error ? error.message : String(error);

        if (status >= 500) {
            console.error(`[lab] ${req.method} ${url.pathname}: ${message}`);
        }

        if (res.headersSent) {
            res.end();
        } else {
            sendJson(res, status, { error: message });
        }
    }
});

server.listen(config.port, config.host, () => {
    console.log(`[lab] listening on http://${config.host}:${config.port}`);
    console.log(`[lab] services: ${JSON.stringify(config.services)}`);
});
