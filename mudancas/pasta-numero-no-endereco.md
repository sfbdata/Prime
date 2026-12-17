---
tipo: alteracao
---
## Changelog
- Pasta: o endereço da tela da pasta passa a mostrar o número da pasta (`/pasta/numero/1465`) em vez do id interno. A rota nova usa as mesmas permissões, cadeado, somente leitura e travas da `/pasta/{id}`, que continua abrindo a mesma pasta de sempre (links de e-mail, notificações e favoritos não mudam).
- Pasta: ao abrir por `/pasta/{id}`, a barra de endereço troca para o número da pasta sem recarregar, só quando o número é único e vivo no escritório. Peticionar e a folha do resumo seguem a mesma regra.
- Pasta: número repetido entre pastas vivas não abre pelo número (o link por id segue valendo). O título da aba do Peticionar passa a começar pelo número da pasta.

## Para o cliente
- O endereço da pasta no navegador agora mostra o número da pasta (por exemplo, `/pasta/numero/1465`), e não mais um número interno do sistema. Fica fácil achar a aba certa quando há várias pastas abertas.
- Links antigos de pastas, enviados por e-mail ou guardados nos favoritos, continuam funcionando e abrem a mesma pasta.
- No Peticionar, o título da aba agora começa pelo número da pasta.
