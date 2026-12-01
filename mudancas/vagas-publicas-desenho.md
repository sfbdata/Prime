---
tipo: alteracao
---
## Changelog
- Página pública `/vagas-juridicas` conferida item a item com o desenho "Vagas Publicas - VS 22.10.26" (cópia em `docs/design/vagas-publicas-22-10-26/`). Corpo da página já batia com o desenho; mudou o cabeçalho HTML.
- Página geral passa a entrar no Google: `meta robots` "index, follow" e sem o cabeçalho `X-Robots-Tag: noindex`. O link com token (`/vagas-juridicas/{token}`) continua fora do buscador, como no desenho, em que as vagas do link vêm depois do `#`.
- Título, descrição (`meta description`) e `og:title`, `og:description` e `og:type` com os textos do desenho, em português e inglês.
- Imagem de compartilhamento (`og:image`) passa a ser PNG (`bluejus-logo-cor-completo.png`): WhatsApp e redes não mostram o SVG de antes.
- Endereço com `#p=esc` abre direto em "Quero contratar", como no desenho (o `?p=esc` continua valendo).
- Textos do `vagas-publicas.js` (aviso depois da inscrição e erros do formulário) saíram do código para o catálogo `trabalho_externo.vagas_publicas.js.*`, em português e inglês; o arquivo entrou na conferência `SemTextoFixoNosExtraidosArquiteturaTest`.
- Cadastro "Quero receber as vagas" conferido (pedido M5.2): grava no servidor (`InteressadoEmVagas`) e chega ao Trabalho Externo no painel de Currículos (contador de inscritos e CSV dos alertas). Nada faltava.

## Para o cliente
- A página de vagas jurídicas do BlueJus agora pode aparecer nas buscas do Google, com título e descrição próprios. Quem compartilha o link da página no WhatsApp ou nas redes vê o novo resumo.
- Os links de vagas que um escritório compartilha continuam fora das buscas: só abre quem recebeu o link.
