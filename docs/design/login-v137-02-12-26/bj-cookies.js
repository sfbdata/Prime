/* BlueJus · Gestão de cookies e armazenamento (consentimento por categoria).
   Quatro categorias: essencial (sempre ativa), funcional, analitico e marketing. A escolha fica em 'bj-cookies-v1',
   com versão e data. Quem grava ou lê dado não essencial pergunta antes: BJCookies.permite('analitico').
   O aviso é discreto: no login aparece depois que a pessoa começa a digitar a senha; nas telas do sistema, depois do
   primeiro clique; nos sites comerciais, logo após a página abrir.
   Sistema real: o servidor guarda o registro do consentimento (usuário ou visitante, versão, data, escolhas) e nenhum
   cookie não essencial é gravado antes da escolha. Os cookies de sessão são criados pelo servidor (HttpOnly, Secure, SameSite). */
(function () {
  if (window.BJCookies) return;
  const K = 'bj-cookies-v1', KS = 'bj-cookies-stats', V = 2, AZ = '#0a6fa0';
  const CATS = [
    ['essencial', 'Essenciais', 'Login, sessão e segurança. Sem eles o sistema não funciona, por isso ficam sempre ativos.'],
    ['funcional', 'Funcionalidade e preferências', 'Lembram como você deixou o sistema: tema, colunas, menus, guia e outras escolhas suas.'],
    ['analitico', 'Analíticos e de desempenho', 'Contagens agregadas de acessos, uso dos módulos e erros, para melhorar o sistema. Sem identificar você.'],
    ['marketing', 'Marketing e publicidade', 'Origem da visita e resultado de campanhas nos sites comerciais do BlueJus.']
  ];
  /* Catálogo: o que é guardado, em qual categoria, para quê e por quanto tempo. 'servidor' = a criar no sistema real. */
  const CATALOGO = [
    ['bj_sessao', 'essencial', 'Mantém você conectado depois do login', 'Sessão ou 30 dias com "Manter conectado"', 'cookie do servidor', 'servidor'],
    ['bj_csrf', 'essencial', 'Protege formulários contra envio forjado', 'Sessão', 'cookie do servidor', 'servidor'],
    ['bj_dispositivo', 'essencial', 'Reconhece o aparelho já confirmado, para alertar acesso novo', '180 dias', 'cookie do servidor', 'servidor'],
    ['bj-cookies-v1', 'essencial', 'Guarda a sua escolha de cookies', '12 meses', 'armazenamento local', 'ativo'],
    ['bj-sessao, bj-contas', 'essencial', 'Conta e escritório em uso', 'Sessão', 'armazenamento local', 'ativo'],
    ['bj-config-v1, bj-tema, bj-idioma', 'funcional', 'Menu superior, nomes de colunas, cores, tema e idioma', 'Até você apagar', 'armazenamento local', 'ativo'],
    ['bj-exp-*, bj-docs-colunas, bj-pasta-prefs-v1', 'funcional', 'Modo de exibição, colunas e painéis das pastas e documentos', 'Até você apagar', 'armazenamento local', 'ativo'],
    ['bj-guia-v1', 'funcional', 'Lembra se o acesso guiado já foi visto e o tamanho da letra', 'Até você apagar', 'armazenamento local', 'ativo'],
    ['bj-metricas-v1', 'analitico', 'Contagem diária de acessos, telas usadas, erros e conversões, sem identificar a pessoa', '90 dias', 'armazenamento local', 'ativo'],
    ['bj-monitor', 'analitico', 'Tempo de carregamento e erros de tela, para corrigir falhas', '600 registros', 'armazenamento local', 'ativo'],
    ['bj-origem-v1', 'marketing', 'Origem da visita (campanha, anúncio ou indicação) nos sites comerciais', '90 dias', 'armazenamento local', 'ativo'],
    ['Etiquetas de anúncio (Google Ads, Meta)', 'marketing', 'Medir o resultado de anúncios dos sites comerciais', 'Definida pelo fornecedor', 'cookie de terceiro', 'não instalado']
  ];
  const ler = () => { let c = null; try { c = JSON.parse(localStorage.getItem(K)); } catch (e) {} if (!c) return null; if (c.v !== V) c = { v: V, em: c.em, essencial: true, funcional: true, analitico: !!c.estatistica, marketing: false, migrado: true }; return c; };
  const permite = cat => { if (cat === 'essencial') return true; const c = ler(); return !!(c && c[cat]); };
  const conta = tipo => { try { const s = JSON.parse(localStorage.getItem(KS)) || {}; s[tipo] = (s[tipo] || 0) + 1; localStorage.setItem(KS, JSON.stringify(s)); } catch (e) {} };
  function gravar(o, tipo) { const c = Object.assign({ v: V, em: new Date().toISOString(), essencial: true, funcional: false, analitico: false, marketing: false }, o); try { localStorage.setItem(K, JSON.stringify(c)); } catch (e) {} conta(tipo); ['funcional', 'analitico', 'marketing'].forEach(k => { if (c[k]) conta('cat-' + k); });
    if (!c.analitico) { try { localStorage.removeItem('bj-metricas-v1'); } catch (e) {} } if (!c.marketing) { try { localStorage.removeItem('bj-origem-v1'); } catch (e) {} }
    fechar(); const m = document.getElementById('bjck-ov'); if (m) m.remove(); try { dispatchEvent(new CustomEvent('bj-cookies', { detail: c })); } catch (e) {} }
  function fechar() { const b = document.getElementById('bjck'); if (!b) return; b.style.opacity = '0'; b.style.transform = 'translateY(6px)'; setTimeout(() => b.remove(), 220); }
  const BT = 'height:28px;padding:0 10px;border:1px solid #c9d6df;border-radius:4px;background:#fff;color:' + AZ + ';font:bold 12px Arial,Helvetica,sans-serif;cursor:pointer';
  function abrir(forcar) {
    if (document.getElementById('bjck') || document.getElementById('bjck-ov') || (!forcar && ler())) return;
    const b = document.createElement('div'); b.id = 'bjck'; b.setAttribute('role', 'region'); b.setAttribute('aria-label', 'Cookies e privacidade');
    b.style.cssText = 'position:fixed;z-index:2147483000;left:16px;bottom:16px;width:min(340px,calc(100vw - 32px));background:rgba(255,255,255,.97);border:1px solid #dbe4ea;border-radius:4px;box-shadow:0 6px 20px rgba(18,36,47,.10);padding:11px 13px;font-family:Arial,Helvetica,sans-serif;color:#34505f;font-size:12px;line-height:1.45;opacity:0;transform:translateY(6px);transition:opacity .25s ease,transform .25s ease;box-sizing:border-box';
    b.innerHTML = '<div style="display:flex;align-items:flex-start;gap:8px"><span style="flex:1"><b style="color:#12242f">Cookies.</b> Usamos só os necessários para o sistema funcionar. Os demais dependem da sua escolha.</span><button data-x aria-label="Fechar o aviso" title="Decidir depois" style="width:20px;height:20px;flex:none;border:none;background:none;color:#7b93a2;font-size:13px;line-height:1;cursor:pointer;padding:0">×</button></div><div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:9px"><button data-aceitar style="' + BT + '">Aceitar</button><button data-recusar style="' + BT + '">Recusar</button><button data-det style="height:28px;padding:0 6px;border:none;background:none;color:#5b7383;font:12px Arial,Helvetica,sans-serif;text-decoration:underline;cursor:pointer">Personalizar</button></div>';
    b.addEventListener('click', e => { const t = e.target.closest('button'); if (!t) return;
      if (t.hasAttribute('data-x')) { try { sessionStorage.setItem('bj-cookies-depois', '1'); } catch (x) {} return fechar(); }
      if (t.hasAttribute('data-aceitar')) return gravar({ funcional: true, analitico: true, marketing: true }, 'aceitou');
      if (t.hasAttribute('data-recusar')) return gravar({}, 'recusou');
      if (t.hasAttribute('data-det')) { fechar(); preferencias(); } });
    document.body.appendChild(b); requestAnimationFrame(() => requestAnimationFrame(() => { b.style.opacity = '1'; b.style.transform = 'none'; }));
  }
  /* Janela completa: categorias com interruptor e o catálogo do que é guardado. */
  function preferencias() {
    let ov = document.getElementById('bjck-ov'); if (ov) ov.remove(); const c = ler() || { funcional: false, analitico: false, marketing: false }, E = Object.assign({}, c);
    ov = document.createElement('div'); ov.id = 'bjck-ov'; ov.style.cssText = 'position:fixed;inset:0;z-index:2147483350;background:rgba(15,32,43,.45);display:flex;align-items:flex-start;justify-content:center;padding:max(12px,5vh) 12px 12px;overflow:auto;font-family:Arial,Helvetica,sans-serif;color:#12242f';
    const sw = (k, on, fixo) => '<button role="switch" aria-checked="' + on + '" data-cat="' + k + '"' + (fixo ? ' disabled' : '') + ' aria-label="' + k + '" style="width:36px;height:20px;flex:none;border:none;border-radius:10px;background:' + (on ? AZ : '#9fb0bb') + ';position:relative;cursor:' + (fixo ? 'default' : 'pointer') + ';opacity:' + (fixo ? .65 : 1) + ';padding:0"><span style="position:absolute;top:3px;left:' + (on ? 19 : 3) + 'px;width:14px;height:14px;border-radius:50%;background:#fff;box-shadow:0 1px 2px rgba(0,0,0,.25)"></span></button>';
    const des = () => { ov.innerHTML = '<div role="dialog" aria-label="Preferências de cookies" style="width:min(640px,100%);background:#fff;border-radius:4px;box-shadow:0 18px 48px rgba(15,32,43,.3);overflow:hidden">'
      + '<div style="background:' + AZ + ';color:#fff;display:flex;align-items:center;gap:10px;padding:12px 12px 12px 18px"><b style="flex:1;font-size:16px">Cookies e privacidade</b><button data-x aria-label="Fechar" style="width:30px;height:30px;border:1px solid rgba(255,255,255,.55);border-radius:4px;background:rgba(255,255,255,.2);color:#fff;cursor:pointer;font-size:15px">×</button></div>'
      + '<div style="padding:14px 18px;font-size:13px;color:#4a6373;line-height:1.5;border-bottom:1px solid #eef2f5">Você escolhe o que o BlueJus pode guardar neste aparelho. Dá para mudar quando quiser, em Configurações.' + (c.em ? ' Última escolha em ' + new Date(c.em).toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) + '.' : '') + '</div>'
      + CATS.map(k => { const fixo = k[0] === 'essencial', on = fixo || !!E[k[0]], itens = CATALOGO.filter(x => x[1] === k[0]); return '<div style="padding:12px 18px;border-bottom:1px solid #eef2f5"><div style="display:flex;align-items:flex-start;gap:12px"><span style="flex:1"><b style="font-size:14.5px">' + k[1] + '</b>' + (fixo ? ' <span style="font-size:11.5px;color:#5b7383">sempre ativos</span>' : '') + '<br><span style="font-size:12.5px;color:#4a6373;line-height:1.45">' + k[2] + '</span></span>' + sw(k[0], on, fixo) + '</div><details style="margin-top:6px;font-size:12px;color:#34505f"><summary style="cursor:pointer;color:' + AZ + '">Ver o que é guardado (' + itens.length + ')</summary>' + itens.map(x => '<div style="padding:5px 0;border-top:1px solid #f1f4f6"><b style="font-family:Consolas,Menlo,monospace;font-size:11.5px">' + x[0] + '</b> · ' + x[2] + '<br><span style="color:#5b7383">' + x[4] + ' · ' + x[3] + (x[5] !== 'ativo' ? ' · ' + x[5] : '') + '</span></div>').join('') + '</details></div>'; }).join('')
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;padding:12px 18px"><button data-so style="' + BT + ';height:34px">Só os essenciais</button><button data-tudo style="' + BT + ';height:34px">Aceitar todos</button><button data-salvar style="height:34px;padding:0 16px;border:none;border-radius:4px;background:' + AZ + ';color:#fff;font:bold 13px Arial,Helvetica,sans-serif;cursor:pointer">Salvar escolha</button></div></div>'; };
    des();
    ov.addEventListener('click', e => { if (e.target === ov) return ov.remove(); const t = e.target.closest('button'); if (!t) return;
      if (t.hasAttribute('data-x')) return ov.remove();
      if (t.dataset.cat) { E[t.dataset.cat] = !E[t.dataset.cat]; const y = ov.scrollTop; des(); ov.scrollTop = y; return; }
      if (t.hasAttribute('data-so')) return gravar({}, 'recusou');
      if (t.hasAttribute('data-tudo')) return gravar({ funcional: true, analitico: true, marketing: true }, 'aceitou');
      if (t.hasAttribute('data-salvar')) return gravar({ funcional: !!E.funcional, analitico: !!E.analitico, marketing: !!E.marketing }, 'personalizou'); });
    document.body.appendChild(ov);
  }
  window.BJCookies = { abrir: () => abrir(true), preferencias, fechar, escolha: ler, permite, CATS, CATALOGO, stats: () => { try { return JSON.parse(localStorage.getItem(KS)) || {}; } catch (e) { return {}; } } };
  const adiado = () => { try { return !!sessionStorage.getItem('bj-cookies-depois'); } catch (e) { return false; } };
  const arq = decodeURIComponent(location.pathname.split('/').pop() || '');
  if (/^10 - Login/.test(arq)) document.addEventListener('input', e => { const t = e.target; if (t && t.matches && t.matches('input[type="password"], input[autocomplete="current-password"]') && t.value && !adiado()) setTimeout(() => abrir(false), 350); }, true);
  else if (window.BJ_PUBLICO || /^Vagas Publicas|^Push Compartilhado/.test(arq)) setTimeout(() => { if (!adiado()) abrir(false); }, 1500);
  else { const um = () => { removeEventListener('pointerdown', um, true); if (!adiado()) setTimeout(() => abrir(false), 1200); }; addEventListener('pointerdown', um, true); }
})();
