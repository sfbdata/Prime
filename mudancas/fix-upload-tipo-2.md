---
tipo: correcao
---
## Changelog
- Continuação da correção do upload de tipo genérico (PR #1244): os uploads que ainda decidiam só pelo finfo passam pelo `ConferenteDeTipoDeArquivo`, que aceita o genérico só quando o conteúdo prova a extensão do nome.
- Nova restrição `App\Shared\Validacao\TipoDeArquivoConferido` (com o validador), no lugar do `mimeTypes` do `Assert\File`. O tamanho continua no `Assert\File`, antes, num `Assert\Sequentially`: acima do limite só aparece a mensagem do tamanho. O tipo que o finfo já dava continua valendo quando está na lista (o .pptx que o finfo lê como `application/zip` segue entrando no chamado); o provado pelo conteúdo só soma.
  - Service Desk (`ChamadoType`): os mesmos tipos e a mesma mensagem; o .docx com `docProps/` antes de `word/` e o .doc que o finfo chama de `application/CDFV2` passam a entrar.
  - Ponto (`RestricoesAnexoJustificativa::constraint()`, criação, edição e lote da justificativa): os mesmos PDF/JPEG/PNG e as mesmas mensagens do catálogo; o PDF com bytes antes do `%PDF-` passa a entrar.
- Só PDF (ou PDF e imagem), com a mesma lista de antes: rascunho e PDF assinado enviado da Assinatura Eletrônica, edital da assembleia do Voto, comprovante de pagamento do Trabalho Externo, comprovante da baixa de recompensa e versão de documento jurídico do Master. O PDF com bytes antes do `%PDF-` (que o finfo lê como `application/octet-stream`) passa a entrar.

## Para o cliente
- PDFs e arquivos do Word que alguns programas salvam de um jeito diferente, e que o sistema recusava como "tipo não permitido", agora sobem também nos anexos do Service Desk, nas justificativas do ponto, na assinatura eletrônica, no edital da assembleia e nos comprovantes de pagamento. Arquivo que não é o que a extensão diz continua recusado.
