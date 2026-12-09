---
tipo: novidade
---
## Changelog
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 3.A): **Canal com a mesa**. Nova tabela `voto.mensagem_da_mesa` (migration `Version20261209200000`), na ordem de purga do escritório.
- Morador: na cédula, faixa "Canal com a mesa" com "Falar com a mesa", que leva a `/votar/{token}/mesa` (sem conta, pelo token da unidade, TenantFilter desligado como a cédula). Escolhe a votação, escreve (até 1000 caracteres, até 20 mensagens por unidade em cada assembleia) e vê só as mensagens da própria unidade, com a resposta da mesa e o selo de estado.
- Aba Acompanhar: botão e item de menu "Falar com a mesa" em cada linha (escolhe a votação no cartão e avisa "Escreva a mensagem no canal com a mesa, abaixo.") e o cartão do desenho, com o selo "N aguardando resposta" / "Tudo respondido", o formulário Votação/Mensagem/Enviar e as mensagens com "Resposta da mesa:" e o selo "Respondida", "Com {nome}" ou "Aguardando a mesa".
- Quem conduz a assembleia (nível Editar: comissão, Administração ou, sem equipe, quem edita o Voto) vê todas as mensagens, responde e encaminha a alguém da equipe com conta. Quem recebeu a mensagem encaminhada responde. Os demais veem só o que escreveram. Uma resposta por mensagem; 404 fora do escritório, 403 para quem vê e não pode.
- Rotas novas: `voto_assembleia_cedula_mesa(_enviar)` (públicas, na barreira como exceção com motivo) e `voto_canal_mesa_{enviar,responder,encaminhar}` (POST com CSRF). O cartão entra no Acompanhar por `render(controller(...))`.

## Para o cliente
- No BlueJus Voto, o morador agora pode mandar uma dúvida para a mesa pelo próprio link de votação, sem criar conta, e ver a resposta na mesma página.
- Na aba Acompanhar, a equipe vê o "Canal com a mesa": as dúvidas chegam ali, a mesa responde ou passa para alguém da equipe, e a conversa fica registrada junto da votação.
