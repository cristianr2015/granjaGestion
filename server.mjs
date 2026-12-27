import { createServer } from 'node:http';
import { request } from 'node:http';
import { readFile } from 'node:fs/promises';

const assets = new Map([
  ['/', ['index.html', 'text/html']],
  ['/app.js', ['app.js', 'text/javascript']],
  ['/style.css', ['style.css', 'text/css']],
]);
const api = new URL('/index.php', process.env.API_URL || 'http://127.0.0.1:8080');
const loginAttempts = new Map();
const attemptWindow = 5 * 60 * 1000;
setInterval(() => {
  for (const [client, attempt] of loginAttempts) {
    if (attempt.expires <= Date.now()) loginAttempts.delete(client);
  }
}, attemptWindow).unref();

createServer(async (req, res) => {
  const url = new URL(req.url, 'http://localhost');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.setHeader('Content-Security-Policy', "default-src 'self'; img-src 'self' blob:; style-src 'self'; frame-ancestors 'none'; form-action 'self'");
  if (url.pathname === '/api') {
    const login = req.method === 'POST' && url.searchParams.get('action') === 'login';
    const client = req.headers['x-campo-client'] || req.socket.remoteAddress;
    if (login) {
      const now = Date.now();
      const previous = loginAttempts.get(client);
      const attempt = previous && previous.expires > now ? previous : {count: 0, expires: now + attemptWindow};
      if (attempt.count >= 10) {
        res.writeHead(429, { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store' });
        res.end(JSON.stringify({error: 'Demasiados intentos. Volvé a probar en unos minutos.'}));
        return;
      }
      attempt.count++;
      loginAttempts.set(client, attempt);
    }
    const upstream = request(new URL(url.search, api), {
      method: req.method,
      headers: {
        ...(req.headers['content-length'] ? { 'content-length': req.headers['content-length'] } : {}),
        'content-type': req.headers['content-type'] || 'application/json',
        cookie: req.headers.cookie || '',
        'x-csrf-token': req.headers['x-csrf-token'] || '',
        'x-forwarded-proto': req.headers['x-forwarded-proto'] === 'https' ? 'https' : 'http',
      },
    }, (response) => {
      if (login && response.statusCode === 200) loginAttempts.delete(client);
      const headers = { 'cache-control': 'no-store' };
      for (const name of ['content-type', 'content-disposition', 'set-cookie']) {
        if (response.headers[name]) headers[name] = response.headers[name];
      }
      res.writeHead(response.statusCode, headers);
      response.pipe(res);
    });
    upstream.setTimeout(75000, () => upstream.destroy());
    upstream.on('error', () => {
      if (res.headersSent) return res.destroy();
      res.writeHead(502, { 'content-type': 'application/json; charset=utf-8' });
      res.end(JSON.stringify({ error: 'La API no está disponible. Revisá que el servicio PHP esté iniciado.' }));
    });
    req.on('aborted', () => upstream.destroy());
    req.pipe(upstream);
    return;
  }
  const asset = assets.get(url.pathname);
  if (!asset || !['GET', 'HEAD'].includes(req.method)) {
    res.writeHead(404).end();
    return;
  }
  try {
    const contents = await readFile(new URL('./public/' + asset[0], import.meta.url));
    res.writeHead(200, { 'content-type': asset[1] + '; charset=utf-8', 'cache-control': 'no-cache' });
    res.end(req.method === 'HEAD' ? undefined : contents);
  } catch {
    res.writeHead(500).end();
  }
}).listen(Number(process.env.PORT || 3000), '0.0.0.0');
