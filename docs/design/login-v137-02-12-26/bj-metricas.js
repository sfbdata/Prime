/* BlueJus · Métricas agregadas (acessos, uso de módulos, erros e conversões).
   Guarda só contagens por dia, sem nome, e-mail, endereço de rede ou identificador de pessoa.
   Acessos, uso e conversões só são contados com o consentimento "analitico". A origem da visita (campanha) só com "marketing".
   Erros de tela são contados sempre, por serem necessários para manter o sistema funcionando.
   Sistema real: as contagens são somadas no servidor (tabela metrica_dia: dia, tipo, chave, total) e o painel do Master lê de lá. */
(function () {
  if (window.BJMetricas) return;
  const K = 'bj-metricas-v1', KO = 'bj-origem-v1', DIAS = 90;
  const hoje = () => new Date().toLocaleDateString('sv-SE');
  const ler = () => { try { return JSON.parse(localStorage.getItem(K)) || {}; } catch (e) { return {}; } };
  const ok = c => !!(window.BJCookies && window.BJCookies.permite(c));
  function soma(grupo, chave, forca) { if (!forca && !ok('analitico')) return; try { const M = ler(), d = hoje(), D = M[d] || (M[d] = { a: 0, t: {}, e: 0, c: {}, o: {} }); if (grupo === 'a') D.a++; else if (grupo === 'e') D.e++; else { D[grupo] = D[grupo] || {}; D[grupo][chave] = (D[grupo][chave] || 0) + 1; } const ks = Object.keys(M).sort(); while (ks.length > DIAS) delete M[ks.shift()]; localStorage.setItem(K, JSON.stringify(M)); } catch (e) {} }
  const TELAS = [['01', 'Painel'], ['02', 'Pasta'], ['03', 'Expediente'], ['04', 'Minhas Metas'], ['05', 'Perfis e Master'], ['06', 'Trabalho Externo'], ['07 - Meu', 'Meu Perfil'], ['07 - Pet', 'Peticionar'], ['08', 'Contribuição'], ['09', 'Agenda'], ['10', 'Login'], ['11', 'Push Processual'], ['12', 'Service Desk'], ['13', 'Meu Escritório'], ['14', 'Cálculo'], ['15', 'Demandas'], ['16', 'Ponto Eletrônico'], ['17', 'Assinatura'], ['18', 'Voto'], ['19', 'Convidar Amigos'], ['20', 'Colaboradores'], ['Vagas', 'Site de vagas']];
  const tela = () => { const a = decodeURIComponent(location.pathname.split('/').pop() || ''), t = TELAS.find(x => a.indexOf(x[0]) === 0); return t ? t[1] : 'Outra'; };
  const visita = () => { soma('a'); soma('t', tela()); if (ok('marketing')) { try { const q = new URLSearchParams(location.search), o = q.get('utm_source') || q.get('origem'); if (o) { const s = String(o).toLowerCase().replace(/[^a-z0-9_-]/g, '').slice(0, 24); if (s) { soma('o', s); localStorage.setItem(KO, JSON.stringify({ origem: s, em: Date.now() })); } } } catch (e) {} } };
  const conv = ev => soma('c', String(ev).slice(0, 40));
  addEventListener('error', () => soma('e', '', true)); addEventListener('unhandledrejection', () => soma('e', '', true));
  document.addEventListener('click', e => { const t = e.target.closest && e.target.closest('[data-conv]'); if (t) conv(t.getAttribute('data-conv')); }, true);
  addEventListener('bj-cookies', () => { if (!window.__bjMetVis && ok('analitico')) { window.__bjMetVis = 1; visita(); } });
  window.BJMetricas = { conv, ler, tela, limpar: () => { try { localStorage.removeItem(K); } catch (e) {} } };
  setTimeout(() => { if (ok('analitico')) { window.__bjMetVis = 1; visita(); } }, 800);
})();
