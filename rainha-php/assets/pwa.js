// Aplicativo instalável (PWA): registra o service worker e controla o botão "Instalar aplicativo"
(() => {
  // O service worker só funciona em conexão segura (HTTPS), ou em endereços liberados no navegador
  if ('serviceWorker' in navigator && window.isSecureContext) navigator.serviceWorker.register('sw.js').catch(() => {});

  let convite = null;
  const botoes = () => document.querySelectorAll('[data-instalar]');
  const instalado = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

  window.addEventListener('beforeinstallprompt', e => {
    e.preventDefault(); convite = e;
    botoes().forEach(b => { b.hidden = false; });
    atualizarStatus();
  });
  document.addEventListener('click', async ev => {
    if (!ev.target.closest('[data-instalar]') || !convite) return;
    convite.prompt();
    await convite.userChoice;
    convite = null;
    botoes().forEach(b => { b.hidden = true; });
    atualizarStatus();
  });
  window.addEventListener('appinstalled', () => { convite = null; botoes().forEach(b => { b.hidden = true; }); atualizarStatus(); });

  // Texto de situação na página "Minha conta"
  function atualizarStatus() {
    const el = document.getElementById('pwaStatus'); if (!el) return;
    if (instalado()) el.textContent = 'Você já está usando o aplicativo instalado.';
    else if (!window.isSecureContext) el.textContent = 'Este endereço usa http (conexão não segura): o navegador não deixa instalar o aplicativo nem usar a câmera do Scanner. Veja as instruções do suporte abaixo.';
    else if (convite) el.textContent = 'Pronto para instalar. Toque em "Instalar aplicativo" no menu.';
    else el.textContent = 'No Android (Chrome): menu ⋮ > Instalar aplicativo. No iPhone (Safari): Compartilhar > Adicionar à Tela de Início.';
  }
  document.addEventListener('DOMContentLoaded', atualizarStatus);
})();
