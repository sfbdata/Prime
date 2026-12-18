/* BlueJus · pré-carregamento da caixa do WhatsApp.
   Roda na entrada do sistema (Expediente) e deixa a caixa pronta antes de a pessoa abrir a aba.
   No sistema real: as mensagens chegam por webhook da API oficial e ficam no banco do BlueJus, então aqui o cliente
   pede apenas o delta desde o último cursor. Não existe a sincronização com o aparelho que o WhatsApp Web refaz a cada abertura. */
(function () {
  var K = 'bj-wa-cache';
  function ler() { try { return JSON.parse(localStorage.getItem(K) || 'null') || {}; } catch (e) { return {}; } }
  function pre(origem) {
    var a = ler(), n = Date.now();
    try { localStorage.setItem(K, JSON.stringify({ em: n, por: origem || 'entrada', ciclos: (a.ciclos || 0) + 1 })); } catch (e) {}
    return n;
  }
  window.BJWA = { preload: pre, quando: function () { return ler().em || 0; } };
  if (document.readyState !== 'loading') pre('entrada'); else addEventListener('DOMContentLoaded', function () { pre('entrada'); });
})();
