---
tipo: novidade
---
## Changelog
- Documentos da pasta (e a importação em lote, que usa o mesmo envio) passam a aceitar PowerPoint antigo (.ppt), e-mail do Outlook (.msg), áudio .wav e .m4a e compactados .rar e .7z, com o tipo conferido pelo conteúdo do arquivo.
- Arquivos do Office antigo (.doc, .xls, .ppt, .msg) que o servidor reconhece só como contêiner genérico ficam com o tipo da extensão; sem uma dessas extensões, continuam recusados. Esses arquivos, e os pacotes conferidos por dentro, são gravados com a extensão conferida (antes saíam .bin ou .zip).
- .docx e .xlsx agora são conferidos por dentro, como .pptx e .odt: um .zip renomeado para .docx é recusado em vez de ser guardado como zip.
- Programas e scripts (exe, bat, cmd, js, vbs, msi, ps1, sh e afins) são recusados pela extensão, mesmo quando o conteúdo parece texto ou o nome termina em ponto.
- Compressão continua só para PDF e imagem; os novos tipos são guardados como estão.

## Para o cliente
- Nos Documentos da pasta você agora pode anexar apresentações antigas do PowerPoint (.ppt), e-mails salvos do Outlook (.msg), áudios .wav e .m4a e arquivos compactados .rar e .7z. Eles ficam guardados como chegaram.
- Programas e scripts (como .exe, .bat e .js) continuam bloqueados, para proteger o escritório.
