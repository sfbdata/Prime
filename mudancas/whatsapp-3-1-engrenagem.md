---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 3.1 (engrenagem, desenho 22 de 17/12, cfgItens F34 a F37, decisão A32): na engrenagem da central, só para o usuário primário e com o cadeado, quatro itens depois de "Contatos sem nome": Importar contatos, Exportar contatos da central, Exportar elegíveis do envio e Exportar excluídos do envio.
- Importar contatos pede a declaração do desenho num confirm(), abre a escolha da planilha e entrega o arquivo à aba Envios (evento `wa-ev:importar`), que importa com a declaração marcada e mostra o resultado na nota. A última frase do confirm() do desenho (quem vem sem consentimento sai dos envios) não entra, pela decisão B14. Sem a aba Envios na página, o item não aparece.
- As três planilhas usam a rota que já existia (`whatsapp_envios_exportar`: contatos, elegiveis, excluidos).

## Para o cliente
- Na engrenagem do WhatsApp, quem administra a conexão agora importa contatos por planilha e baixa três planilhas: todos os contatos da central, quem pode receber o envio em massa e quem ficou de fora, com o motivo.
