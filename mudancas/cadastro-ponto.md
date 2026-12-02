---
tipo: novidade
---
## Changelog
- Cadastro pelo Ponto: `/cadastro?produto=ponto` passa a valer (`ProdutoDoCadastro::PERMITIDOS` agora tem `voto` e `ponto`). O escritório criado assim nasce com a contratação do Ponto (origem cadastro, pelo dono), sem os marcadores do Expediente e sem a liberação do Voto, e o login abre na tela do Ponto (`ponto_index`, pela `PaginaInicialDoEscritorio`). Vale para o cadastro por e-mail, Google e Facebook, como no Voto.
- O "Criar conta" mostra o aviso "Esta conta vai nascer só com o BlueJus Ponto..." com o link para a conta completa (catálogo `entrada`, pt_BR e en).
- Novo `scripts/vps/vhosts/ponto.conf.https-pendente`: vhost de ponto.bluejus.com.br que serve só a página estática do Ponto (repositório sites-bluejus, projeto `ponto/`), sem container nem PHP. Fica pendente até o DNS e o certificado.

## Para o cliente
- Agora dá para criar uma conta só para o controle de ponto da equipe. Quem chega pela página do BlueJus Ponto e clica em "Criar conta" ganha um escritório que já abre direto na tela do Ponto. A tela de criar conta avisa isso e oferece, num link, a conta completa para quem preferir.
