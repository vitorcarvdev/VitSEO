#!/usr/bin/env node
// Abre a página num Chrome headless em larguras de celular e mede rolagem horizontal real.
// Sem dependências: usa o WebSocket nativo do Node 22+ e o protocolo DevTools do Chrome.
// Uso: node mobile-render.mjs <url> <chrome> <larguras separadas por vírgula, ex.: 360,390>
// Saída: JSON em uma linha no stdout.

import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [, , url, chromePath, widthsArg = '360,390'] = process.argv;
const widths = widthsArg.split(',').map(Number).filter((n) => n >= 280 && n <= 1024);
const out = (obj) => { process.stdout.write(JSON.stringify(obj) + '\n'); };

if (!/^https?:\/\//i.test(url || '') || !chromePath || typeof WebSocket === 'undefined') {
  out({ ok: false, error: typeof WebSocket === 'undefined' ? 'Node 22 ou superior é necessário.' : 'Argumentos inválidos.' });
  process.exit(0);
}

const profile = mkdtempSync(join(tmpdir(), 'vitseo-chrome-'));
const chrome = spawn(chromePath, [
  '--headless=new', '--disable-gpu', '--no-sandbox', '--disable-dev-shm-usage', '--hide-scrollbars',
  '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run', '--mute-audio', 'about:blank',
], { stdio: 'ignore' });

const cleanup = () => { try { chrome.kill('SIGKILL'); } catch {} try { rmSync(profile, { recursive: true, force: true }); } catch {} };
const timer = setTimeout(() => { out({ ok: false, error: 'Tempo esgotado.' }); cleanup(); process.exit(0); }, 70000);

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const probe = () => {
  const vw = document.documentElement.clientWidth;
  const sw = Math.max(document.documentElement.scrollWidth, document.body ? document.body.scrollWidth : 0);
  const describe = (el) => {
    let s = el.tagName.toLowerCase();
    if (el.id) s += '#' + el.id;
    else if (el.classList.length) s += '.' + [...el.classList].slice(0, 2).join('.');
    return s;
  };
  const offenders = [];
  for (const el of document.querySelectorAll('body *')) {
    const st = getComputedStyle(el);
    if (st.display === 'none' || st.visibility === 'hidden' || st.position === 'fixed') continue;
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) continue;
    if (r.right > vw + 1) {
      // ignora o que está dentro de um contêiner com rolagem própria
      let p = el.parentElement, clipped = false;
      while (p && p !== document.body) {
        const ps = getComputedStyle(p);
        if (/(auto|scroll|hidden|clip)/.test(ps.overflowX)) { clipped = true; break; }
        p = p.parentElement;
      }
      if (!clipped) offenders.push({ el: describe(el), right: Math.round(r.right), width: Math.round(r.width) });
    }
  }
  offenders.sort((a, b) => b.right - a.right);
  return { clientWidth: vw, scrollWidth: sw, overflow: sw > vw + 1, offenders: offenders.slice(0, 5) };
};

try {
  const portFile = join(profile, 'DevToolsActivePort');
  for (let i = 0; i < 100 && !existsSync(portFile); i++) await sleep(100);
  if (!existsSync(portFile)) throw new Error('Chrome não iniciou.');
  const [port, path] = readFileSync(portFile, 'utf8').trim().split('\n');
  const ws = new WebSocket(`ws://127.0.0.1:${port}${path}`);
  await new Promise((res, rej) => { ws.onopen = res; ws.onerror = () => rej(new Error('Falha ao conectar ao Chrome.')); });

  let id = 0;
  const pending = new Map();
  const events = [];
  ws.onmessage = (m) => {
    const msg = JSON.parse(m.data);
    if (msg.id && pending.has(msg.id)) { const { res, rej } = pending.get(msg.id); pending.delete(msg.id); msg.error ? rej(new Error(msg.error.message)) : res(msg.result); }
    else if (msg.method) events.push(msg);
  };
  const send = (method, params = {}, sessionId) => new Promise((res, rej) => {
    const myId = ++id; pending.set(myId, { res, rej });
    ws.send(JSON.stringify({ id: myId, method, params, ...(sessionId ? { sessionId } : {}) }));
  });

  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  await send('Page.enable', {}, sessionId);

  const results = [];
  for (const width of widths) {
    await send('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 2, mobile: true }, sessionId);
    events.length = 0;
    await send('Page.navigate', { url }, sessionId);
    for (let i = 0; i < 150 && !events.some((e) => e.method === 'Page.loadEventFired'); i++) await sleep(100);
    await sleep(1500);
    const r = await send('Runtime.evaluate', { expression: `(${probe.toString()})()`, returnByValue: true }, sessionId);
    results.push({ width, ...r.result.value });
  }
  out({ ok: true, results });
} catch (e) {
  out({ ok: false, error: String(e.message || e) });
} finally {
  clearTimeout(timer);
  cleanup();
  process.exit(0);
}
