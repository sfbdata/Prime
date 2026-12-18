---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 3.1 (tela da aba Envios, desenho 22 de 17/12, mapa funcional §2.12): aba "Envios" na central, só para o usuário primário, ao lado de Atendimento e Conexão. Regras da Meta, escolha do modelo aprovado com a categoria, prévia com os dados de um contato real, KPIs (elegíveis, fora da lista, limite em 24 horas), quem fica fora e por quê, importar planilha CSV com a declaração e baixar a planilha modelo.
- Campos das variáveis do modelo (fora do desenho, aprovado pelo coordenador): um campo por `{{n}}` abaixo de "Modelo aprovado", no mesmo jeito do PR 2.5b (#1233), com o exemplo do modelo, a prévia atualizada a cada tecla e `{nome}` virando o nome de cada contato. Enviar em fila, Enviar teste e Agendar mandam os valores e ficam travados enquanto faltar campo.
- Envio em fila pelo servidor: Enviar em fila (com confirmação), Enviar teste para o telefone do escritório (cadastrado em Meu Escritório), Agendar envio com campo de data e hora, e a barra da fila com Pausar, Retomar e Cancelar, que acompanha o andamento real.
- Um envio por vez no escritório: criar campanha (agendada ou não) é recusado quando já há uma agendada, enviando ou pausada ("Já há um envio agendado. Cancele o agendamento para começar outro."). A campanha agendada aparece na barra da fila com o texto do agendamento e o botão Cancelar; Enviar teste, Agendar e Enviar em fila saem enquanto ela existe, e ela vira a fila normal quando o servidor dispara (`CampanhaDoWhatsappRepository::pendenteDoEscritorio`).
- A tela para de consultar o andamento quando o servidor recusa (403, 409, 422) e mostra o motivo; só a falha de rede tenta de novo.
- Rotas novas em `/whatsapp/envios` (aba, prévia, criar e agendar campanha, consultar, pausar/retomar/cancelar, teste, importar, exportar CSV) com CSRF nos POST e a mesma guarda da Conexão. UseCase de leitura `ObterAbaDeEnviosUseCase`. Textos ajustados à decisão B14 (consentimento não trava o envio) e B15 (descadastro só tira do envio em massa).

## Para o cliente
- Nova aba "Envios" no WhatsApp, para quem administra a conexão: escolha uma mensagem aprovada pela Meta, veja quantos contatos vão receber e quem fica de fora, e envie para todos em fila, devagar e dentro do limite diário. Dá para mandar um teste para o telefone do escritório, agendar para outro dia e hora, e pausar, retomar ou cancelar um envio em andamento.
- Quando a mensagem aprovada tem partes que mudam, a aba mostra um campo para cada uma e a prévia já aparece preenchida. Escreva {nome} num campo e ele vira o nome de cada contato.
- O envio agendado fica à vista na aba, com o dia, a hora e quantos contatos vão receber, e pode ser cancelado ali. Enquanto houver um envio agendado ou em andamento, não dá para começar outro.
- Na mesma aba, importe contatos por planilha e baixe a planilha modelo.
