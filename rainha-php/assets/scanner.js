// Leitor de código de barras e QR code pela câmera (biblioteca html5-qrcode).
// Leitores USB/Bluetooth não precisam disto: eles "digitam" o código no campo e dão Enter.
window.RainhaScanner = (() => {
  const CHAVE_CAM = 'rainha-camera';
  const lembrar = id => { try { localStorage.setItem(CHAVE_CAM, id); } catch (e) {} };
  const lembrada = () => { try { return localStorage.getItem(CHAVE_CAM); } catch (e) { return null; } };
  const msgErro = e => {
    const t = String((e && e.message) || e);
    if (!window.isSecureContext || t === 'INSEGURO') return 'A câmera só abre em conexão segura (HTTPS). Neste endereço o navegador bloqueia. Digite o código no campo ou use um leitor USB/Bluetooth.';
    if (t === 'LIB') return 'Não foi possível carregar o leitor (sem internet?). Digite o código no campo.';
    if (/Permission|NotAllowed|denied/i.test(t)) return 'Permissão da câmera negada. Libere a câmera para este site nas configurações do navegador.';
    if (/NotFound|device not found/i.test(t)) return 'Nenhuma câmera encontrada neste aparelho.';
    return 'Não foi possível abrir a câmera: ' + t;
  };
  class Leitor {
    constructor(idEl, onCode) { this.id = idEl; this.onCode = onCode; this.q = null; this.ultimo = ''; this.t = 0; this.cams = []; this.i = 0; }
    // Lista as câmeras traseiras com a PRINCIPAL primeiro (grande angular, teleobjetiva, macro e profundidade ficam por último)
    async listar() {
      const todas = await Html5Qrcode.getCameras();   // também pede a permissão da câmera
      const traseiras = todas.filter(c => !/front|frontal|user|selfie/i.test(c.label || ''));
      const base = traseiras.length ? traseiras : todas;
      const secundarias = /wide|ultra|grande|angular|tele|zoom|macro|depth|profund/i;
      const principais = base.filter(c => !secundarias.test(c.label || ''));
      this.cams = [...principais, ...base.filter(c => !principais.includes(c))];
      const k = this.cams.findIndex(c => c.id === lembrada());
      this.i = k >= 0 ? k : 0;
    }
    async iniciar() {
      if (!window.isSecureContext) throw new Error('INSEGURO');
      if (typeof Html5Qrcode === 'undefined') throw new Error('LIB');
      await this.listar();
      const F = Html5QrcodeSupportedFormats;
      this.q = new Html5Qrcode(this.id, {
        formatsToSupport: [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.ITF, F.QR_CODE],
        verbose: false, experimentalFeatures: {useBarCodeDetectorIfSupported: true}
      });
      await this.abrir();
    }
    async abrir() {
      const alvo = this.cams.length ? {deviceId: {exact: this.cams[this.i].id}} : {facingMode: 'environment'};
      await this.q.start(alvo,
        {fps: 10, qrbox: (w, h) => ({width: Math.floor(Math.min(w, 360) * 0.9), height: Math.floor(Math.min(h, 240) * 0.6)})},
        txt => this.achou(txt), () => {});
      try { await this.q.applyVideoConstraints({advanced: [{focusMode: 'continuous'}]}); } catch (e) {}   // foco automático contínuo, se o aparelho suportar
    }
    // Passa para a próxima câmera traseira (e lembra a escolha)
    async trocar() {
      if (!this.q || this.cams.length < 2) return;
      await this.q.stop();
      this.i = (this.i + 1) % this.cams.length;
      lembrar(this.cams[this.i].id);
      await this.abrir();
    }
    achou(txt) {
      const agora = Date.now();
      if (txt === this.ultimo && agora - this.t < 2500) return;   // evita ler o mesmo código várias vezes seguidas
      this.ultimo = txt; this.t = agora;
      if (navigator.vibrate) navigator.vibrate(60);
      this.onCode(txt);
    }
    async parar() {
      if (!this.q) return;
      try { await this.q.stop(); this.q.clear(); } catch (e) {}
      this.q = null;
    }
  }
  return {Leitor, msgErro};
})();
