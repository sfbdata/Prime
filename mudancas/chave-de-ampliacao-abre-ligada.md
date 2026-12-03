---
tipo: alteracao
---
## Changelog
- Checkout do Contribua: a chave "Ampliação de GB automática" abre sempre LIGADA ao clicar em "Quero +GB" (`contribua-checkout.js`, `chaveLigadaAoAbrir`). O clique na chave vale só para aquela compra.
- `contribua_assinatura_iniciar` recebe o parâmetro `ampliacao` (ausente = ligada). `IniciarAssinaturaUseCase` grava em `EspacoDoEscritorio.ampliacaoAutomatica` (via `DefinirAmpliacaoAutomaticaUseCase`) só depois que o pedido é criado; pedido recusado não grava, e a repetição do mesmo pedido Pix grava a escolha mais recente. Construtor do UseCase ganha a dependência `DefinirAmpliacaoAutomaticaUseCase`.
- Quem já assina (`data-assinatura-viva` na janela) mantém o jeito de hoje: a chave grava na hora do clique. Na volta do gateway (`?assinatura=ok`) a chave mostra o valor gravado.
- Testes novos em `AssinaturaDeEspacoFluxoTest`: chave ligada, desligada e ausente (false no banco vira true), pedido recusado, janela de quem já assina e de quem ainda não assina.

## Para o cliente
- Ao abrir a janela de compra de espaço, a opção "Ampliação de GB automática" aparece sempre ligada. Se você não quiser a ampliação nessa compra, desligue antes de pagar.
- A escolha feita na tela na hora de pagar é a que fica gravada para o escritório. Abrir a janela e fechar sem comprar não altera a sua configuração.
- Quem já tem assinatura continua ligando e desligando a opção do mesmo jeito de antes.
