---
tipo: alteracao
---
## Changelog
- Ponto: a tela guarda as leituras do GPS dos últimos 90 segundos e envia a mais precisa entre elas, em vez da última. Leitura nova que não se sobrepõe a uma anterior tira a anterior (a pessoa andou). No toque, se a melhor leitura já tem até 50 m, a batida sai na hora; senão, o aparelho tenta melhorar por até 8 segundos e fica com a melhor. Novos `PontoBatida.novaGuardaDeLeituras` e `PontoBatida.lerMelhorPosicao`; `lerPosicaoComPrazo` continua igual, e página antiga no cache segue como antes.
- Ponto: durante a busca do GPS (até 20 segundos a cada início da busca: abrir a tela, atualizar a localização, nova tentativa), enquanto a melhor leitura está acima de 50 m, o aviso amarelo de hoje mostra "Buscando a melhor localização. Precisão atual: N m.", refeito a cada leitura. Ao chegar a 50 m ou menos vira o aviso verde de hoje; aos 20 s volta o "GPS impreciso" de hoje. Mesma caixa, ícone e cor; chave nova `ponto_cartao.js.gps.buscando` em pt_BR e en.
- Ponto: a batida guardada sem internet leva também a hora do servidor estimada pelo relógio de tempo decorrido (`horaAncorada`) e o deslocamento medido na abertura da tela (`deslocamentoDoServidor`). O servidor escolhe a hora da batida pela tabela H1, H2 e H3 (spec `docs/specs/ponto-gps-melhor-leitura.md` §4.2), com os limites de 72 h e de 2 min à frente sobre a hora escolhida. Campos ausentes ou inválidos são ignorados e nada é recusado por eles.
- Ponto: quando a hora do aparelho diverge da hora ancorada, a batida gravada ganha um evento "Hora da batida divergente" na trilha da aba Auditoria, na mesma transação. A divergência não recusa a batida nem muda a resposta ao aparelho.

## Para o cliente
- No ponto pelo celular, o sistema passa a usar a localização mais precisa dos últimos segundos, e não só a última leitura do GPS. Quem está dentro da área do escritório recebe menos avisos de fora da área por causa de uma leitura ruim do GPS na hora do toque.
- Enquanto o GPS ainda está impreciso, o aviso amarelo da tela do ponto mostra que o sistema está buscando a melhor localização e a precisão atual, que vai melhorando, por até 20 segundos.
- A batida feita sem internet passa a ter a hora conferida com o relógio do servidor. Quando o relógio do celular estava errado desde que a tela abriu, ou foi atrasado depois, vale a hora estimada pelo servidor; nos outros casos, vale a hora do celular, como antes. Toda diferença entre as duas horas aparece para o gestor na aba Auditoria do Ponto, como "Hora da batida divergente".
