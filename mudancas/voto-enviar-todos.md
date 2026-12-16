---
tipo: alteracao
---
## Changelog
- Voto: "Enviar links por e-mail" passa a enfileirar TODAS as unidades aptas, com e-mail e sem o link atual enviado, num clique só (antes eram 25 por clique, na própria requisição). Uma mensagem por unidade (`EnviarLinkDaUnidade`, fila `comercial`) e o worker manda um e-mail por vez; a requisição só enfileira e volta na hora. Sem migration e sem tabela nova.
- Voto: na hora de enviar, o worker lê a unidade pelo id e pelo escritório da mensagem, trava a linha (`FOR UPDATE`) e confere de novo (assembleia publicada, unidade apta, com e-mail, sem a marca "Corrigir" no e-mail e sem o link atual enviado). Entrega repetida ou dois cliques não geram dois e-mails; se houve "Gerar novo link" no meio, vai o link novo; o envio de um link antigo nunca marca como enviada a unidade que já tem link novo ("Gerar novo link" agora também trava a linha). A unidade só é marcada depois de o servidor aceitar o e-mail. Risco que sobra: worker morto entre o aceite do servidor e a gravação repete o e-mail.
- Voto: falha do servidor de e-mail volta para a fila (política do transporte `comercial`); endereço recusado não tenta de novo. Nos dois casos a unidade continua pendente. "Reenviar" de uma unidade continua na hora, com resposta na tela.
- Voto: cada tentativa (todos, reenvio e "Gerar novo link") entra na `audit_log` com a ação `voto_envlk`: unidade (id), quem pediu, modo e resultado (enviado, falhou, recusado, desistiu, ignorada, novo_link; o pedido de envio a todos grava o total). Nunca nome, e-mail, CPF, telefone, link nem token.
- Voto: nova rota só de leitura `voto_assembleia_unidades_andamento` (GET `/voto/assembleias/{id}/unidades/andamento-do-envio`), com a permissão da tela e só números. A tela de unidades mostra "Enviando: 40 de 107", atualizada sozinha a cada 3 segundos, e no fim quantos saíram e quantos falharam. Com o worker parado o número não anda. A janela de confirmação diz o total que vai receber (sem "25" nem "Restam").

## Para o cliente
- Em "Unidades e links" da assembleia, um clique em "Enviar links por e-mail" manda o link para todas as unidades que ainda não receberam, em vez de 25 por vez.
- Depois do clique você pode sair da página. Os e-mails saem aos poucos, em segundo plano, e a tela mostra o andamento ("Enviando: 40 de 107") sem precisar recarregar.
- No fim, a tela diz quantos links saíram e quantos falharam. Quem falhou continua como pendente: confira o e-mail da unidade e envie de novo.
- "Reenviar" para uma única unidade e "Gerar novo link" continuam como eram. Se você gerar um link novo enquanto o envio está em andamento, a pessoa recebe o link novo.
- Todo envio e todo novo link ficam registrados no histórico do escritório, sem guardar o e-mail nem o link das pessoas.
