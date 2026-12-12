// Service worker da área do cliente: recebe os avisos push (status do pedido, arte para aprovar) e mostra a notificação. Não guarda nada em cache.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (x) { d = {body: e.data ? e.data.text() : ''}; }
  e.waitUntil(self.registration.showNotification(d.title || 'Rainha dos Personalizados', {
    body: d.body || 'Seu pedido teve uma novidade.', icon: '../icons/icon-192.png', badge: '../icons/favicon-32.png',
    tag: d.tag || 'pedido', renotify: true, data: {url: d.url || '../acompanhar.php'}
  }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '../acompanhar.php';
  e.waitUntil(self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(l => {
    for (const c of l) if (c.url === url && 'focus' in c) return c.focus();
    return self.clients.openWindow(url);
  }));
});
