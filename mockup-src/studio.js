// Estúdio de mockup 3D — Rainha dos Personalizados
// Produtos procedurais (sem arquivos externos): a arte e o texto são pintados numa textura (canvas) que envolve o produto.
import {
  WebGLRenderer, Scene, PerspectiveCamera, Group, Mesh, MeshPhysicalMaterial, MeshBasicMaterial, ShadowMaterial,
  CylinderGeometry, CircleGeometry, TorusGeometry, TubeGeometry, CatmullRomCurve3, Vector3, Box3, PlaneGeometry, BoxGeometry,
  LatheGeometry, Vector2, DirectionalLight, CanvasTexture, SRGBColorSpace, ACESFilmicToneMapping, VSMShadowMap,
  PMREMGenerator, DoubleSide, BackSide, FrontSide, RepeatWrapping, MathUtils, Spherical, SphereGeometry
} from 'three';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';

const TAU = Math.PI * 2;
const ACABAMENTOS = {
  brilhante: { rotulo: 'Brilhante', p: { metalness: 0, roughness: 0.14, clearcoat: 1, clearcoatRoughness: 0.06 } },
  fosco: { rotulo: 'Fosco', p: { metalness: 0, roughness: 0.78, clearcoat: 0, clearcoatRoughness: 0.5 } },
  metalico: { rotulo: 'Metálico', p: { metalness: 0.92, roughness: 0.26, clearcoat: 0, clearcoatRoughness: 0.5 } },
  jateado: { rotulo: 'Jateado', p: { metalness: 0.85, roughness: 0.52, clearcoat: 0, clearcoatRoughness: 0.5 } },
  tecido: { rotulo: 'Tecido', p: { metalness: 0, roughness: 0.92, clearcoat: 0, clearcoatRoughness: 0.5 } },
};
const LUZES = {
  estudio:   { rotulo: 'Estúdio',   key: 3.4, rim: 1.3, env: 0.6,  kp: [-2.4, 3.6, 3.0], tom: '#ffffff', exp: 1.0 },
  suave:     { rotulo: 'Suave',     key: 2.0, rim: 0.7, env: 1.0,  kp: [-1.4, 4.4, 3.6], tom: '#fff7f2', exp: 1.05 },
  dramatica: { rotulo: 'Dramática', key: 4.8, rim: 2.2, env: 0.22, kp: [-4.2, 2.8, 1.4], tom: '#fff1dd', exp: 1.0 },
  externa:   { rotulo: 'Luz natural', key: 4.0, rim: 0.9, env: 0.5, kp: [3.2, 4.6, 3.0], tom: '#ffe9c4', exp: 1.0 },
};
const PROPORCOES = { '1:1': [1, 1], '4:5': [4, 5], '3:2': [3, 2], '16:9': [16, 9], '9:16': [9, 16] };

/* ------------------------------------------------------------------ produtos */
// Cada produto: geometria 3D + a "área de impressão" na textura (em frações da textura).
// ang = quantos graus da volta o produto pode imprimir (arte na frente); volta = graus com a arte dando a volta, como no papel de sublimação,
// centrada do lado oposto à alça (alca = posição da alça na textura, 0.75 = lado direito) e deixando o mesmo espaço dos dois lados dela; ph/py = altura e posição vertical da área.
const PRODUTOS = {
  caneca:   { segue: true, nome: 'Caneca 325 ml', sec: 'Alça e interior', acab: ['brilhante', 'fosco'], aca: 'brilhante', corpo: '#ffffff', secCor: '#ffffff', ang: 150, volta: 290, alca: 0.75, ph: 1, py: 0, tipo: 'cilindro' },   // arte na altura toda, centrada na frente, terminando antes da alça com o mesmo espaço dos dois lados
  termico:  { nome: 'Copo térmico', sec: 'Tampa, base e alça', acab: ['metalico', 'jateado', 'fosco'], aca: 'jateado', corpo: '#c2336a', secCor: '#2a2a2e', ang: 230, ph: 0.72, py: 0.14, tipo: 'cilindro' },
  longdrink:{ nome: 'Copo long drink', sec: 'Detalhes', acab: ['brilhante'], aca: 'brilhante', corpo: '#ffffff', secCor: '#ffffff', ang: 190, ph: 0.74, py: 0.14, tipo: 'cilindro' },
  squeeze:  { nome: 'Garrafa squeeze', sec: 'Tampa', acab: ['brilhante', 'fosco'], aca: 'brilhante', corpo: '#ffffff', secCor: '#c2336a', ang: 230, ph: 0.74, py: 0.14, tipo: 'cilindro' },
  garrafa:  { nome: 'Garrafa térmica', sec: 'Tampa e base', acab: ['jateado', 'metalico', 'fosco'], aca: 'jateado', corpo: '#ffffff', secCor: '#2a2a2e', ang: 250, ph: 0.74, py: 0.12, tipo: 'cilindro' },
  camiseta: { segue: true, nome: 'Camiseta', sec: 'Gola', acab: ['tecido'], aca: 'tecido', corpo: '#ffffff', secCor: '#ffffff', tipo: 'camiseta', rect: [0.31, 0.2, 0.38, 0.4] },
  azulejo:  { nome: 'Azulejo 15x15', sec: 'Bordas', acab: ['brilhante', 'fosco'], aca: 'brilhante', corpo: '#ffffff', secCor: '#f1efe9', tipo: 'placa', dim: [1, 1], rect: [0.04, 0.04, 0.92, 0.92] },
  quadro:   { nome: 'Quadro com moldura', sec: 'Moldura', acab: ['fosco', 'brilhante'], aca: 'fosco', corpo: '#ffffff', secCor: '#1f1f22', tipo: 'quadro', dim: [0.78, 1], rect: [0.0, 0.0, 1, 1] },
};

function arco(cx, cy, a, b, t0, t1, exp = 1, n = 48) {
  const pts = [];
  for (let i = 0; i <= n; i++) { const t = t0 + (t1 - t0) * i / n, c = Math.cos(t), sn = Math.sin(t); pts.push([cx + a * Math.sign(c) * Math.pow(Math.abs(c), exp), cy + b * Math.sign(sn) * Math.pow(Math.abs(sn), exp)]); }
  return pts;
}
function curva(pts, raio, mat, seg = 64) {
  const c = new CatmullRomCurve3(pts.map(p => new Vector3(p[0], p[1], p[2] || 0)), false, 'catmullrom', 0.5);
  const m = new Mesh(new TubeGeometry(c, seg, raio, 20, false), mat);
  m.castShadow = true;
  return m;
}
function disco(r, y, mat, cima = true) {
  const g = new CircleGeometry(r, 64);
  g.rotateX(cima ? -Math.PI / 2 : Math.PI / 2);
  const m = new Mesh(g, mat);
  m.position.y = y;
  return m;
}
function lathe(pts, mat, seg = 96) {
  const m = new Mesh(new LatheGeometry(pts.map(p => new Vector2(p[0], p[1])), seg), mat);
  m.castShadow = true; m.receiveShadow = true;
  return m;
}

export async function create(stage, opts = {}) {
  const renderer = new WebGLRenderer({ antialias: true, alpha: true, powerPreference: 'high-performance' });
  renderer.setClearColor(0x000000, 0);
  renderer.outputColorSpace = SRGBColorSpace;
  renderer.toneMapping = ACESFilmicToneMapping;
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = VSMShadowMap;
  const gl = renderer.getContext();
  const maxTex = gl.getParameter(gl.MAX_TEXTURE_SIZE);
  const maxRb = gl.getParameter(gl.MAX_RENDERBUFFER_SIZE);

  const frame = document.createElement('div');
  frame.className = 'mk-frame';
  frame.style.cssText = 'position:relative;overflow:hidden;border-radius:14px;touch-action:none';
  renderer.domElement.style.cssText = 'display:block;width:100%;height:100%';
  frame.append(renderer.domElement);
  stage.append(frame);

  const scene = new Scene();
  const pm = new PMREMGenerator(renderer);
  scene.environment = pm.fromScene(new RoomEnvironment(), 0.04).texture;
  const camera = new PerspectiveCamera(28, 1, 0.05, 60);
  const controls = new OrbitControls(camera, renderer.domElement);
  controls.enableDamping = true; controls.dampingFactor = 0.08; controls.enablePan = false;
  controls.rotateSpeed = 0.8;

  const key = new DirectionalLight(0xffffff, 2.6);
  key.castShadow = true;
  key.shadow.mapSize.set(1024, 1024); key.shadow.blurSamples = 20;
  key.shadow.camera.left = -2.2; key.shadow.camera.right = 2.2; key.shadow.camera.top = 2.2; key.shadow.camera.bottom = -2.2;
  key.shadow.camera.near = 0.5; key.shadow.camera.far = 14;
  key.shadow.radius = 9; key.shadow.bias = -0.0006; key.shadow.normalBias = 0.015;
  const rim = new DirectionalLight(0xffffff, 1.1);
  rim.position.set(3, 2.5, -3.5);
  scene.add(key, rim, key.target);

  const chao = new Mesh(new PlaneGeometry(14, 14).rotateX(-Math.PI / 2), new ShadowMaterial({ opacity: 0.3 }));
  chao.receiveShadow = true;
  scene.add(chao);
  // sombra de contato (mancha suave logo embaixo do produto)
  const cv = document.createElement('canvas'); cv.width = cv.height = 256;
  { const c = cv.getContext('2d'), g = c.createRadialGradient(128, 128, 8, 128, 128, 126); g.addColorStop(0, 'rgba(0,0,0,.55)'); g.addColorStop(.55, 'rgba(0,0,0,.22)'); g.addColorStop(1, 'rgba(0,0,0,0)'); c.fillStyle = g; c.fillRect(0, 0, 256, 256); }
  const contatoTex = new CanvasTexture(cv);
  const contato = new Mesh(new PlaneGeometry(1, 1).rotateX(-Math.PI / 2), new MeshBasicMaterial({ map: contatoTex, transparent: true, depthWrite: false, opacity: 0.75 }));
  contato.position.y = 0.002; contato.renderOrder = -1;
  scene.add(contato);
  const parede = new Mesh(new PlaneGeometry(14, 14), new ShadowMaterial({ opacity: 0.2 }));
  parede.receiveShadow = true; parede.position.z = -0.12; parede.visible = false;
  scene.add(parede);

  const state = {
    produto: 'caneca', corpo: '#ffffff', sec: '#ffffff', aca: 'brilhante',
    arte: { ajuste: 'preencher', escala: 100, x: 0, y: 0, rot: 0, espelhar: false, area: 'frente' },
    texto: { ativo: false, conteudo: 'Seu nome', fonte: 'Great Vibes', cor: '#c2336a', contorno: '', tam: 24, x: 0, y: 0, rot: 0 },
    cena: { fundo: 'gradiente', c1: '#fdeeea', c2: '#f4c6d3', luz: 'estudio', sombra: true, prop: '1:1' },
  };
  let artImg = null, bgImg = null, atual = null, modoArte = false, sujo = true, rodando = false, tween = null, giro = false, estaGravando = false;

  /* ------------------------------------------------------------ arte de exemplo */
  function arteExemplo() {
    const c = document.createElement('canvas'); c.width = 1400; c.height = 900;
    const x = c.getContext('2d');
    const g = x.createLinearGradient(0, 0, 1400, 900); g.addColorStop(0, '#c2336a'); g.addColorStop(1, '#e8a33d');
    x.fillStyle = g; x.beginPath(); x.roundRect(20, 20, 1360, 860, 90); x.fill();
    x.strokeStyle = 'rgba(255,255,255,.85)'; x.lineWidth = 8; x.beginPath(); x.roundRect(60, 60, 1280, 780, 64); x.stroke();
    x.fillStyle = '#fff'; x.textAlign = 'center'; x.textBaseline = 'middle';
    x.font = '260px "Great Vibes", cursive'; x.fillText('Sua arte', 700, 360);
    x.font = '260px "Great Vibes", cursive'; x.fillText('aqui', 700, 580);
    x.font = '700 48px "Nunito Sans", sans-serif'; x.fillStyle = 'rgba(255,255,255,.9)'; x.fillText('ENVIE UM PNG COM FUNDO TRANSPARENTE', 700, 770);
    for (const [px, py, r] of [[190, 200, 34], [1210, 190, 26], [1230, 700, 38], [170, 690, 24]]) { x.fillStyle = 'rgba(255,255,255,.9)'; x.beginPath(); for (let i = 0; i < 10; i++) { const a = i * Math.PI / 5 - Math.PI / 2, rr = i % 2 ? r * .45 : r; x.lineTo(px + Math.cos(a) * rr, py + Math.sin(a) * rr); } x.closePath(); x.fill(); }
    return c;
  }
  let exemplo = null;
  const fonte = () => artImg || (exemplo ??= arteExemplo());

  /* ------------------------------------------------------------ pintura da textura */
  function desenharCamadas(ctx, r) {   // r = [x, y, w, h] da área de impressão em pixels da textura
    const [rx, ry, rw, rh] = r, a = state.arte, img = fonte();
    ctx.save();
    ctx.beginPath(); ctx.rect(rx, ry, rw, rh); ctx.clip();
    const iw = img.width, ih = img.height;
    if (a.ajuste === 'repetir') {
      const s = (rw / 4) / iw * (a.escala / 100);
      const p = ctx.createPattern(img, 'repeat');
      ctx.translate(rx + rw / 2 + a.x / 100 * rw, ry + rh / 2 + a.y / 100 * rh);
      ctx.rotate(a.rot * Math.PI / 180); ctx.scale(a.espelhar ? -s : s, s);
      ctx.fillStyle = p; ctx.fillRect(-rw * 3 / s, -rh * 3 / s, rw * 6 / s, rh * 6 / s);
    } else {
      const base = a.ajuste === 'ajustar' ? Math.min(rw / iw, rh / ih) : Math.max(rw / iw, rh / ih);
      const s = base * a.escala / 100;
      ctx.translate(rx + rw / 2 + a.x / 100 * rw, ry + rh / 2 + a.y / 100 * rh);
      ctx.rotate(a.rot * Math.PI / 180); ctx.scale(a.espelhar ? -s : s, s);
      ctx.drawImage(img, -iw / 2, -ih / 2);
    }
    ctx.restore();
    const t = state.texto;
    if (t.ativo && t.conteudo.trim()) {
      ctx.save();
      ctx.beginPath(); ctx.rect(rx, ry, rw, rh); ctx.clip();
      const px = Math.max(8, rh * t.tam / 100);
      ctx.translate(rx + rw / 2 + t.x / 100 * rw, ry + rh / 2 + t.y / 100 * rh); ctx.rotate(t.rot * Math.PI / 180);
      ctx.font = `${t.fonte === 'Nunito Sans' ? '800 ' : ''}${px}px "${t.fonte}", sans-serif`;
      ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.lineJoin = 'round';
      const linhas = t.conteudo.split('\n').slice(0, 4), lh = px * 1.12, y0 = -(linhas.length - 1) * lh / 2;
      linhas.forEach((l, i) => {
        if (t.contorno) { ctx.strokeStyle = t.contorno; ctx.lineWidth = px * 0.11; ctx.strokeText(l, 0, y0 + i * lh); }
        ctx.fillStyle = t.cor; ctx.fillText(l, 0, y0 + i * lh);
      });
      ctx.restore();
    }
  }
  const emVolta = P => !!(P.def.volta && state.arte.area === 'volta');
  function desenharNaVolta(ctx, P) {   // a arte que passa da emenda da textura continua do outro lado
    const r = retanguloImpressao(P);
    desenharCamadas(ctx, r);
    if (r[0] < 0) desenharCamadas(ctx, [r[0] + P.W, r[1], r[2], r[3]]);
    if (r[0] + r[2] > P.W) desenharCamadas(ctx, [r[0] - P.W, r[1], r[2], r[3]]);
  }
  function retanguloImpressao(P) {   // em pixels da textura
    if (P.def.tipo === 'cilindro') {
      if (emVolta(P)) {   // pode começar antes da borda da textura: quem desenha repete a arte uma volta à direita
        const pw = P.def.volta / 360, centro = (P.def.alca + 0.5) % 1;
        return [P.W * (centro - pw / 2), P.H * P.def.py, P.W * pw, P.H * P.def.ph];
      }
      const pw = P.def.ang / 360;
      return [P.W * (0.5 - pw / 2), P.H * P.def.py, P.W * pw, P.H * P.def.ph];
    }
    const [fx, fy, fw, fh] = P.def.rect;
    return [P.W * fx, P.H * fy, P.W * fw, P.H * fh];
  }
  function pintar() {
    if (!atual) return;
    const P = atual, { ctx, W, H } = P, def = P.def;
    ctx.clearRect(0, 0, W, H);
    if (def.tipo === 'camiseta') {
      pintarCamiseta(P);
    } else {
      if (P.vidro) { ctx.globalAlpha = 0.16; ctx.fillStyle = state.corpo; ctx.fillRect(0, 0, W, H); ctx.globalAlpha = 1; }
      else { ctx.fillStyle = state.corpo; ctx.fillRect(0, 0, W, H); }
      desenharNaVolta(ctx, P);
    }
    if (P.corpoCor) P.corpoCor.color.set(state.corpo);
    P.tex.needsUpdate = true;
    if (P.tex2) P.tex2.needsUpdate = true;
    if (opts.aoPintar) opts.aoPintar();
    pedir();
  }
  function pintarCamiseta(P) {
    const { ctx, W, H } = P;
    const p = new Path2D();
    const X = v => v * W, Y = v => v * H;
    p.moveTo(X(.36), Y(.045)); p.quadraticCurveTo(X(.5), Y(.16), X(.64), Y(.045));
    p.lineTo(X(.80), Y(.095)); p.quadraticCurveTo(X(.90), Y(.18), X(.985), Y(.31));
    p.lineTo(X(.865), Y(.425)); p.quadraticCurveTo(X(.82), Y(.37), X(.785), Y(.345));
    p.quadraticCurveTo(X(.79), Y(.66), X(.775), Y(.955)); p.quadraticCurveTo(X(.5), Y(.975), X(.225), Y(.955));
    p.quadraticCurveTo(X(.21), Y(.66), X(.215), Y(.345)); p.quadraticCurveTo(X(.18), Y(.37), X(.135), Y(.425));
    p.lineTo(X(.015), Y(.31)); p.quadraticCurveTo(X(.10), Y(.18), X(.20), Y(.095)); p.closePath();
    ctx.save(); ctx.fillStyle = state.corpo; ctx.fill(p);
    ctx.clip(p);
    // ruguinhas e volume do tecido
    const g = ctx.createLinearGradient(0, 0, W, 0); g.addColorStop(0, 'rgba(0,0,0,.10)'); g.addColorStop(.25, 'rgba(0,0,0,0)'); g.addColorStop(.75, 'rgba(0,0,0,0)'); g.addColorStop(1, 'rgba(0,0,0,.12)');
    ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
    ctx.strokeStyle = 'rgba(0,0,0,.05)'; ctx.lineWidth = 3;
    for (let i = 0; i < 9; i++) { ctx.beginPath(); ctx.moveTo(X(.25 + i * .06), Y(.9)); ctx.quadraticCurveTo(X(.27 + i * .06), Y(.7), X(.24 + i * .065), Y(.5)); ctx.stroke(); }
    desenharCamadas(ctx, retanguloImpressao(P));
    ctx.restore();
    // gola e costuras
    ctx.save(); ctx.strokeStyle = state.sec; ctx.lineWidth = W * 0.026; ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(X(.36), Y(.045)); ctx.quadraticCurveTo(X(.5), Y(.16), X(.64), Y(.045)); ctx.stroke();
    ctx.strokeStyle = 'rgba(0,0,0,.18)'; ctx.setLineDash([10, 9]); ctx.lineWidth = 2.5;
    ctx.beginPath(); ctx.moveTo(X(.025), Y(.315)); ctx.lineTo(X(.145), Y(.435)); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(X(.975), Y(.315)); ctx.lineTo(X(.855), Y(.435)); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(X(.225), Y(.94)); ctx.quadraticCurveTo(X(.5), Y(.96), X(.775), Y(.94)); ctx.stroke();
    ctx.restore();
  }

  /* ------------------------------------------------------------ materiais */
  const regMats = [];
  function mat(cor, p = {}, classe = MeshPhysicalMaterial) {
    const m = new classe({ color: cor, ...p });
    regMats.push(m);
    return m;
  }
  function canvasTex(W, H) {
    const c = document.createElement('canvas'); c.width = W; c.height = H;
    const t = new CanvasTexture(c); t.colorSpace = SRGBColorSpace; t.anisotropy = Math.min(16, renderer.capabilities.getMaxAnisotropy());
    return { cv: c, ctx: c.getContext('2d'), tex: t, W, H };
  }
  function aplicarAcabamento() {
    if (!atual) return;
    const f = ACABAMENTOS[state.aca] || ACABAMENTOS.brilhante;
    for (const m of atual.corpoMats) Object.assign(m, f.p);
    for (const fn of atual.secFns) fn(state.sec, f);
    for (const m of atual.corpoMats) m.needsUpdate = true;
  }
  function aplicarLuz() {
    const L = LUZES[state.cena.luz] || LUZES.estudio;
    key.intensity = L.key; rim.intensity = L.rim; key.color.set(L.tom);
    key.position.set(...L.kp);
    if (atual && atual.parede) key.position.set(L.kp[0] * 0.75, L.kp[1], Math.max(L.kp[2], 3.8));   // peças planas: luz mais de frente (luz rasante vira "sujeira" nas dobras)
    renderer.toneMappingExposure = L.exp;
    for (const m of regMats) m.envMapIntensity = L.env;
    chao.visible = state.cena.sombra && !(atual && atual.parede);
    contato.visible = state.cena.sombra && !(atual && atual.parede);
    parede.visible = state.cena.sombra && !!(atual && atual.parede);
    pedir();
  }

  /* ------------------------------------------------------------ construtores */
  function cilindroBase(P, rTop, rBot, h, opt = {}) {
    const circ = TAU * (rTop + rBot) / 2, W = Math.min(3072, maxTex), H = Math.round(W * h / circ);
    const T = canvasTex(W, H);
    Object.assign(P, T);
    const geo = new CylinderGeometry(rTop, rBot, h, 128, 1, true, Math.PI, TAU);
    const m = mat(0xffffff, { map: T.tex, ...(opt.vidro ? { transparent: true, side: FrontSide, depthWrite: false } : {}) });
    P.corpoMats.push(m);
    const corpo = new Mesh(geo, m);
    corpo.position.y = h / 2; corpo.castShadow = !opt.vidro; corpo.receiveShadow = true;
    P.group.add(corpo);
    if (opt.vidro) {   // face de dentro (vê-se a arte espelhada através do vidro)
      const mi = mat(0xffffff, { map: T.tex, transparent: true, side: BackSide, depthWrite: false });
      P.corpoMats.push(mi);
      const dentro = new Mesh(geo, mi);
      dentro.position.y = h / 2; dentro.renderOrder = -1;
      P.group.add(dentro);
    }
    return corpo;
  }
  const construtores = {
    caneca(P) {
      const rT = 0.42, rB = 0.39, h = 0.95, parede = 0.03;
      cilindroBase(P, rT, rB, h);
      const sec = mat(0xffffff, { roughness: 0.14, clearcoat: 1, clearcoatRoughness: 0.06 });
      const interno = mat(0xffffff, { roughness: 0.2, clearcoat: 0.8, side: BackSide });
      const piso = mat(0xffffff, { roughness: 0.2, clearcoat: 0.8 });
      P.secFns.push((c, f) => { sec.color.set(c); interno.color.set(c); piso.color.set(c); Object.assign(sec, f.p.metalness ? {} : { roughness: f.p.roughness < .4 ? .14 : .7, clearcoat: f.p.clearcoat }); });
      const inner = new Mesh(new CylinderGeometry(rT - parede, rB - parede, h - 0.04, 96, 1, true), interno);
      inner.position.y = h / 2 - 0.01; inner.receiveShadow = true;
      const bico = new Mesh(new TorusGeometry(rT - parede / 2, parede / 2, 20, 128).rotateX(Math.PI / 2), sec);
      bico.position.y = h; bico.castShadow = true;
      const base = disco(rB - parede, 0.04, piso);
      const fundo = new Mesh(new CylinderGeometry(rB, rB - 0.005, 0.012, 96), sec); fundo.position.y = 0.006;
      // alça: as pontas entram na parede da caneca (antes ficava um vão entre a alça e o corpo)
      const pAlca = arco(rT * 0.93, h * 0.54, 0.40, h * 0.325, -1.42, 1.42, 0.85);
      const rAlt = y => rB + (rT - rB) * y / h;
      const [xi, yi] = pAlca[0], [xf, yf] = pAlca[pAlca.length - 1];
      pAlca.unshift([rAlt(yi) - 0.04, yi + 0.012], [(rAlt(yi) + xi) / 2, yi]);
      pAlca.push([(rAlt(yf) + xf) / 2, yf], [rAlt(yf) - 0.04, yf - 0.012]);
      const alca = curva(pAlca, 0.05, sec, 128);
      P.group.add(inner, bico, base, fundo, alca);
    },
    termico(P) {
      const rT = 0.43, rB = 0.31, h = 1.28, y0 = 0.085;
      const corpo = cilindroBase(P, rT, rB, h);
      corpo.position.y = y0 + h / 2;
      const sec = mat(0x2a2a2e, { metalness: 0, roughness: 0.5 });
      P.secFns.push((c, f) => { sec.color.set(c); sec.metalness = f.p.metalness * 0.5; sec.roughness = Math.max(0.3, f.p.roughness); });
      const base = lathe([[0.001, 0], [rB * 0.97, 0], [rB * 1.005, 0.012], [rB * 1.01, y0 - 0.012], [rB * 0.995, y0]], sec);
      const tampa = lathe([[rT * 1.005, y0 + h - 0.01], [rT * 1.02, y0 + h + 0.015], [rT * 1.02, y0 + h + 0.07], [rT * 0.93, y0 + h + 0.10], [rT * 0.85, y0 + h + 0.125], [0.12, y0 + h + 0.135], [0.001, y0 + h + 0.135]], sec);
      const canudo = mat(0xffffff, { roughness: 0.25, transparent: true, opacity: 0.85 }); regMats.push(canudo);
      const palha = new Mesh(new CylinderGeometry(0.026, 0.026, 0.62, 20), canudo);
      palha.position.set(0.1, y0 + h + 0.135 + 0.26, 0); palha.rotation.z = -0.08; palha.castShadow = true;
      const alca = curva(arco(rT * 0.80, y0 + h * 0.56, 0.42, h * 0.31, -1.4, 1.4, 0.7).map(([x, y]) => [x + (0.5 - (y - y0) / h) * 0.12, y]), 0.044, sec, 96);
      P.group.add(base, tampa, palha, alca);
    },
    longdrink(P) {
      const rT = 0.37, rB = 0.325, h = 1.35, y0 = 0.07;
      const corpo = cilindroBase(P, rT, rB, h, { vidro: true });
      corpo.position.y = y0 + h / 2; P.group.children[1].position.y = y0 + h / 2;
      P.vidro = true;
      const vidro = mat(0xffffff, { roughness: 0.04, metalness: 0, clearcoat: 1, transparent: true, opacity: 0.32, depthWrite: false });
      P.secFns.push(() => {});
      const fundo = new Mesh(new CylinderGeometry(rB * 1.0, rB * 0.98, y0, 96), vidro); fundo.position.y = y0 / 2; fundo.renderOrder = 1;
      const aro = new Mesh(new TorusGeometry(rT, 0.012, 14, 128).rotateX(Math.PI / 2), vidro); aro.position.y = y0 + h; aro.renderOrder = 1;
      P.group.add(fundo, aro);
    },
    squeeze(P) {
      const r = 0.31, h = 1.22, y0 = 0.03;
      const corpo = cilindroBase(P, r, r, h);
      corpo.position.y = y0 + h / 2;
      const sec = mat(0xc2336a, { roughness: 0.3, clearcoat: 0.6 });
      P.secFns.push((c, f) => { sec.color.set(c); sec.roughness = f.p.roughness < 0.4 ? 0.3 : 0.7; sec.clearcoat = f.p.clearcoat * 0.6; });
      const corpoMat = P.corpoMats[0];
      const ombro = [];
      for (let i = 0; i <= 14; i++) { const t = i / 14, e = Math.sin(t * Math.PI / 2); ombro.push([r - (r - 0.135) * (1 - Math.cos(t * Math.PI / 2)) * 1, y0 + h + 0.20 * e]); }
      const corpoPlano = mat(0xffffff, {}); P.corpoMats.push(corpoPlano); P.corpoCor = corpoPlano;
      const sh = lathe([[r, y0 + h - 0.002], ...ombro.slice(1), [0.135, y0 + h + 0.215]], corpoPlano); P.group.add(sh);
      const fundo = lathe([[0.001, 0], [r * 0.9, 0], [r * 0.99, 0.012], [r, y0]], corpoPlano);
      const tampa = lathe([[0.15, y0 + h + 0.20], [0.158, y0 + h + 0.215], [0.158, y0 + h + 0.34], [0.14, y0 + h + 0.355], [0.095, y0 + h + 0.37], [0.085, y0 + h + 0.44], [0.07, y0 + h + 0.47], [0.001, y0 + h + 0.47]], sec);
      P.group.add(fundo, tampa);
    },
    garrafa(P) {
      const r = 0.29, h = 1.3, y0 = 0.07;
      const corpo = cilindroBase(P, r, r, h);
      corpo.position.y = y0 + h / 2;
      const sec = mat(0x2a2a2e, { roughness: 0.55 });
      P.secFns.push((c, f) => { sec.color.set(c); sec.roughness = f.p.metalness ? Math.max(.4, f.p.roughness) : f.p.roughness; sec.metalness = f.p.metalness * 0.5; });
      const lisa = mat(0xffffff, {}); P.corpoMats.push(lisa); P.corpoCor = lisa;
      const base = lathe([[0.001, 0], [r * 0.93, 0], [r * 1.0, 0.014], [r * 1.02, y0 - 0.01], [r * 1.0, y0]], sec);
      const ombro = [];
      for (let i = 0; i <= 12; i++) { const t = i / 12; ombro.push([r - (r - 0.205) * Math.pow(t, 1.6) * 1, y0 + h + 0.115 * Math.sin(t * Math.PI / 2)]); }
      const topo = lathe([[r, y0 + h - 0.002], ...ombro.slice(1)], lisa);
      const tampa = lathe([[0.21, y0 + h + 0.105], [0.222, y0 + h + 0.12], [0.222, y0 + h + 0.30], [0.205, y0 + h + 0.325], [0.17, y0 + h + 0.34], [0.001, y0 + h + 0.34]], sec);
      const argola = new Mesh(new TorusGeometry(0.115, 0.022, 16, 48, Math.PI * 1.05).rotateZ(-Math.PI * 0.025), sec);
      argola.position.set(0, y0 + h + 0.30, 0); argola.rotation.set(0, Math.PI / 2, 0); argola.castShadow = true;
      argola.geometry.rotateZ(0);
      P.group.add(base, topo, tampa, argola);
    },
    camiseta(P) {
      const W = Math.min(2048, maxTex), H = Math.round(W * 1.1), T = canvasTex(W, H);
      Object.assign(P, T);
      const ruido = document.createElement('canvas'); ruido.width = ruido.height = 256;
      { const c = ruido.getContext('2d'), im = c.createImageData(256, 256); for (let i = 0; i < im.data.length; i += 4) { const v = 120 + Math.random() * 100; im.data[i] = im.data[i + 1] = im.data[i + 2] = v; im.data[i + 3] = 255; } c.putImageData(im, 0, 0); }
      const bump = new CanvasTexture(ruido); bump.wrapS = bump.wrapT = RepeatWrapping; bump.repeat.set(22, 24);
      const m = mat(0xffffff, { map: T.tex, alphaTest: 0.5, alphaToCoverage: true, side: DoubleSide, roughness: 0.93, bumpMap: bump, bumpScale: 0.55, sheen: 0.35, sheenRoughness: 0.9, sheenColor: 0xffffff });
      P.corpoMats.push(m);
      const g = new PlaneGeometry(2.0, 2.2, 90, 99);
      const pos = g.attributes.position;
      for (let i = 0; i < pos.count; i++) {
        const x = pos.getX(i), y = pos.getY(i);
        const dobras = 0.022 * Math.sin(x * 5.2 + y * 1.6) + 0.014 * Math.sin(y * 9 - x * 3.1) + 0.012 * Math.sin(x * 13 + 1.3);
        const peito = 0.07 * Math.exp(-((x * x) / 0.38 + ((y + 0.1) * (y + 0.1)) / 0.9));
        const manga = 0.05 * Math.pow(Math.abs(x) / 1.0, 3) * (y > 0.1 ? 1 : 0.3);
        pos.setZ(i, dobras + peito - manga);
      }
      g.computeVertexNormals();
      const t = new Mesh(g, m); t.castShadow = true; t.receiveShadow = false;   // sem sombra nela mesma: o volume vem das normais (evita manchas)
      t.position.y = 1.1;
      P.group.add(t);
      P.parede = true;
      P.secFns.push(() => {});
    },
    azulejo(P) { placa(P, 1, 1, false); },
    quadro(P) { placa(P, 0.78, 1, true); },
  };
  function placa(P, w, h, moldura) {
    const esp = moldura ? 0.05 : 0.05;
    const W = Math.min(2048, maxTex), H = Math.round(W * h / w), T = canvasTex(W, H);
    Object.assign(P, T);
    const frente = mat(0xffffff, { map: T.tex }); P.corpoMats.push(frente);
    const borda = mat(0xf1efe9, { roughness: 0.6 });
    const lateral = moldura ? borda : borda;
    P.secFns.push((c, f) => { borda.color.set(c); borda.roughness = moldura ? (f.p.roughness < 0.4 ? 0.35 : 0.7) : 0.6; });
    if (moldura) {
      const f = 0.07, mw = w + f * 2, mh = h + f * 2;
      const fundoM = mat(0xffffff, { roughness: 0.9 });
      const quadro = new Mesh(new BoxGeometry(w, h, 0.02), [fundoM, fundoM, fundoM, fundoM, frente, fundoM]);
      quadro.position.set(0, h / 2 + f + 0.0, 0); quadro.castShadow = true; quadro.receiveShadow = true;
      const mk = (bw, bh, x, y) => { const m = new Mesh(new BoxGeometry(bw, bh, 0.09), borda); m.position.set(x, y + f + h / 2 - h / 2 + h / 2 - h / 2, 0.035); m.castShadow = true; m.receiveShadow = true; return m; };
      const yc = h / 2 + f;
      const sup = new Mesh(new BoxGeometry(mw, f, 0.09), borda); sup.position.set(0, yc + h / 2 + f / 2, 0.02);
      const inf = new Mesh(new BoxGeometry(mw, f, 0.09), borda); inf.position.set(0, yc - h / 2 - f / 2, 0.02);
      const esq = new Mesh(new BoxGeometry(f, h, 0.09), borda); esq.position.set(-w / 2 - f / 2, yc, 0.02);
      const dir = new Mesh(new BoxGeometry(f, h, 0.09), borda); dir.position.set(w / 2 + f / 2, yc, 0.02);
      for (const m of [sup, inf, esq, dir]) { m.castShadow = true; m.receiveShadow = true; }
      P.group.add(quadro, sup, inf, esq, dir);
      P.group.position.z = 0;
    } else {
      const m = new Mesh(new BoxGeometry(w, h, esp), [lateral, lateral, lateral, lateral, frente, lateral]);
      m.position.y = h / 2 + 0.02; m.castShadow = true; m.receiveShadow = true;
      P.group.add(m);
    }
    P.parede = true;
  }

  /* ------------------------------------------------------------ montagem do produto */
  function montar(id, manter = false) {
    const def = PRODUTOS[id];
    if (atual) { scene.remove(atual.group); atual.group.traverse(o => { o.geometry?.dispose?.(); }); regMats.splice(0, regMats.length); }
    const P = { id, def, group: new Group(), corpoMats: [], secFns: [], vidro: false, parede: false };
    construtores[id](P);
    scene.add(P.group);
    atual = P;
    const bb = new Box3().setFromObject(P.group), tam = bb.getSize(new Vector3()), c = bb.getCenter(new Vector3());
    P.bbox = { tam, c, min: bb.min.clone() };
    contato.scale.setScalar(Math.max(tam.x, tam.z) * 1.9);
    contato.position.x = c.x; contato.position.z = c.z;
    contato.material.opacity = 0.75;
    if (P.parede) parede.position.z = -0.14;
    aplicarAcabamento(); aplicarLuz(); pintar();
    enquadrar(!manter);
  }
  function limites() {
    const t = atual.bbox.tam, plano = atual.parede;
    return { w: Math.max(t.x, plano ? 0 : t.z), h: t.y };
  }
  function enquadrar(resetar = true) {
    if (!atual) return;
    const { w, h } = limites(), c = atual.bbox.c;
    const asp = camera.aspect, tv = Math.tan(MathUtils.degToRad(camera.fov) / 2);
    const d = Math.max((h / 2) / tv, (w / 2) / (tv * asp)) * (atual.parede ? 1.4 : 1.42) + (atual.bbox.tam.z / 2);
    controls.target.set(c.x, atual.bbox.min.y + h * 0.48, c.z);
    controls.minDistance = d * 0.45; controls.maxDistance = d * 2.2;
    if (resetar) { const dir = new Vector3().setFromSphericalCoords(1, MathUtils.degToRad(atual.parede ? 86 : 79), MathUtils.degToRad(atual.parede ? 0 : -16)); camera.position.copy(controls.target).addScaledVector(dir, d); }
    else { const dir = camera.position.clone().sub(controls.target).normalize(); camera.position.copy(controls.target).addScaledVector(dir, d); }
    atual.dist = d;
    if (atual.parede) { controls.minAzimuthAngle = -0.9; controls.maxAzimuthAngle = 0.9; controls.minPolarAngle = 0.9; controls.maxPolarAngle = 1.9; }
    else { controls.minAzimuthAngle = -Infinity; controls.maxAzimuthAngle = Infinity; controls.minPolarAngle = 0.12; controls.maxPolarAngle = Math.PI / 2 + 0.08; }
    controls.update(); pedir();
  }

  /* ------------------------------------------------------------ vistas e animação */
  const VISTAS = { frente: [0, 80], esquerda: [-36, 78], direita: [36, 78], lateral: [90, 82], costas: [180, 80], topo: [0, 28] };
  function vista(nome) {
    const v = VISTAS[nome]; if (!v) return;
    let [az, po] = v;
    if (atual?.parede) { az = Math.max(-18, Math.min(18, az * 0.5)); po = Math.max(60, Math.min(95, po)); if (nome === 'costas' || nome === 'lateral') return; }
    const sph = new Spherical().setFromVector3(camera.position.clone().sub(controls.target));
    const de = { t: sph.theta, p: sph.phi }, para = { t: MathUtils.degToRad(az), p: MathUtils.degToRad(po) };
    let dt = para.t - de.t; dt = Math.atan2(Math.sin(dt), Math.cos(dt));
    tween = { t0: performance.now(), dur: 650, de, dt, dp: para.p - de.p, raio: sph.radius, alvo: atual.dist };
    pedir();
  }
  function passoTween(agora) {
    if (!tween) return false;
    const k = Math.min(1, (agora - tween.t0) / tween.dur), e = k < .5 ? 2 * k * k : 1 - Math.pow(-2 * k + 2, 2) / 2;
    const sph = new Spherical(MathUtils.lerp(tween.raio, tween.alvo, e), tween.de.p + tween.dp * e, tween.de.t + tween.dt * e);
    camera.position.setFromSpherical(sph).add(controls.target);
    controls.update();
    if (k >= 1) tween = null;
    return true;
  }

  /* ------------------------------------------------------------ laço de desenho sob demanda */
  function pedir() { sujo = true; if (!rodando) { rodando = true; requestAnimationFrame(laco); } }
  let ultimo = 0;
  function laco(agora) {
    const dt = Math.min(0.05, (agora - ultimo) / 1000 || 0.016); ultimo = agora;
    let anima = false;
    if (passoTween(agora)) anima = true;
    if (giro && !modoArte && !atual?.parede) { const s = new Spherical().setFromVector3(camera.position.clone().sub(controls.target)); s.theta -= dt * 0.6; camera.position.setFromSpherical(s).add(controls.target); anima = true; }
    if (controls.update()) anima = true;
    renderer.render(scene, camera);
    sujo = false;
    if (anima || sujo || giro || tween || estaGravando) requestAnimationFrame(laco); else rodando = false;
  }
  controls.addEventListener('change', pedir);
  controls.addEventListener('start', () => { tween = null; });

  /* ------------------------------------------------------------ tamanho/proporção */
  function ajustar() {
    const [pw, ph] = PROPORCOES[state.cena.prop] || [1, 1];
    const bw = stage.clientWidth, bh = stage.clientHeight || bw;
    if (!bw) return;
    let w = bw, h = bw * ph / pw;
    if (h > bh) { h = bh; w = bh * pw / ph; }
    w = Math.floor(w); h = Math.floor(h);
    frame.style.width = w + 'px'; frame.style.height = h + 'px';
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    renderer.setSize(w, h, false);
    camera.aspect = w / h; camera.updateProjectionMatrix();
    enquadrar(false);
  }
  const ro = new ResizeObserver(ajustar); ro.observe(stage);

  /* ------------------------------------------------------------ fundo (CSS na tela, 2D na exportação) */
  function pintarFundo(ctx, w, h) {
    const c = state.cena;
    if (c.fundo === 'transparente') return;
    if (c.fundo === 'imagem' && bgImg) {
      const s = Math.max(w / bgImg.width, h / bgImg.height);
      ctx.drawImage(bgImg, (w - bgImg.width * s) / 2, (h - bgImg.height * s) / 2, bgImg.width * s, bgImg.height * s);
    } else if (c.fundo === 'gradiente') {
      const g = ctx.createLinearGradient(0, 0, w * 0.35, h); g.addColorStop(0, c.c1); g.addColorStop(1, c.c2);
      ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    } else { ctx.fillStyle = c.c1; ctx.fillRect(0, 0, w, h); }
  }
  let bgUrl = null;
  function fundoCSS() {
    const c = state.cena;
    frame.style.background = '';
    frame.style.backgroundImage = '';
    if (c.fundo === 'transparente') {
      frame.style.background = 'repeating-conic-gradient(#e9e4e6 0% 25%, #ffffff 0% 50%) 50% / 22px 22px';
    } else if (c.fundo === 'imagem' && bgUrl) {
      frame.style.background = `center / cover no-repeat url("${bgUrl}")`;
    } else if (c.fundo === 'gradiente') {
      frame.style.background = `linear-gradient(160deg, ${c.c1}, ${c.c2})`;
    } else frame.style.background = c.c1;
  }

  /* ------------------------------------------------------------ exportação */
  function renderizarEm(w, h, transparente) {
    const rw = renderer.getSize(new Vector2()), pr = renderer.getPixelRatio();
    renderer.setPixelRatio(1); renderer.setSize(w, h, false);
    camera.aspect = w / h; camera.updateProjectionMatrix();
    renderer.render(scene, camera);
    const out = document.createElement('canvas'); out.width = w; out.height = h;
    const ctx = out.getContext('2d');
    if (!transparente) pintarFundo(ctx, w, h);
    ctx.drawImage(renderer.domElement, 0, 0, w, h);
    renderer.setPixelRatio(pr); renderer.setSize(rw.x, rw.y, false);
    camera.aspect = rw.x / rw.y; camera.updateProjectionMatrix();
    pedir();
    return out;
  }
  function dimensoes(lado) {
    const [pw, ph] = PROPORCOES[state.cena.prop] || [1, 1];
    const lim = Math.min(maxRb, maxTex, 4096);
    const L = Math.min(lado, lim);
    return pw >= ph ? [L, Math.round(L * ph / pw)] : [Math.round(L * pw / ph), L];
  }
  async function exportarPNG({ lado = 2048, transparente = false } = {}) {
    await document.fonts?.ready;
    const [w, h] = dimensoes(lado);
    const cvs = renderizarEm(w, h, transparente || state.cena.fundo === 'transparente');
    return new Promise(ok => cvs.toBlob(ok, 'image/png'));
  }
  async function gravarGiro(segundos = 6, aoProgresso) {
    if (!window.MediaRecorder) throw new Error('Este navegador não grava vídeo.');
    const [w, h] = dimensoes(1080);
    const comp = document.createElement('canvas'); comp.width = w; comp.height = h;
    const cx = comp.getContext('2d');
    const tipos = ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm', 'video/mp4'];
    const tipo = tipos.find(t => MediaRecorder.isTypeSupported(t)) || '';
    const rec = new MediaRecorder(comp.captureStream(30), tipo ? { mimeType: tipo, videoBitsPerSecond: 6e6 } : {});
    const partes = []; rec.ondataavailable = e => e.data.size && partes.push(e.data);
    const fim = new Promise(ok => { rec.onstop = ok; });
    const sph0 = new Spherical().setFromVector3(camera.position.clone().sub(controls.target));
    const sz = renderer.getSize(new Vector2()), pr = renderer.getPixelRatio();
    estaGravando = true; tween = null;
    renderer.setPixelRatio(1); renderer.setSize(w, h, false); camera.aspect = w / h; camera.updateProjectionMatrix();
    rec.start();
    const t0 = performance.now();
    await new Promise(ok => {
      const passo = agora => {
        const k = Math.min(1, (agora - t0) / (segundos * 1000));
        const s = new Spherical(sph0.radius, sph0.phi, sph0.theta - k * TAU);
        camera.position.setFromSpherical(s).add(controls.target); camera.lookAt(controls.target);
        renderer.render(scene, camera);
        cx.clearRect(0, 0, w, h); if (state.cena.fundo !== 'transparente') pintarFundo(cx, w, h); else { cx.fillStyle = '#fff'; cx.fillRect(0, 0, w, h); }
        cx.drawImage(renderer.domElement, 0, 0, w, h);
        aoProgresso?.(k);
        if (k < 1) requestAnimationFrame(passo); else ok();
      };
      requestAnimationFrame(passo);
    });
    rec.stop(); await fim;
    estaGravando = false;
    renderer.setPixelRatio(pr); renderer.setSize(sz.x, sz.y, false); camera.aspect = sz.x / sz.y; camera.updateProjectionMatrix();
    camera.position.setFromSpherical(sph0).add(controls.target); controls.update(); pedir();
    const blob = new Blob(partes, { type: tipo || 'video/webm' });
    return { blob, ext: (tipo || 'video/webm').includes('mp4') ? 'mp4' : 'webm' };
  }

  /* ------------------------------------------------------------ editar a arte arrastando */
  let arrasto = null;
  const el = renderer.domElement;
  el.addEventListener('pointerdown', e => {
    if (!modoArte) return;
    arrasto = { x: e.clientX, y: e.clientY, ax: state.arte.x, ay: state.arte.y, id: e.pointerId };
    el.setPointerCapture(e.pointerId);
  });
  el.addEventListener('pointermove', e => {
    if (!arrasto) return;
    // 1 px na tela ≈ fração da largura visível do produto
    const k = 100 / (el.clientWidth * 0.55);
    state.arte.x = Math.max(-150, Math.min(150, arrasto.ax + (e.clientX - arrasto.x) * k * (atual?.def.tipo === 'cilindro' ? 1.5 : 1)));
    state.arte.y = Math.max(-150, Math.min(150, arrasto.ay + (e.clientY - arrasto.y) * k));
    pintar(); opts.aoMudar?.(clone(state));
  });
  const solta = () => { arrasto = null; };
  el.addEventListener('pointerup', solta); el.addEventListener('pointercancel', solta);
  el.addEventListener('wheel', e => {
    if (!modoArte) return;
    e.preventDefault();
    state.arte.escala = Math.max(10, Math.min(400, state.arte.escala * (e.deltaY < 0 ? 1.06 : 0.94)));
    pintar(); opts.aoMudar?.(clone(state));
  }, { passive: false });

  /* ------------------------------------------------------------ API */
  const clone = o => JSON.parse(JSON.stringify(o));
  function mesclar(dst, src) { for (const k in src) { if (src[k] && typeof src[k] === 'object' && !Array.isArray(src[k])) mesclar(dst[k] ??= {}, src[k]); else dst[k] = src[k]; } }
  function definirProduto(id, aplicarPadroes = true) {
    if (!PRODUTOS[id]) return;
    const d = PRODUTOS[id];
    state.produto = id;
    if (aplicarPadroes) { state.corpo = d.corpo; state.sec = d.secCor; state.aca = d.aca; }
    else if (!d.acab.includes(state.aca)) state.aca = d.aca;
    montar(id, !aplicarPadroes);
    opts.aoMudar?.(clone(state));
  }
  const api = {
    produtos: Object.fromEntries(Object.entries(PRODUTOS).map(([k, v]) => [k, { nome: v.nome, sec: v.sec, acab: v.acab, aca: v.aca, corpo: v.corpo, secCor: v.secCor, tipo: v.tipo, volta: v.volta || 0 }])),
    acabamentos: Object.fromEntries(Object.entries(ACABAMENTOS).map(([k, v]) => [k, v.rotulo])),
    luzes: Object.fromEntries(Object.entries(LUZES).map(([k, v]) => [k, v.rotulo])),
    proporcoes: Object.keys(PROPORCOES),
    estado: () => clone(state),
    produto: definirProduto,
    // altera o estado (cor, acabamento, arte, texto, cena…) e atualiza só o que mudou
    atualizar(patch) {
      const corpoAntes = state.corpo;
      const antes = { prod: state.produto, aca: state.aca, sec: state.sec, luz: state.cena.luz, sombra: state.cena.sombra, prop: state.cena.prop, fundo: state.cena.fundo };
      mesclar(state, patch);
      if (state.produto !== antes.prod) { definirProduto(state.produto, !('corpo' in patch)); return; }
      if ('corpo' in patch && !('sec' in patch) && atual.def.segue && state.sec === corpoAntes) { state.sec = state.corpo; antes.sec = ''; }
      if (!atual.def.acab.includes(state.aca)) state.aca = atual.def.aca;
      if (state.aca !== antes.aca || state.sec !== antes.sec) aplicarAcabamento();
      if (state.cena.luz !== antes.luz || state.cena.sombra !== antes.sombra) aplicarLuz();
      if (state.cena.prop !== antes.prop) ajustar();
      fundoCSS();
      pintar();
      opts.aoMudar?.(clone(state));
    },
    carregar(s) {   // reabre um projeto salvo
      const base = clone(state);
      mesclar(base, s);
      Object.assign(state, base);
      if (!PRODUTOS[state.produto]) state.produto = 'caneca';
      montar(state.produto);
      fundoCSS(); ajustar();
      opts.aoMudar?.(clone(state));
    },
    arte(img) { artImg = img || null; pintar(); },
    temArte: () => !!artImg,
    fundoImagem(img, url) { bgImg = img || null; if (bgUrl && bgUrl !== url) URL.revokeObjectURL(bgUrl); bgUrl = url || null; fundoCSS(); pedir(); },
    vista, giro(v) { giro = !!v; pedir(); },
    modoArte(v) { modoArte = !!v; controls.enabled = !modoArte; el.style.cursor = modoArte ? 'move' : 'grab'; },
    exportarPNG, gravarGiro,
    planificacao(canvas) {   // desenha a textura planificada com a área de impressão tracejada
      if (!atual) return;
      const P = atual, w = canvas.width = 420, h = canvas.height = Math.round(420 * P.H / P.W), c = canvas.getContext('2d');
      c.clearRect(0, 0, w, h);
      c.fillStyle = '#fff'; c.fillRect(0, 0, w, h);
      let [x, y, rw, rh] = retanguloImpressao(P).map((v, i) => v * (w / P.W));
      if (emVolta(P)) {   // mostra a arte inteira, como o papel de sublimação: a emenda fica na alça
        const dx = w / 2 - (x + rw / 2);
        c.drawImage(P.cv, dx, 0, w, h); c.drawImage(P.cv, dx - w, 0, w, h); c.drawImage(P.cv, dx + w, 0, w, h);
        x += dx;
      } else c.drawImage(P.cv, 0, 0, w, h);
      c.setLineDash([6, 5]); c.strokeStyle = '#c2336a'; c.lineWidth = 2; c.strokeRect(x, y, rw, rh);
    },
    proporcaoPixel: () => dimensoes(2048),
    fontesProntas: () => Promise.all(['Great Vibes', 'Nunito Sans'].map(f => document.fonts?.load(`40px "${f}"`).catch(() => 0))).then(() => pintar()),
    redesenhar: pintar,
    destruir() { ro.disconnect(); renderer.dispose(); frame.remove(); },
    elemento: renderer.domElement,
  };
  fundoCSS(); ajustar();
  montar('caneca');
  api.modoArte(false);
  api.fontesProntas();
  return api;
}
