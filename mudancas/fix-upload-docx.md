---
tipo: correcao
---
## Changelog
- Upload de documento: o .docx, o .xlsx e o .pptx que trazem `docProps/` antes da parte principal o finfo lê como `application/octet-stream`, e eram recusados com "Tipo de arquivo não permitido: application/octet-stream" (falha do Farlei, 26/12). O mesmo valia para PDF com bytes antes do `%PDF-` e para CSV/TXT em UTF-16 sem BOM.
- Nova `App\Shared\Service\ConferenteDeTipoDeArquivo`: quando o finfo devolve um genérico (`application/octet-stream`, `application/zip` ou `application/CDFV2`), o tipo da extensão só vale se o conteúdo provar (pacote que declara o tipo por dentro, `%PDF-` nos primeiros 1024 bytes, assinatura OLE do Office antigo, texto UTF-16 sem caractere de controle). Sem prova, segue recusado. A conferência de pacote e de Office antigo do `UploadPecaUseCase` mudou para lá, sem mudar a regra.
- Usam a conferência: aba Documentos da pasta (`UploadPecaUseCase`), contrato do financeiro da pasta, documentos do cliente, documentos de caso, acordo e carteira da cobrança e o currículo do trabalho externo. O `.doc`, o `.xls` e o `.ppt` que o finfo só reconhece como contêiner (`application/CDFV2`) passam a valer pelo tipo da extensão nesses caminhos também, como já valia na pasta.
- `FonteDeUploadHttp`: a extensão gravada é a do nome quando o conteúdo provou o tipo (o .docx do cliente e da cobrança deixa de ser gravado como `.bin`); sem prova, segue a adivinhada do conteúdo.

## Para o cliente
- Arquivos do Word, do Excel e do PowerPoint (e alguns PDFs) que o sistema recusava com "Tipo de arquivo não permitido" agora sobem normalmente nos documentos da pasta, do cliente e da cobrança. Um arquivo que não é o que a extensão diz continua recusado.
