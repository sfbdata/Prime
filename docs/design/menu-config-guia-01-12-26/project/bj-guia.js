/* BlueJus · Acesso guiado: balões que apresentam o sistema passo a passo.
   Abre sozinho na primeira visita ao Expediente e pode ser reaberto em Configurações. Preferências em 'bj-guia-v1'. */
(function () {
  if (window.BJGuia) return;
  const K = 'bj-guia-v1', AZ = '#0a6fa0', FS = [14.5, 16.5, 19];
  const ler = () => { let p = {}; try { p = JSON.parse(localStorage.getItem(K)) || {}; } catch (e) {} return { nao: !!p.nao, fim: !!p.fim, fonte: [0, 1, 2].includes(p.fonte) ? p.fonte : 0 }; };
  const gravar = p => { try { localStorage.setItem(K, JSON.stringify(p)); } catch (e) {} };
  const vis = e => { if (!e) return null; const r = e.getBoundingClientRect(); return r.width > 4 && r.height > 4 && getComputedStyle(e).visibility !== 'hidden' ? e : null; };
  const q = s => { for (const e of document.querySelectorAll(s)) if (vis(e)) return e; return null; };
  const nz = x => (x || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
  const nav = t => () => { for (const a of document.querySelectorAll('nav a')) if (nz(a.textContent) === nz(t) && vis(a)) return a; return null; };
  const txt = (sel, t) => () => { for (const e of document.querySelectorAll(sel)) if (nz(e.textContent).indexOf(nz(t)) === 0 && vis(e)) return e; return null; };
  const hd = () => document.querySelector('header');
  const PASSOS = [
    [null, 'Boas-vindas ao BlueJus', 'Em poucos passos você conhece onde fica cada ferramenta. Use Próximo para avançar. Dá para parar quando quiser e rever depois em Configurações.'],
    [() => q('[data-mn-btn],[aria-label="Menu do sistema"],header .bi-list'), 'Menu do sistema', 'As três linhas abrem o menu completo, com todos os módulos e a área de administração do escritório.'],
    [nav('Expediente'), 'Expediente', 'A lista de pastas do escritório. Aqui você busca, filtra, abre e cria pastas. É o ponto de partida do dia a dia.'],
    [txt('button,a', 'Nova Pasta'), 'Nova pasta', 'Cria uma pasta para o cliente. A pasta recebe um número (NUP) e reúne processos, documentos, prazos e o financeiro básico.'],
    [() => q('input[placeholder*="pasta" i]'), 'Busca de pastas', 'Digite o número, o cliente ou a parte para localizar uma pasta sem percorrer a lista.'],
    [txt('button', 'Lixeira'), 'Lixeira', 'Pastas excluídas ficam aqui e podem ser restauradas. Nada some de imediato.'],
    [nav('Demandas'), 'Demandas', 'As tarefas do escritório distribuídas por responsável, com prazo e situação.'],
    [nav('Minhas Metas'), 'Minhas Metas', 'O que está sob a sua responsabilidade: metas das pastas, prazos e o que falta responder.'],
    [nav('Push Processual'), 'Push Processual', 'Acompanha os processos nos tribunais e as publicações das OABs monitoradas, e avisa quando há novidade.'],
    [nav('Assinatura'), 'Assinatura', 'Envia documentos para assinatura eletrônica e acompanha quem já assinou.'],
    [nav('Agenda'), 'Agenda', 'Audiências, prazos e compromissos do escritório, com lembretes.'],
    [nav('Trabalho Externo'), 'Trabalho Externo', 'Diligências e serviços feitos fora do escritório, com profissionais parceiros.'],
    [() => q('[data-conta-btn],#bjtr [data-bjtr-conta],#bjtr > *:first-child'), 'Conta do escritório', 'Mostra em qual escritório você está. Clique para ver a conta ou trocar, se você participa de mais de um.'],
    [() => q('[data-bj-share],[aria-label="Indicar o BlueJus"]'), 'Indicar o BlueJus', 'Compartilhe o BlueJus com um colega. Quem recebe a indicação cria a própria conta, separada da sua.'],
    [() => { const b = q('[aria-label="Notificações"]') || q('header .bi-bell-fill,header .bi-bell'); return b && (b.closest('button') || b); }, 'Notificações', 'O sino reúne os avisos: prazos, pastas recebidas, publicações e mensagens do sistema.'],
    [() => q('#bjtr-av') || (hd() && vis(hd().lastElementChild)), 'Seu perfil', 'Clique no seu nome para abrir Meu Perfil, Convites do escritório, Configurações e Sair.'],
    [null, 'Configurações e ajuda', 'Em Configurações, no menu do seu perfil, você ajusta o menu superior, os nomes das colunas, as cores e pode rever este acesso guiado quando quiser. Bom trabalho.']
  ];
  let i = 0, L = [], ov = null;
  function fechar() { if (ov) { ov.remove(); ov = null; const st = document.getElementById('bjguia-css'); if (st) st.textContent = ''; removeEventListener('resize', pos); removeEventListener('scroll', pos, true); removeEventListener('keydown', tecla, true); } }
  function tecla(e) { if (!ov) return; if (e.key === 'Escape') { depois(); } else if (e.key === 'ArrowRight' || e.key === 'Enter') { e.preventDefault(); ir(1); } else if (e.key === 'ArrowLeft') ir(-1); }
  function depois() { try { sessionStorage.setItem('bj-guia-depois', '1'); } catch (e) {} fechar(); }
  function ir(d) { const n = i + d; if (n < 0) return; if (n >= L.length) { const p = ler(); p.fim = true; gravar(p); return fechar(); } i = n; desenhar(); }
  function pos() {
    if (!ov) return; const p = L[i], el = p[0] ? p[0]() : null, foco = ov.querySelector('[data-foco]'), b = ov.querySelector('[data-balao]'), W = innerWidth, H = innerHeight;
    let r = null; if (el) { r = el.getBoundingClientRect(); if (r.bottom < 0 || r.top > H || r.right < 0 || r.left > W) r = null; }
    if (r) foco.style.cssText += ';left:' + (r.left - 5) + 'px;top:' + (r.top - 5) + 'px;width:' + (r.width + 10) + 'px;height:' + (r.height + 10) + 'px;border-width:2px';
    else foco.style.cssText += ';left:50%;top:50%;width:0;height:0;border-width:0';
    if (W < 620) { b.style.cssText += ';left:10px;right:10px;width:auto;top:' + (r && r.top > H / 2 ? '10px' : 'auto') + ';bottom:' + (r && r.top > H / 2 ? 'auto' : '10px'); return; }
    const bw = b.offsetWidth, bh = b.offsetHeight; let x, y;
    if (!r) { x = (W - bw) / 2; y = (H - bh) / 2; }
    else if (r.bottom + bh + 18 < H) { x = r.left + r.width / 2 - bw / 2; y = r.bottom + 16; }
    else if (r.right + bw + 18 < W) { x = r.right + 16; y = r.top; }
    else if (r.left - bw - 18 > 0) { x = r.left - bw - 16; y = r.top; }
    else { x = r.left; y = r.top - bh - 16; }
    b.style.left = Math.max(10, Math.min(W - bw - 10, x)) + 'px'; b.style.top = Math.max(10, Math.min(H - bh - 10, y)) + 'px'; b.style.right = 'auto'; b.style.bottom = 'auto';
  }
  function desenhar() {
    const p = L[i], cf = ler(), f = FS[cf.fonte], el = p[0] ? p[0]() : null; if (el && el.scrollIntoView) { try { el.scrollIntoView({ block: el.closest('header,nav') ? 'nearest' : 'center', inline: 'center' }); } catch (e) {} }
    const lk = 'border:none;background:none;padding:0;font:' + (f - 1.5) + 'px Arial,Helvetica,sans-serif;color:#4a6373;text-decoration:underline;cursor:pointer';
    const ab = (k, r, t, on) => '<button data-g="' + k + '" title="' + t + '" aria-label="' + t + '"' + (on ? '' : ' disabled') + ' style="width:30px;height:28px;border:1px solid #c9d6df;border-radius:4px;background:#fff;color:' + (on ? AZ : '#b3c0c9') + ';font:bold 13px Arial,Helvetica,sans-serif;cursor:' + (on ? 'pointer' : 'default') + '">' + r + '</button>';
    ov.innerHTML = '<div data-foco style="position:fixed;border:solid #6cc4ee;border-radius:4px;box-shadow:0 0 0 9999px rgba(15,32,43,.55);pointer-events:none;transition:all .18s"></div>'
      + '<div data-balao role="dialog" aria-label="Acesso guiado" style="position:fixed;width:min(430px,calc(100vw - 20px));background:#fff;border-radius:4px;box-shadow:0 14px 40px rgba(15,32,43,.35);padding:18px 20px 14px;font-family:Arial,Helvetica,sans-serif;color:#12242f;box-sizing:border-box">'
      + '<div style="display:flex;align-items:center;gap:6px"><span style="flex:1;font-size:11px;font-weight:bold;letter-spacing:1.4px;color:' + AZ + '">ACESSO GUIADO, PASSO ' + (i + 1) + ' DE ' + L.length + '</span>' + ab('menor', 'A-', 'Diminuir a letra', cf.fonte > 0) + ab('maior', 'A+', 'Aumentar a letra', cf.fonte < 2) + '<button data-g="depois" title="Fechar" aria-label="Fechar" style="width:28px;height:28px;border:none;background:none;color:#4a6373;font-size:15px;cursor:pointer"><i class="bi bi-x-lg"></i></button></div>'
      + '<div style="font-size:' + (f + 5.5) + 'px;font-weight:bold;margin:8px 0 6px">' + p[1] + '</div><div style="font-size:' + f + 'px;line-height:1.55;color:#1f3644">' + p[2] + '</div>'
      + '<div style="height:3px;background:#e3eaef;border-radius:2px;margin:14px 0 12px"><div style="height:3px;border-radius:2px;background:' + AZ + ';width:' + Math.round((i + 1) / L.length * 100) + '%"></div></div>'
      + '<div style="display:flex;align-items:center;justify-content:flex-end;gap:8px">' + (i ? '<button data-g="ant" style="height:36px;padding:0 12px;border:none;background:none;color:#12242f;font:bold ' + (f - .5) + 'px Arial,Helvetica,sans-serif;cursor:pointer">Anterior</button>' : '') + '<button data-g="prox" style="height:36px;padding:0 16px;border:none;border-radius:4px;background:' + AZ + ';color:#fff;font:bold ' + (f - .5) + 'px Arial,Helvetica,sans-serif;cursor:pointer">' + (i === L.length - 1 ? 'Concluir' : 'Próximo') + '</button></div><div style="display:flex;gap:18px;flex-wrap:wrap;border-top:1px solid #e3eaef;margin-top:12px;padding-top:10px"><button data-g="depois" style="' + lk + '">Ver depois</button><button data-g="nao" style="' + lk + '">Não quero ver mais</button></div></div>';
    pos(); setTimeout(pos, 220); const b = ov.querySelector('[data-g=prox]'); if (b) b.focus({ preventScroll: true });
  }
  function abrir() {
    fechar(); if (window.BJConfig && window.BJConfig.fechar) window.BJConfig.fechar();
    L = PASSOS.filter(p => !p[0] || p[0]()); i = 0;
    ov = document.createElement('div'); ov.id = 'bjguia'; ov.style.cssText = 'position:fixed;inset:0;z-index:2147483300';
    ov.addEventListener('click', e => { const t = e.target.closest('[data-g]'); if (!t || t.disabled) return; const a = t.dataset.g, p = ler();
      if (a === 'prox') ir(1); else if (a === 'ant') ir(-1); else if (a === 'depois') depois();
      else if (a === 'nao') { p.nao = true; gravar(p); fechar(); }
      else if (a === 'maior' || a === 'menor') { p.fonte = Math.max(0, Math.min(2, p.fonte + (a === 'maior' ? 1 : -1))); gravar(p); desenhar(); } });
    document.body.appendChild(ov); let st = document.getElementById('bjguia-css'); if (!st) { st = document.createElement('style'); st.id = 'bjguia-css'; document.head.appendChild(st); } st.textContent = '#bjp-bar{display:none!important}'; addEventListener('resize', pos); addEventListener('scroll', pos, true); addEventListener('keydown', tecla, true); desenhar();
  }
  window.BJGuia = { abrir, fechar, ler, automatico: v => { const p = ler(); p.nao = !v; if (v) p.fim = false; gravar(p); } };
  /* Primeira visita: abre sozinho no Expediente, uma vez, se a pessoa não dispensou. */
  const noExp = /^03 - EXPEDIENTE/.test(decodeURIComponent(location.pathname.split('/').pop() || ''));
  if (noExp) setTimeout(() => { const p = ler(); let d = false; try { d = !!sessionStorage.getItem('bj-guia-depois'); } catch (e) {} if (!p.nao && !p.fim && !d && !document.getElementById('bjcf-ov') && document.querySelector('nav a')) abrir(); }, 2500);
})();
