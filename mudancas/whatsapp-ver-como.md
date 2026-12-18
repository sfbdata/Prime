---
tipo: novidade
---
## Changelog
- WhatsApp: "Ver como colaborador" (F41, desenho L1308; spec `docs/specs/whatsapp-api-oficial-1812.md` §5), só do usuário primário. Ele escolhe um colaborador numa janela e a central passa a mostrar o que essa pessoa vê: a lista, os KPIs, a conversa e o anexo pela regra de visibilidade dela (B4), e a tela sem os itens do primário (aba Conexão). Uma faixa no topo avisa de quem é a visão, com "Voltar à minha visão".
- Só leitura: enquanto a visão dura, toda escrita nas rotas `whatsapp_*` recebe 403 (`SoLeituraNoVerComoListener`, vale também para as rotas que ainda vão chegar); a conversa aberta não fica lida e a caixa de texto fica travada.
- A escolha fica na sessão, por escritório (`VerComoColaborador`), e é conferida a cada uso: se quem pediu deixou de ser primário, ou o colaborador saiu, virou primário ou perdeu o WhatsApp, a visão acaba sozinha.
- Rotas novas: `GET /whatsapp/central/ver-como/colaboradores`, `POST /whatsapp/central/ver-como` e `POST /whatsapp/central/ver-como/sair`. A janela de escolha está em `js/whatsapp/ver-como.js` (`window.BJWhatsappVerComo.alternar()` e `.ativo()`); o item da engrenagem é ligado quando a engrenagem (PR 2.3) entrar.

## Para o cliente
- O usuário primário do escritório pode ver a central do WhatsApp como um colaborador a vê: escolhe a pessoa e confere quais conversas ela enxerga, sem poder responder nem mexer em nada enquanto estiver nessa visão. Para voltar, basta clicar em "Voltar à minha visão".
