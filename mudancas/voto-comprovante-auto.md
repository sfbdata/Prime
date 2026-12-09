---
tipo: novidade
---
## Changelog
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 1, PR 1.B): depois do voto, o comprovante sai sozinho para o e-mail cadastrado da unidade, pela fila `comercial` (mensagem `EnviarComprovanteDoVoto`, pedida só depois do COMMIT do voto).
- Envio uma vez só: claim atômico na coluna nova `voto.assembleia_participacao.comprovante_enviado_em` (migration `Version20261209170000`). Falha do envio devolve o claim e a fila tenta de novo.
- Não envia sem e-mail cadastrado, para unidade não apta nem em simulação. Não consome a cota de 3 reenvios por hora.
- A linha do comprovante na cédula (`.vCpAut`) mostra "Enviamos o comprovante para {e-mail} assim que o voto foi registrado." depois do envio e "Enviando o comprovante para {e-mail}..." nos primeiros 15 minutos do voto. Voto antigo que nunca saiu sozinho e simulação não mostram a linha.
- Sigilo: o envio lê só a participação (unidade, pauta e hora); o teste de arquitetura do comprovante passa a cobrir a mensagem, o handler e o UseCase novos.

## Para o cliente
- Quem vota numa pauta e tem e-mail cadastrado recebe o comprovante de votação por e-mail logo depois do voto, sem precisar pedir. A cédula avisa para qual endereço o comprovante foi enviado.
