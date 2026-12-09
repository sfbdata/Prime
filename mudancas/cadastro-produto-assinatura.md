---
tipo: novidade
---
## Changelog
- Cadastro pela Assinatura (site assinatura.bluejus.com.br, pedido de 09/12): `/cadastro?produto=assinatura` fica na sessão como o Voto e o Ponto (`ProdutoDoCadastro::PERMITIDOS`); o escritório nasce com a contratação da Assinatura (origem `cadastro`), sem os marcadores do Expediente (`CriarContaEEscritorioUseCase::PRODUTOS_DO_CADASTRO`), e abre na tela da Assinatura (`assinatura_eletronica_index` entra em `DestinoPosLogin::PAGINAS`). O "Criar conta" avisa "Esta conta vai nascer só com o BlueJus Assinatura" e mantém o link para a conta completa. Sem migration. Teste novo `CadastroPelaAssinaturaTest` (e-mail, Google e Facebook). Vhost `scripts/vps/vhosts/assinatura.conf.https-pendente` (cópia do Ponto, inativo até o DNS e o certificado).

## Para o cliente
- Quem chega pela página do BlueJus Assinatura cria a conta já com a assinatura eletrônica de documentos e entra direto nela. Quem preferir pode escolher a conta com todas as ferramentas no mesmo passo.
