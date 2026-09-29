const http = require('http');
const fs = require('fs');
const path = require('path');

const session = process.argv[2] || 'game-scene-freeze';
const outdir = path.resolve(process.argv[3] || '.dbg');
const startPort = Number(process.argv[4] || 7777);
const maxPort = startPort + 10;

fs.mkdirSync(outdir, { recursive: true });

const logFile = path.join(outdir, `trae-debug-log-${session}.ndjson`);
fs.writeFileSync(logFile, '');

function startServer(port) {
  const server = http.createServer((req, res) => {
    res.setHeader('Access-Control-Allow-Origin', '*');
    res.setHeader('Access-Control-Allow-Methods', 'POST, OPTIONS');
    res.setHeader('Access-Control-Allow-Headers', 'Content-Type');

    if (req.method === 'OPTIONS') {
      res.statusCode = 204;
      res.end();
      return;
    }

    if (req.method === 'POST' && req.url === '/event') {
      let body = '';
      req.on('data', (chunk) => {
        body += chunk;
      });
      req.on('end', () => {
        try {
          const event = JSON.parse(body || '{}');
          if (!event.ts) {
            event.ts = Date.now();
          }
          fs.appendFileSync(logFile, `${JSON.stringify(event)}\n`);
          res.statusCode = 200;
          res.end('ok');
        } catch {
          res.statusCode = 400;
          res.end('bad json');
        }
      });
      return;
    }

    if (req.method === 'GET' && req.url === '/health') {
      res.statusCode = 200;
      res.end('ok');
      return;
    }

    res.statusCode = 404;
    res.end('not found');
  });

  server.on('error', (error) => {
    if (error.code === 'EADDRINUSE' && port < maxPort) {
      startServer(port + 1);
      return;
    }
    console.error(error);
    process.exit(1);
  });

  server.listen(port, '127.0.0.1', () => {
    const api = `http://127.0.0.1:${port}/event`;
    const envFile = path.join(outdir, `${session}.env`);
    fs.writeFileSync(envFile, `DEBUG_SERVER_URL=${api}\nDEBUG_SESSION_ID=${session}\n`);
    console.log('@@DEBUG_SERVER_INFO');
    console.log(JSON.stringify({
      api_url: api,
      session_id: session,
      log_dir: outdir,
      log_file: logFile,
      env_file: envFile,
    }, null, 2));
    console.log('@@END_DEBUG_SERVER_INFO');
  });
}

startServer(startPort);
