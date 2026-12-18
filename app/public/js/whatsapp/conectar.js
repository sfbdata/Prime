/* WhatsApp, tela "Conectar WhatsApp" (desenho 22, F13): o botão "Li e aceito. Conectar WhatsApp." só acende com as
   quatro declarações marcadas e um número com 10 dígitos ou mais; a nota ao lado diz o que falta. O servidor confere
   tudo de novo (AceitarTermosDoWhatsappUseCase). */
(function () {
  'use strict';

  const form = document.querySelector('[data-whatsapp-conectar]');
  if (!form) {
    return;
  }
  const botao = form.querySelector('[data-whatsapp-cadastro]');
  const nota = form.querySelector('[data-whatsapp-falta]');
  const numero = form.querySelector('input[name="numero"]');
  const caixas = Array.from(form.querySelectorAll('input[name="termos[]"]'));
  if (!botao || !nota || !numero) {
    return;
  }
  // A recusa do servidor fica na nota até a pessoa mexer no formulário.
  let recusa = nota.classList.contains('wa-nota-erro');

  function atualizar() {
    const todas = caixas.every(function (c) { return c.checked; });
    const digitos = numero.value.replace(/\D/g, '').length;
    const falta = !todas ? form.dataset.faltaTermos : (digitos < 10 ? form.dataset.faltaNumero : '');
    botao.disabled = falta !== '';
    if (!recusa) {
      nota.textContent = falta;
    }
  }

  function mexeu() {
    recusa = false;
    nota.classList.remove('wa-nota-erro');
    atualizar();
  }

  numero.addEventListener('input', mexeu);
  caixas.forEach(function (c) { c.addEventListener('change', mexeu); });
  // Duplo clique não grava dois aceites. Se outro script tratou o envio (o cadastro na Meta do PR 1.2 posta por
  // fetch), o botão fica como está.
  form.addEventListener('submit', function (e) {
    setTimeout(function () {
      if (!e.defaultPrevented) {
        botao.disabled = true;
      }
    }, 0);
  });
  atualizar();
})();
