---
tipo: novidade
---
## Changelog
- Menu do perfil (M11.2, desenho `bj-topo.js`): entra "Configurações" (`bi-gear`) depois de "Indicar o BlueJus". "Trocar de conta" sai do menu e passa para o modal Configurações (seção Conta). "Convites do escritório" mantém a regra de quem vê.
- Menu do perfil com os valores do desenho: caixa, cabeçalho (X com borda, selos um por linha), cores do e-mail, dos selos e dos rótulos, bloco "Exclusivo do Master" com fundo lilás e filete, selo "novo" das Novidades, Contribua sem o coração vermelho e só o texto "Sair" em vermelho. O ícone do Master segue o lilás do sistema (M5.2). Dica de "Ajuda e atalhos" com o texto do desenho.
- Modal Configurações (M12.1, desenho `bj-config.js`), componente do próprio desenho: seções Conta (Minha conta e Trocar de conta), Acesso guiado (abrir o guia e "Abrir sozinho para quem ainda não concluiu") e Menu superior (12 atalhos com caixa e setas, "Restaurar padrão"). As outras 5 seções do desenho ficam para a próxima entrega (spec `docs/specs/menu-config-guia-m11-m12.md`).
- Barra branca do topo (`.navtop-subnav`) passa a seguir a ordem e as marcas de cada pessoa, por `menu_usuario/_atalhos_topo.html.twig` (mesma fonte da lista do modal). Atalhos novos possíveis: Painel, Ponto Eletrônico, Voto, Cálculo e Service Desk. Cada atalho só aparece para quem abre a tela no menu lateral. A mudança no modal vale na hora, sem recarregar. Atalho que a pessoa ainda não via (ganhou acesso depois) entra com a marca do padrão.
- Acesso guiado de 17 passos (M11.1, desenho `bj-guia.js`): balão com passo N de M, A-/A+, Anterior/Próximo/Concluir, "Ver depois" e "Não quero ver mais", teclado (Esc, setas, Enter). Abre sozinho uma vez no Expediente; passo sem alvo na tela é pulado.
- Preferências gravadas no servidor, por pessoa e escritório, na tabela que já existe `preferencia_usuario` (chaves `topo.atalhos` e `guia.estado`), sem migration. Rotas `POST /perfil/configuracoes/atalhos` e `POST /perfil/configuracoes/guia` (CSRF `ajax`), no núcleo do catálogo de produtos.

## Para o cliente
- No menu do seu perfil há agora "Configurações". Nela você escolhe quais atalhos aparecem na barra branca do topo e em que ordem, e pode voltar ao padrão quando quiser. A escolha vale em qualquer computador.
- O menu do seu perfil ficou com o visual novo, e a parte exclusiva do Master ganhou destaque lilás.
- "Trocar de conta" mudou de lugar: fica em Configurações, na parte Conta.
- Novo acesso guiado: um passo a passo que mostra as principais partes do BlueJus. Ele abre sozinho no Expediente para quem ainda não viu, e pode ser aberto de novo em Configurações. Dá para aumentar a letra, deixar para depois ou não ver mais.
