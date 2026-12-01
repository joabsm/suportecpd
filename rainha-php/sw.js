// Service worker do aplicativo. Guarda só arquivos estáticos (visual e bibliotecas) para abrir mais rápido.
// As páginas do sistema NUNCA são guardadas: os dados vêm sempre do servidor e ficam privados.
const VERSAO = 'rainha-v1';
const ESTATICOS = ['assets/style.css', 'assets/app.js', 'assets/scanner.js', 'assets/pwa.js', 'icons/icon-192.png', 'icons/icon-512.png', 'offline.html'];
const CDN = ['cdn.jsdelivr.net', 'fonts.googleapis.com', 'fonts.gstatic.com'];

self.addEventListener('install', e => {
  e.waitUntil(caches.open(VERSAO).then(c => c.addAll(ESTATICOS)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== VERSAO).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  // Páginas: sempre da rede. Sem conexão com o servidor, mostra a página offline.
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match('offline.html')));
    return;
  }
  const mesmaOrigem = url.origin === location.origin;
  // Arquivos do próprio sistema: rede primeiro (pega atualizações), cache se estiver sem rede
  if (mesmaOrigem && (url.pathname.includes('/assets/') || url.pathname.includes('/icons/'))) {
    e.respondWith(fetch(req).then(r => { if (r.ok) { const c = r.clone(); caches.open(VERSAO).then(ch => ch.put(req, c)); } return r; })
      .catch(() => caches.match(req)));
    return;
  }
  // Bibliotecas e fontes (versões fixas): cache primeiro
  if (!mesmaOrigem && CDN.includes(url.hostname)) {
    e.respondWith(caches.match(req).then(g => g || fetch(req).then(r => {
      if (r.ok || r.type === 'opaque') { const c = r.clone(); caches.open(VERSAO).then(ch => ch.put(req, c)); }
      return r;
    })));
  }
  // Todo o resto (arte.php, api_*.php, imagens de produtos...) passa direto, sem guardar
});
