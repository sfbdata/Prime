---
tipo: novidade
---
## Changelog
- Folha de ponto em PDF: código de barras Code 128 (conjunto B) com o código de validação da folha (`BJF-XXXX-XXXX-XXXX`), no canto direito do quadro "Base Legal", com o código escrito embaixo (pedido de 01/12, M14.1). Escrito sem biblioteca nova. O nome do escritório no alto da folha perdeu o sublinhado, como no desenho de 01/12.
- Assinatura da folha com selfie e localização (M16.1): quando a regra pede, a janela "Assinar folha" mostra a caixa "Assinatura reforçada", abre a câmera para a selfie e registra a localização pelo navegador. Sem os dois, a assinatura é recusada.
- Regra: vale só com a função liberada pelo Master; depois, a escolha da pessoa (aba Jornada Personalizada em Colaboradores) e, sem escolha, a do escritório (Configurações do Ponto, nasce desligada).
- O que fica guardado: a selfie cifrada no cofre da assinatura eletrônica, a latitude, a longitude, a precisão e o horário da localização. O selo do aceite passa ao formato 2 e sela o código da selfie e a localização; o aceite antigo continua válido. Mexer nesses dados no banco faz a folha aparecer como alterada.
- A folha assinada assim mostra "· selfie e local lat, lng" no carimbo do aceite e a miniatura da selfie entre as duas linhas de assinatura. O selo da tela diz "Assinada em dd/mm/aaaa, com selfie e localização". A página pública de validação não mostra selfie nem localização.
- Aba Jornada Personalizada: chave "Assinatura da folha com selfie e localização", que grava na hora a escolha da pessoa, na jornada de hoje e nas já agendadas (salvar a jornada não mexe nela). Quem ainda não tem jornada própria segue o escritório e recebe um aviso ao tentar mudar.
- Migration `Version20261201190000` (aditiva): colunas `selfie_chave`, `latitude`, `longitude`, `precisao` e `localizacao_em` em `ponto_folha_aceite`, e `assinatura_com_selfie` em `jornada_colaborador`.

## Para o cliente
- A folha de ponto em PDF agora traz um código de barras com o código de validação, que um leitor comum consegue ler para conferir a folha.
- O escritório pode exigir que o colaborador tire uma selfie e registre a localização na hora de assinar a folha de ponto. A opção fica nas Configurações do Ponto (desligada no começo) e pode ser ligada ou desligada para cada pessoa em Colaboradores, na aba Jornada Personalizada. A folha assinada assim mostra a foto e a localização junto da assinatura.
