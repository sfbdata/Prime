---
tipo: novidade
---
## Changelog
- WhatsApp pela API oficial, PR 3.1 (tela da aba Envios, desenho 22 de 17/12, mapa funcional §2.12): aba "Envios" na central, só para o usuário primário, ao lado de Atendimento e Conexão. Regras da Meta, escolha do modelo aprovado com a categoria, prévia com os dados de um contato real, KPIs (elegíveis, fora da lista, limite em 24 horas), quem fica fora e por quê, importar planilha CSV com a declaração e baixar a planilha modelo.
- Campos das variáveis do modelo (fora do desenho, aprovado pelo coordenador): um campo por `{{n}}` abaixo de "Modelo aprovado", no mesmo jeito do PR 2.5b (#1233), com o exemplo do modelo, a prévia atualizada a cada tecla e `{nome}` virando o nome de cada contato. Enviar em fila, Enviar teste e Agendar mandam os valores e ficam travados enquanto faltar campo.
- Envio em fila pelo servidor: Enviar em fila (com confirmação), Enviar teste para o telefone do escritório (cadastrado em Meu Escritório), Agendar envio com campo de data e hora, e a barra da fila com Pausar, Retomar e Cancelar, que acompanha o andamento real.
- Envios agendados: a aba mostra todos os agendados do escritório, do mais próximo ao mais distante, cada um na barra da fila do desenho com o texto do agendamento e o botão Cancelar; a tela confere cada um a cada minuto, e o que o servidor dispara vira a fila. Agendar não esconde nem trava nenhum botão. O servidor só recusa o agendamento repetido (mesmo modelo, mesmos valores e mesmo horário: "Este envio já está agendado para esse horário."); o envio imediato com a fila andando segue recusado como antes (`CampanhaDoWhatsappRepository::agendadasDoEscritorio`).
- A tela para de consultar o andamento quando o servidor recusa (403, 409, 422) e mostra o motivo; só a falha de rede tenta de novo.
- Rotas novas em `/whatsapp/envios` (aba, prévia, criar e agendar campanha, consultar, pausar/retomar/cancelar, teste, importar, exportar CSV) com CSRF nos POST e a mesma guarda da Conexão. UseCase de leitura `ObterAbaDeEnviosUseCase`. Textos ajustados à decisão B14 (consentimento não trava o envio) e B15 (descadastro só tira do envio em massa).

## Para o cliente
- Nova aba "Envios" no WhatsApp, para quem administra a conexão: escolha uma mensagem aprovada pela Meta, veja quantos contatos vão receber e quem fica de fora, e envie para todos em fila, devagar e dentro do limite diário. Dá para mandar um teste para o telefone do escritório, agendar para outro dia e hora, e pausar, retomar ou cancelar um envio em andamento.
- Quando a mensagem aprovada tem partes que mudam, a aba mostra um campo para cada uma e a prévia já aparece preenchida. Escreva {nome} num campo e ele vira o nome de cada contato.
- Os envios agendados ficam à vista na aba, cada um com o dia, a hora e quantos contatos vão receber, e cada um pode ser cancelado ali. Dá para agendar quantos envios quiser; o mesmo envio no mesmo horário não é agendado duas vezes.
- Na mesma aba, importe contatos por planilha e baixe a planilha modelo.
