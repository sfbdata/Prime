/* BlueJus · Telas e recursos (liga/desliga pelo Master)
   Protótipo: estado em localStorage 'bj-recursos'. Sistema real: tabela recurso_estado (id, ativo, publico, motivo, ate, por, em)
   lida pelo backend; rotas de telas desativadas retornam a página "em manutenção" e os itens de menu nem são renderizados. */
(function () {
  if (window.BJRecursos) return;
  const K = 'bj-recursos';
  const REG = [
    { g: 'Telas', id: 'dashboard', t: 'Painel do Escritório', ic: 'bi-speedometer2', arq: '01 - Dashboard' },
    { g: 'Telas', id: 'expedientes', t: 'Pasta (Expedientes)', ic: 'bi-folder2-open', arq: '02 - EXPEDIENTES' },
    { g: 'Telas', id: 'lista', t: 'Expediente · lista de pastas', ic: 'bi-list-ul', arq: '03 - EXPEDIENTE', base: 1 },
    { g: 'Telas', id: 'metas', t: 'Minhas Metas', ic: 'bi-bullseye', arq: '04 - Minhas Metas' },
    { g: 'Telas', id: 'trabalho', t: 'Trabalho Externo', ic: 'bi-briefcase', arq: '06 - Trabalho Externo' },
    { g: 'Telas', id: 'peticionar', t: 'Peticionar', ic: 'bi-file-earmark-text', arq: '07 - Peticionar' },
    { g: 'Telas', id: 'meuperfil', t: 'Meu Perfil', ic: 'bi-person', arq: '07 - Meu Perfil', base: 1 },
    { g: 'Telas', id: 'contribua', t: 'Contribua', ic: 'bi-heart', arq: '08 - Contribua' },
    { g: 'Telas', id: 'assinatura', t: 'Assinatura de documentos', ic: 'bi-pen', arq: '17 - Assinatura' },
    { g: 'Telas', id: 'ponto', t: 'Ponto Eletrônico', ic: 'bi-fingerprint', arq: '16 - Ponto Eletronico' },
    { g: 'Telas', id: 'voto', t: 'Voto', ic: 'bi-archive', arq: '18 - Voto' },
    { g: 'Telas', id: 'pushpub', t: 'Push compartilhado (link público)', ic: 'bi-link-45deg', arq: 'Push Compartilhado' },
    { g: 'Telas', id: 'vagaspub', t: 'Vagas públicas (link)', ic: 'bi-megaphone', arq: 'Vagas Publicas' },
    { g: 'Menu do usuário', id: 'instalar', t: 'Instalar aplicativo', ic: 'bi-download' },
    { g: 'Menu do usuário', id: 'idioma', t: 'Idioma', ic: 'bi-translate' },
    { g: 'Menu do usuário', id: 'tema', t: 'Tema escuro', ic: 'bi-moon-stars' },
    { g: 'Menu do usuário', id: 'novidades', t: 'Novidades', ic: 'bi-stars' },
    { g: 'Menu do usuário', id: 'ajuda', t: 'Ajuda e atalhos', ic: 'bi-question-circle' },
    { g: 'Menu do usuário', id: 'privacidade', t: 'Política de Privacidade', ic: 'bi-shield-lock' },
    { g: 'Menu do usuário', id: 'contribua', t: 'Contribua (atalho)', ic: 'bi-heart', so: 1 },
    { g: 'Funções', id: 'indique', t: 'Indique e ganhe (recompensa por indicação)', ic: 'bi-share', d: 'Painel de cupom e recompensa na tela Contribua e botão de indicação na barra' },
    { g: 'Tela Contribuição', id: 'ctb-black', t: 'Cartão da campanha', ic: 'bi-lightning-charge' },
    { g: 'Tela Contribuição', id: 'ctb-convenio', t: 'Convênio OAB', ic: 'bi-award' },
    { g: 'Tela Contribuição', id: 'ctb-faq', t: 'Perguntas frequentes', ic: 'bi-question-circle' },
    { g: 'Tela Contribuição', id: 'ctb-quem', t: 'Quem somos', ic: 'bi-building' },
    { g: 'Tela Contribuição', id: 'ctb-espaco', t: 'Seu espaço de armazenamento', ic: 'bi-hdd-stack' },
    { g: 'Tela Contribuição', id: 'ctb-sug', t: 'Contribua para o sistema', ic: 'bi-lightbulb' },
    { g: 'Tela Contribuição', id: 'ctb-apoie', t: 'Apoie o BlueJus', ic: 'bi-heart' },
    { g: 'Tela Contribuição', id: 'ctb-suporte', t: 'Suporte e ajuda', ic: 'bi-headset' },
    { g: 'Funções', id: 'chat', t: 'Chat I.A', ic: 'bi-chat-dots', d: 'Botão flutuante de conversas e assistente' },
    { g: 'Funções', id: 'assistente', t: 'Assistente de pastas', ic: 'bi-stars', d: 'Agente que lê e organiza pastas' },
    { g: 'Funções', id: 'ponto-animacao', t: 'Ponto: validação em tela cheia', ic: 'bi-clock-history' },
    { g: 'Funções', id: 'ponto-sons', t: 'Ponto: sons', ic: 'bi-volume-up' },
    { g: 'Funções', id: 'ponto-comprovante', t: 'Ponto: comprovante em imagem', ic: 'bi-receipt' },
    { g: 'Funções', id: 'ponto-geo', t: 'Ponto: geolocalização', ic: 'bi-geo-alt' },
    { g: 'Funções', id: 'ponto-facial', t: 'Ponto: reconhecimento facial', ic: 'bi-person-bounding-box' },
    { g: 'Funções', id: 'ponto-lembrete', t: 'Ponto: lembrete de saída', ic: 'bi-bell' },
    { g: 'Funções', id: 'ponto-alertas', t: 'Ponto: alertas de intervalo', ic: 'bi-exclamation-triangle' },
    { g: 'Funções', id: 'ponto-aceite', t: 'Ponto: aceite da folha', ic: 'bi-pen' }
  ];
  let S = {}; try { S = JSON.parse(localStorage.getItem(K)) || {}; } catch (e) {}
  const master = () => { const u = (window.BJContas && window.BJContas.usuario && window.BJContas.usuario()) || window.BLUEJUS_USUARIO_ATUAL || {}; const e = String(u.email || '').toLowerCase(); return e ? e === 'farlei.rocha@gmail.com' || !!u.master : true; };
  const vencido = r => r && r.ate && Date.now() > Date.parse(r.ate + 'T23:59:59');
  const ativo = id => { const r = S[id]; return !r || r.on !== false || vencido(r); };
  const grava = () => { localStorage.setItem(K, JSON.stringify(S)); aplicar(); };
  function set(id, on, o) { const it = REG.find(x => x.id === id); if (it && it.base && !on) return { ok: false, motivo: 'Esta tela é essencial e não pode ser desativada.' }; S[id] = Object.assign({}, S[id], o || {}, { on, por: 'Master', em: new Date().toISOString() }); if (on) { delete S[id].motivo; delete S[id].ate; } grava(); return { ok: true }; }
  function aplicar() {
    let st = document.getElementById('bjr-css'); if (!st) { st = document.createElement('style'); st.id = 'bjr-css'; (document.head || document.documentElement).appendChild(st); }
    const off = Object.keys(S).filter(id => !ativo(id));
    st.textContent = master() ? off.map(id => '[data-recurso="' + id + '"]{opacity:.45 !important;outline:1px dashed #c0392b;outline-offset:-2px}').join('') : off.map(id => '[data-recurso="' + id + '"]{display:none !important}').join('');
    guardaTela();
  }
  function telaAtual() { const p = decodeURIComponent(location.pathname.split('/').pop() || ''); return REG.find(x => x.arq && p.indexOf(x.arq) === 0); }
  function guardaTela() {
    const t = telaAtual(), ov = document.getElementById('bjr-ov'); if (!t || ativo(t.id)) { if (ov) ov.remove(); return; }
    if (master()) { if (!document.getElementById('bjr-faixa') && document.body) { const f = document.createElement('div'); f.id = 'bjr-faixa'; f.style.cssText = 'position:fixed;z-index:2147483100;left:50%;top:8px;transform:translateX(-50%);background:#c0392b;color:#fff;font:bold 12.5px Arial,Helvetica,sans-serif;padding:7px 14px;border-radius:4px;box-shadow:0 6px 18px rgba(0,0,0,.2);'; f.textContent = 'Esta tela está desativada para os usuários. Só o Master está vendo.'; document.body.appendChild(f); } return; }
    if (ov || !document.body) return; const r = S[t.id] || {}, o = document.createElement('div'); o.id = 'bjr-ov';
    o.style.cssText = 'position:fixed;inset:0;z-index:2147483200;background:#f3f6f8;display:flex;align-items:center;justify-content:center;padding:20px;font-family:Arial,Helvetica,sans-serif;color:#12242f;';
    o.innerHTML = '<div style="max-width:440px;text-align:center;background:#fff;border:1px solid #dee2e6;border-radius:8px;padding:30px 26px;box-shadow:0 10px 30px rgba(18,36,47,.08);"><div style="width:62px;height:62px;margin:0 auto 12px;border-radius:50%;background:#e5f1f7;color:#0a6fa0;display:flex;align-items:center;justify-content:center;font-size:28px;"><i class="bi bi-tools"></i></div><div style="font-size:19px;font-weight:bold;margin-bottom:6px;">' + t.t + ' em preparação</div><div style="font-size:14px;color:#4a6373;line-height:1.55;">' + (r.motivo ? r.motivo.replace(/</g, '&lt;') : 'Estamos finalizando esta tela para ela chegar com tudo funcionando. Volte em breve.') + (r.ate ? '<br><span style="font-size:12.5px;color:#7a8e9b;">Previsão: ' + r.ate.split('-').reverse().join('/') + '</span>' : '') + '</div><a href="./03 - EXPEDIENTE - VS 09.12.26.dc.html" style="display:inline-flex;align-items:center;gap:7px;margin-top:18px;height:38px;padding:0 16px;border-radius:3px;background:#0a6fa0;color:#fff;font-weight:bold;font-size:14px;text-decoration:none;">Voltar ao Expediente</a></div>';
    document.body.appendChild(o);
  }
  window.BJRecursos = { REG, ativo, set, estado: id => Object.assign({}, S[id]), master, aplicar };
  aplicar(); if (!document.body) addEventListener('DOMContentLoaded', aplicar);
  /* Escopo por responsabilidade (perfis com acesso restrito às pastas sob responsabilidade): carregado em todas as telas. */
  if (!window.BJEscopo && !document.querySelector('script[src*="bj-escopo"]')) { const sc = document.createElement('script'); sc.src = './bj-escopo.js'; (document.head || document.documentElement).appendChild(sc); }
  /* Ícones: usa a cópia do próprio projeto, para os botões não ficarem em branco quando o endereço externo não carrega. */
  if (!document.querySelector('link[href^="./bootstrap-icons/"]')) { const lk = document.createElement('link'); lk.rel = 'stylesheet'; lk.href = './bootstrap-icons/bootstrap-icons.min.css'; (document.head || document.documentElement).appendChild(lk); }
  /* Cookies por categoria e métricas agregadas: valem em todas as telas, inclusive nos sites comerciais. */
  if (!window.BJCookies && !document.querySelector('script[src*="bj-cookies"]')) { const sc9 = document.createElement('script'); sc9.src = './bj-cookies.js'; sc9.onload = () => { if (!window.BJMetricas && !document.querySelector('script[src*="bj-metricas"]')) { const sc10 = document.createElement('script'); sc10.src = './bj-metricas.js'; (document.head || document.documentElement).appendChild(sc10); } }; (document.head || document.documentElement).appendChild(sc9); }
  /* Páginas públicas (site independente, fora do sistema): sem tarja do sistema, menu lateral, Configurações nem campanha. */
  const PUB = (() => { const t = telaAtual(); return !!window.BJ_PUBLICO || (t && (t.id === 'vagaspub' || t.id === 'pushpub')); })();
  /* Ajuste às larguras de tela (computador, tablet e celular). */
  if (!PUB && !window.__bjResp && !document.querySelector('script[src*="bj-resp"]')) { const sc6 = document.createElement('script'); sc6.src = './bj-resp.js'; (document.head || document.documentElement).appendChild(sc6); }
  /* Tarja azul: nome do escritório abre a conta e realce do bloco do Master. */
  if (!PUB && !window.__bjTopo && !document.querySelector('script[src*="bj-topo"]')) { const sc4 = document.createElement('script'); sc4.src = './bj-topo-v3.js'; (document.head || document.documentElement).appendChild(sc4); }
  /* Configurações do usuário (conta, menu superior e atalhos). */
  if (!PUB && !window.BJConfig && !document.querySelector('script[src*="bj-config"]')) { const sc5 = document.createElement('script'); sc5.src = './bj-config-v3.js'; (document.head || document.documentElement).appendChild(sc5); }
  /* Verificação em duas etapas: código do aplicativo autenticador na entrada. */
  if (!PUB && !window.BJ2FA && !document.querySelector('script[src*="bj-2fa"]')) { const sc9 = document.createElement('script'); sc9.src = './bj-2fa.js'; (document.head || document.documentElement).appendChild(sc9); }
  /* Selo e janela de sincronização com o FinBlue. */
  if (!PUB && !window.BJFinBlue && !document.querySelector('script[src*="bj-finblue"]')) { const sc8 = document.createElement('script'); sc8.src = './bj-finblue.js'; (document.head || document.documentElement).appendChild(sc8); }
  /* Acesso guiado: balões que apresentam o sistema a quem está chegando. */
  if (!PUB && !window.BJGuia && !document.querySelector('script[src*="bj-guia"]')) { const sc7 = document.createElement('script'); sc7.src = './bj-guia-v3.js'; (document.head || document.documentElement).appendChild(sc7); }
  /* Menu lateral do sistema, igual em todas as telas. */
  if (!PUB && !window.__bjMenu && !document.querySelector('script[src*="bj-menu"]')) { const sc3 = document.createElement('script'); sc3.src = './bj-menu-v3.js'; (document.head || document.documentElement).appendChild(sc3); }
  /* Modo campanha (BlueJus Black): aba no topo e página da campanha em todas as telas. */
  if (!PUB && !window.BJCampanha && !document.querySelector('script[src*="bj-campanha"]')) { const sc2 = document.createElement('script'); sc2.src = './bj-campanha.js'; (document.head || document.documentElement).appendChild(sc2); }
  addEventListener('storage', e => { if (e.key === K) { try { S = JSON.parse(e.newValue) || {}; } catch (x) { S = {}; } aplicar(); } });
})();
