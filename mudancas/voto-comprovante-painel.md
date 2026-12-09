---
tipo: novidade
---
## Changelog
- Voto (desenho "18 - Voto - VS 09.12.26", bloco 1, PR 1.A): o cartão da pauta em que a unidade votou mostra o painel verde de voto registrado (`.vVotou`) com data, faixa da hora, código BJV e a frase de sigilo, no lugar da mensagem "Você já votou nesta pauta. Registrado às HH:MM".
- Comprovante dentro do painel (`.vCp`): "Baixar comprovante" (PDF, rota nova `voto_assembleia_cedula_comprovante_pdf`, sem consumir a cota de 3 envios por hora), "Em imagem" e o campo que vira "Reenviar".
- `MontadorDoComprovante` e `PdfDoComprovante` separam a montagem do comprovante, usada pelo e-mail e pelo download; o e-mail continua igual.
- Mensagem de envio passa a citar o endereço: "Comprovante enviado para {e-mail}."
- Pauta suspensa ou cancelada depois do voto continua mostrando o comprovante como antes.

## Para o cliente
- Quem vota numa pauta passa a ver um painel verde confirmando o voto, com o dia, a faixa de horário e o código do comprovante. O painel lembra que o sistema guarda que a unidade votou, não em quem.
- O comprovante agora pode ser baixado em PDF direto do painel, além da imagem e do reenvio por e-mail.
