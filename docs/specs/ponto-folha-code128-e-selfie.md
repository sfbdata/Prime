# Folha do ponto: código de barras e assinatura com selfie e localização (M14.1 e M16.1)

Risco ALTO (ponto eletrônico). Pedidos do Farlei de 01/12/2026 (M14 a M16, texto em
`bluejus-coordenacao/farlei-0112-m14-m16-ponto-assinatura.md`). Decisões em
`bluejus-coordenacao/decisoes-farlei-0112.md` (lote 2, Ponto, e a decisão j do Samuel).

Desenho: `docs/design/ponto-assinatura-01-12-26/16 - Ponto Eletronico - VS 08.11.26.dc.html`, a versão do
artefato de 01/12. Ela traz o código de barras e a selfie, que a cópia de 08/11
(`docs/design/redesign-08-11-26/`) não tem. Linhas citadas abaixo como L<n> são desse arquivo.

Spec-mãe da folha: `docs/specs/ponto-desenho-0811.md` (E16). As decisões dela continuam valendo.

## 1. O que muda para quem usa

1. A folha em PDF passa a ter um código de barras Code 128 com o código de validação (`BJF-XXXX-XXXX-XXXX`),
   no canto direito do quadro "Base Legal", com o código escrito embaixo.
2. O escritório pode exigir selfie e localização para assinar a folha. A pessoa tira a selfie pela câmera e
   registra a localização na janela "Assinar folha". Sem os dois, a assinatura não é aceita.
3. A opção fica nas Configurações do Ponto (padrão do escritório, desligada) e na aba Jornada Personalizada do
   colaborador (sim, não ou segue o escritório). A escolha da pessoa vale mais que a do escritório.
4. A folha assinada assim mostra "· selfie e local lat, lng" no carimbo do aceite e a miniatura da selfie entre as
   duas linhas de assinatura. O selo da tela diz "Assinada em dd/mm/aaaa, com selfie e localização".

## 2. M14.1: Code 128 B

- Escrito à mão, sem biblioteca nova (decisão do Coordenador). Conjunto B, início 104, verificador soma ponderada
  módulo 103, parada 106 (com a barra final de 2 módulos), zona de silêncio de 10 módulos de cada lado.
- Classe pura nova `app/src/Ponto/Service/ImagemDaFolha/CodigoDeBarras128.php`: recebe o texto (só ASCII 32 a 126,
  senão `\InvalidArgumentException`) e devolve a sequência de larguras (barra, espaço, barra...). Sem GD.
- Desenho (L734, função `c128` L654-662): dentro do quadro Base Legal, borda DIREITA em `R-6` (930), topo em
  `y+4`, largura máxima 352, altura 23. O módulo é arredondado para pixels inteiros da imagem (escala 2.48):
  módulo = floor(352 × 2.48 / total de módulos), no mínimo 1 px. Barras `#000` sobre fundo `#fff` (o fundo cobre
  a zona de silêncio). Texto do código centrado embaixo, em `y+34.5`, mono 7, `#12242f`.
- Peça nova na `PaginaDaFolha`: `marcar('codigo-de-barras')`, para o teste.
- Se os textos da Base Legal (fonte DejaVu, mais larga que a Arial do desenho) encostarem no código de barras,
  medir com `largura()` e informar: não mudar a posição do desenho sem perguntar.
- Testes: unitário do codificador (verificador conhecido, início/parada, total de módulos, decodificação de volta
  pela própria tabela, recusa de caractere fora do conjunto B) e `ImagemDaFolhaTest` com a peça nova.

### Moldura guilhoché e rótulo do hash

- Conferir `PadroesDaFolha` contra L668-679 (fundo íris, ondas, rosáceas, emblema, marca d'água, moldura dupla,
  bordas guilhoché de 3 senoides, microtexto, faixa lateral). Divergência de valor sem decisão anterior na
  spec-mãe: corrige para o desenho. Divergência com decisão anterior: mantém e lista.
- Rótulo do hash: continua "HMAC-SHA256" (decisão 21 da spec-mãe, `ponto-desenho-0811.md` L1343: o valor é um
  HMAC, o desenho diz "SHA-256"). Sem mudança.

## 3. M16.1: regra de quando exige

`exige = Global liberado E (pessoa !== null ? pessoa : escritório)`

- Global: camada Master (`RecursosDoSistema`), como as outras funções do `FuncoesDoPonto`. Chave nova
  `FuncoesDoPonto::ASSINATURA_COM_SELFIE = 'ponto-assinatura-selfie'`, no catálogo `COM_CAMADA_ESCRITORIO` com
  título "Assinatura da folha com selfie e localização", ícone `bi-camera` e ajuda "Para assinar a folha, o
  colaborador tira uma selfie e registra a localização. Vale como padrão do escritório; em Colaboradores dá para
  ligar ou desligar por pessoa." (L438). Registrar o recurso no catálogo do Master pelo mesmo caminho das outras.
- Escritório: json `chaves` de `ConfiguracaoDoPonto` (sem migration). Esta chave nasce DESLIGADA (L445), ao
  contrário das outras (P96). Fazer pelo menor caminho que não mude as outras chaves (por exemplo, um padrão por
  chave no catálogo, lido por `ligadaNoEscritorio`).
- Pessoa: coluna nova `jornada_colaborador.assinatura_com_selfie BOOLEAN NULL` (null = segue o escritório). A
  jornada é versionada: vale a versão vigente na data da assinatura; sem jornada, segue o escritório. A escolha
  da pessoa (chave da aba Jornada, §5) vale para hoje e para as versões futuras: grava na versão que vale hoje e em
  todas as que passam a valer depois de hoje; as versões passadas não mudam. Sem versão de hoje nem futura, a chave
  recusa (até ter jornada, vale o escritório). Salvar a versão da jornada não mexe nessa escolha (uma porta só, a
  chave); a versão nova copia o valor da anterior.
- Um serviço só (`Ponto/Service/AssinaturaComSelfie` ou nome melhor) responde `exige(User, Tenant, data): bool`.
  A janela, o caso de uso e a tela de Jornada usam ele.

## 4. M16.1: o que grava

Migration `Version20261201190000` (número do Coordenador; fica depois da `Version20261201180000` do SD). Só:

- `ponto_folha_aceite` (a entidade `AceiteDaFolhaDoPonto`): `selfie_chave VARCHAR(255) NULL`,
  `latitude NUMERIC(10,8) NULL`, `longitude NUMERIC(11,8) NULL`, `precisao NUMERIC(10,2) NULL`,
  `localizacao_em TIMESTAMP(0) WITHOUT TIME ZONE NULL` (horário da leitura da posição). Tipos iguais aos do
  `Signatario`. Colunas aprovadas pelo Samuel (decisão j); nenhuma outra.
- `jornada_colaborador.assinatura_com_selfie BOOLEAN DEFAULT NULL`.
- Down simétrico. Ritual da skill `criar-migration` (só essas colunas no arquivo).

Selo do aceite (`DadosDoAceiteDaFolha`): formato 2 com as chaves novas `selfie_sha256`, `latitude`, `longitude`,
`precisao`, `localizacao_em` (nulas quando não exigiu). O leitor aceita os formatos 1 e 2 e continua recusando
chave a mais. O aceite antigo (formato 1) segue válido. O sha256 da selfie fica só dentro do selo (sem coluna).

Selfie:

- Chega como data URL no POST do formulário (campo oculto), como em `EntradaDaAssinatura::selfie()`. Passa por
  `RegravacaoDaSelfie::regravar` (limites e regravação em JPEG já existentes).
- Cifrada pelo `CofreDaSelfie`. Generalizar os dados associados sem mudar o resultado dos métodos atuais do
  `Signatario` (a selfie já gravada tem de continuar abrindo): por exemplo, `cifrarComContexto(jpeg, contexto)`
  e `decifrarComContexto`, com os métodos atuais montando o mesmo contexto de hoje. Contexto do Ponto amarrado a
  escritório, pessoa, competência e número do aceite.
- Chave pela fábrica `ChavesDePonto` (métodos novos da selfie do aceite) e categoria nova em `CategoriaDeArquivo`
  se o padrão pedir. Seguir a skill `armazenamento-de-arquivos` (gravação com `TransacaoComArquivoNovo`; arquivo
  órfão apagado só depois do rollback).
- Cofre sem chave configurada e a regra exigindo: a assinatura é recusada com aviso ao usuário (nunca grava
  aceite sem a selfie exigida).

Localização: JSON no POST, lido como `LocalizacaoDoSignatario::deJson` (ou o mesmo formato). Latitude entre -90 e
90, longitude entre -180 e 180, precisão positiva até o máximo existente. `localizacao_em` é o horário que o
navegador informa; aceito só se não estiver no futuro (tolerância de 2 min) nem mais de 30 min antes do
recebimento; fora disso, a assinatura é recusada.

`AssinarFolhaInput` ganha `selfie` e `localizacao`. `AssinarFolhaDoPontoUseCase` decide pela regra da §3 com a
data do recebimento: exigindo e faltando um dos dois, recusa com "Para assinar, tire a selfie e registre a
localização." (L840). Não exigindo, ignora o que vier (não grava selfie nem posição).

## 5. M16.1: telas

- Janela `templates/ponto/_janela_aceite.html.twig` + `public/js/ponto-folha.js`, quando exige: caixa reforçada
  (L291-303) com o aviso "Assinatura reforçada. O gestor pediu selfie e localização para confirmar que é você quem
  assina. Os dois ficam guardados junto com a assinatura.", moldura da câmera 150×112, estados sem selfie
  ("Abrir a câmera"), câmera aberta (vídeo espelhado, "Tirar a foto"), com selfie ("Tirar outra"), botão
  "Registrar localização"/"Atualizar localização", textos e mensagens literais do inventário (L294-303, L856-860),
  câmera `facingMode:'user', width:640`, foto em JPEG .72, GPS `enableHighAccuracy:true, timeout:12000`. Desvio
  registrado da largura da foto: 320 px de largura; em câmera mais larga que 4:3 a largura sobe até a altura chegar
  a 240 px, o mínimo que o servidor aceita (`RegravacaoDaSelfie::LADO_MINIMO`).
  Erro na hora de confirmar sem os dois: L840. Componentes e valores do desenho, CSS escopado.
- Selo da tela (`AceiteDaFolhaOutput::textoDoSelo`): acrescenta ", com selfie e localização" (L145, L847).
- Folha (`CarimboDoAceiteNaFolha` + `PeDaFolha::declaracao`): carimbo com `' · selfie e local ' + lat5 + ', ' +
  lng5` em negrito 8.6 (sem a selfie, continua 10.5), e a miniatura da selfie (44 de largura, altura até 36,
  proporcional) com a borda esquerda em x 444 (centro 466, fórmula do desenho), base em y+79, fundo branco com folga 1.5, contorno `#34505f` .7, rótulo
  "SELFIE" negrito 5.6 `#34505f` em sy-4 (L726-727). A emissão decifra a selfie pelo cofre; se não abrir, a folha
  sai sem a miniatura e registra o erro no log (nunca quebra a emissão).
- `/ponto/validar` não mostra selfie nem localização (regra atual de `ValidarCodigoDoPontoUseCase`).
- Configurações do Ponto: o interruptor entra pelo catálogo, sem tela nova.
- Aba Jornada Personalizada: o desenho 20 (VS 30.11.26, `sw(!!c.assForte, ...)`) põe uma chave `.sw` logo
  depois de "Registra ponto eletrônico", com o título "Assinatura da folha com selfie e localização" e a dica
  "Ligada, a pessoa só assina a folha de ponto depois de tirar uma selfie e registrar a localização.". No desenho,
  a pessoa sem escolha segue o escritório e mexer na chave grava a escolha dela (o tri-estado aprovado). A chave
  mostra a escolha da pessoa; sem escolha, mostra o valor que vale pelo escritório. Sem versão valendo hoje, mostra a escolha
  gravada na primeira agendada, que só passa a valer quando ela começar (até lá, a assinatura segue o escritório). Mesmo componente e mesmo jeito
  de gravar da chave vizinha (grava na hora). O #998 já está no master.

## 6. Fora desta frente

- Reconhecimento facial: no desenho só existe na batida (não na assinatura). Depende de fornecedor de biometria
  (decisão do Samuel). PR separado.

## 7. Testes mínimos

- Unit: `CodigoDeBarras128`, regra de exigir (as 12 combinações Global × escritório × pessoa null/sim/não),
  `DadosDoAceiteDaFolha` formatos 1 e 2, `CofreDaSelfie` (contexto novo + selfie antiga continua abrindo),
  validação da localização e do horário, carimbo com e sem selfie.
- Integration/Functional: assinar exigindo (com os dois grava colunas, arquivo cifrado e selo; sem um deles recusa
  e não grava), assinar sem exigir (ignora), chave do escritório nasce desligada, jornada grava e copia o
  tri-estado, folha emitida com a peça do código de barras e com a miniatura.

## 8. Estado

- [x] M14.1 código de barras + conferência da moldura (e224a4114; sublinhado da razão social retirado, c2dd6f3b2)
- [x] M16.1 backend (migration, regra, cofre, caso de uso, selo, folha) (e95adfc53)
- [x] M16.1 janela "Assinar folha" e selo da tela (4e71a41be)
- [x] M16.1 aba Jornada (026e000df; pessoa sem jornada própria segue o escritório e recebe aviso)
