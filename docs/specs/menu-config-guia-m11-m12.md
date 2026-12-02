# Menu do perfil, Configurações e acesso guiado (M11.1, M11.2, M12.1)

Pedido do Farlei de 01/12 (bluejus-coordenacao/pedidos-farlei-0112.md, grupo D). Risco BAIXO.
Desenho: artefato `3c9fe618...`, scripts `bj-topo.js` (menu do perfil), `bj-config.js` (modal
Configurações), `bj-guia.js` (acesso guiado) e `bj-menu.js` (menu lateral, só referência). Cópia em
`docs/design/menu-config-guia-01-12-26/project/`. Uma branch (`menu-config-guia`), um PR no fim
(regra de 09/11: nada pela metade no ar).

Decisões pelas 3 regras (fiel ao desenho; função do sistema não sai; extra só se necessário).

## 1. Onde grava: sem migration

Tudo por usuário vai na tabela que já existe `preferencia_usuario` (`App\Dashboard\Entity\PreferenciaDoUsuario`,
valor JSON, única por escritório + usuário + chave), como já fazem `expediente.colunas` e o aviso do
Google da Agenda. Chaves novas:

| Chave | Valor | Padrão (sem linha gravada) |
|---|---|---|
| `topo.atalhos` | lista ordenada `[{"k": "expediente", "on": true}, ...]` | a ordem e as marcas do desenho (§3) |
| `guia.estado` | `{"nao": bool, "fim": bool, "fonte": 0\|1\|2}` | `{"nao": false, "fim": false, "fonte": 0}` |

O desenho guarda em `localStorage` (`bj-config-v1`, `bj-guia-v1`); no sistema vai ao servidor, para
valer em qualquer computador (convenção do sistema). "Ver depois" continua só na sessão do navegador
(`sessionStorage`), como no desenho. Sem escritório escolhido (Master fora de conta), a tabela não
aceita gravação: o modal mostra o padrão e não grava (sem erro na tela).

## 2. Menu do perfil (M11.2)

Base: `templates/menu_usuario/_dropdown.html.twig` (já quase igual ao desenho). Muda:
- Entra **Configurações** (`bi-gear`) depois de "Indicar o BlueJus"; abre o modal (§3).
- **Trocar de conta** sai do menu e vai para o modal (seção Conta), como no desenho. A função continua.
- **Convites do escritório**: o desenho mostra só ao primário; o sistema também mostra ao Master e a
  quem tem `admin.users.invite`. Função do sistema não sai: fica a condição atual.
- Ordem, ícones, textos e o bloco "Exclusivo do Master" conferidos item a item com `bj-topo.js` na
  conferência ✓/✗; o resto (tema, idioma, instalar, novidades, manual, ajuda, privacidade, contribua,
  sair) já existe e fica.

## 3. Modal Configurações (M12.1)

Componente do desenho (não o modal do Bootstrap): overlay `rgba(15,32,43,.45)`, caixa
`min(560px,100%)`, raio 4px, cabeçalho #0a6fa0 com `bi-gear`, rodapé "Restaurar padrão" e "Concluir".
Valores literais no inventário (`inv-config.md`). Seções do pedido:

- **CONTA**: nome do escritório atual, "Minha conta" e "Trocar de conta" (abrem as abas que já existem
  no `#modalContaEscritorio`). "Minha conta" segue a regra atual de quem a vê (primário ou Master).
- **ACESSO GUIADO**: texto do desenho, "Ver acesso guiado" (abre o guia, §4) e a caixa "Abrir sozinho
  para quem ainda não concluiu" (grava `guia.estado.nao`).
- **MENU SUPERIOR**: 12 atalhos com caixa e setas subir/descer, ordem e marcas do desenho:
  marcados Expediente, Demandas, Minhas Metas, Push Processual, Assinatura, Agenda, Trabalho Externo;
  desmarcados Painel, Ponto Eletrônico, Voto, Cálculo, Service Desk. Sempre fica ao menos 1 ligado.
  Atalho que a pessoa não pode abrir (produto, módulo, permissão ou recurso desligado pelo Master)
  não aparece na lista nem na barra: a regra de acesso de cada item continua a do menu lateral.
  "Restaurar padrão" apaga a chave `topo.atalhos`.

Fora do pedido M12.1 (o desenho também traz): Nomes das colunas do Expediente, Módulos do escritório,
Integrações (FinBlue), Cores e contraste, Atalhos flutuantes. Ficam pendentes, com nome, para uma
próxima entrega; não entram neste PR.

A barra do topo (`.navtop-subnav` em `base.html.twig`) passa a sair da preferência (ordem e marcas),
renderizada no servidor, sem pular na tela. Hoje ela tem 6 itens fixos e não tem Assinatura: com o
padrão do desenho, Assinatura entra (desenho manda). `base.html.twig` só depois do merge do #990.

## 4. Acesso guiado (M11.1)

Componente do desenho (`bj-guia.js`): fundo escurecido com recorte no alvo (`box-shadow 0 0 0 9999px`),
balão 430px com "ACESSO GUIADO, PASSO N DE M", A-/A+ (3 tamanhos: 14,5 / 16,5 / 19px), barra de
progresso, Anterior/Próximo/Concluir, "Ver depois" e "Não quero ver mais"; teclado: Esc = ver depois,
seta direita/Enter = próximo, seta esquerda = anterior. Os 17 passos e textos são os do desenho; o
alvo de cada passo é o elemento equivalente do sistema (menu lateral, links da barra, "Nova Pasta",
busca de pastas, Lixeira, conta do escritório, Indicar, sino, perfil). Passo sem alvo na tela é pulado
(como no desenho), então M pode ser menor que 17 para quem não tem o módulo.

Abre sozinho na tela do Expediente, uma vez, para quem não marcou "Não quero ver mais", não concluiu
e não pediu "Ver depois" nesta sessão. Concluir grava `fim`; "Não quero ver mais" grava `nao`; A-/A+
grava `fonte`.

## 5. Testes

- Unit dos UseCases de gravar/ler `topo.atalhos` (normaliza: só chaves conhecidas, sem repetidas,
  ao menos 1 ligada; chave faltante entra no fim com a marca do padrão, como no desenho) e `guia.estado`.
- Functional: rotas de gravação (CSRF, sem escritório = 409, outro usuário não vê); menu do perfil com
  Configurações e sem "Trocar de conta"; modal com as 3 seções; barra do topo na ordem gravada e sem
  o atalho desligado (filho direto `.navtop-subnav > a`); atalho sem acesso não aparece.
- `MenuDoUsuarioTest` atualizado; textos no catálogo (`menu`), JS na `SemTextoFixoNosExtraidos`.

## Pendente com nome (fora deste PR)
- Configurações: Nomes das colunas do Expediente, Módulos do escritório, Integrações, Cores e
  contraste, Atalhos flutuantes. Seguem em `configuracoes-m8-secoes-e-finblue.md` (02/12).
- "Ajuda e atalhos" continua sem tela própria (já era assim).
