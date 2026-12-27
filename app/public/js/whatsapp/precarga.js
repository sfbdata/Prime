/* Pré-carregamento da caixa do WhatsApp (spec whatsapp-api-oficial-1812, A10; desenho 22, C33 e bj-wa-preload.js).
   Roda em toda página de quem tem o WhatsApp no menu (layout/_globais/whatsapp_precarga.html.twig): na entrada do
   sistema faz uma consulta leve à lista de conversas, e de novo só quando a última passou de 30 minutos, para a caixa
   estar pronta quando a pessoa abre a central. As mensagens chegam por webhook e ficam no banco do BlueJus: não existe
   a sincronização com o aparelho que o WhatsApp Web refaz a cada abertura.
   A consulta é a mesma lista que a central pede a cada 5 s (sem gravar nada no servidor: nem "lida", nem auditoria),
   descartada aqui; uma por pessoa a cada 30 minutos no máximo, contando a tentativa que falhou.
   No navegador fica só a hora e de quem é (escritório:usuário), nunca conversa nem contato. Outra pessoa no mesmo
   navegador não herda a hora: quando() devolve 0 se o dono não é quem está logado.
   window.BJWA (nome do desenho): preload(origem) marca a hora agora; quando() devolve a última hora marcada, em ms. */
(function () {
  'use strict';

  var CHAVE = 'bj-wa-cache';
  var RENOVAR_MS = 30 * 60 * 1000;
  var cfg = document.getElementById('bjWhatsappPrecarga');
  var dono = cfg ? String(cfg.dataset.dono || '') : '';
  var url = cfg ? String(cfg.dataset.url || '') : '';

  function ler() {
    try {
      var v = JSON.parse(window.localStorage.getItem(CHAVE) || 'null');
      return v && typeof v === 'object' ? v : {};
    } catch (e) {
      return {};
    }
  }

  function quando() {
    var a = ler();
    return dono !== '' && a.dono === dono && typeof a.em === 'number' ? a.em : 0;
  }

  function preload(origem) {
    if (dono === '') {
      return 0;
    }
    var a = ler();
    var agora = Date.now();
    var ciclos = a.dono === dono && typeof a.ciclos === 'number' ? a.ciclos + 1 : 1;
    try {
      window.localStorage.setItem(CHAVE, JSON.stringify({ em: agora, por: origem || 'entrada', ciclos: ciclos, dono: dono, tentouEm: agora }));
    } catch (e) { /* navegador sem localStorage: segue sem a hora */ }

    return agora;
  }

  window.BJWA = { preload: preload, quando: quando };

  // Na própria central quem marca é ela, a cada lista carregada.
  if (url === '' || dono === '' || document.querySelector('[data-whatsapp-central]')) {
    return;
  }
  // A tentativa também conta para os 30 minutos, gravada ANTES da consulta: várias abas ou páginas seguidas não
  // repetem a consulta, e uma recusa (403 do Master fora do escritório, 500, sem rede) não volta a cada página.
  var agora = Date.now();
  var a = ler();
  var tentou = a.dono === dono && typeof a.tentouEm === 'number' ? a.tentouEm : 0;
  var ultima = Math.max(quando(), tentou);
  if (ultima && agora - ultima >= 0 && agora - ultima < RENOVAR_MS) {
    return;
  }
  try {
    window.localStorage.setItem(CHAVE, JSON.stringify(a.dono === dono ? Object.assign({}, a, { tentouEm: agora }) : { dono: dono, tentouEm: agora }));
  } catch (e) { /* navegador sem localStorage: segue sem a trava */ }
  fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
    .then(function (r) {
      if (r.ok) {
        preload('entrada');
      }
    })
    .catch(function () { /* sem rede: a central carrega ao abrir */ });
})();
