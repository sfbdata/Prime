---
tipo: novidade
---
## Changelog
- Voto: campo novo "Link da gravação" na assembleia (coluna `voto.assembleia.link_da_gravacao`, migration `Version20261209140000`). Só https, até 500 caracteres; vazio apaga; vale em qualquer estado, inclusive encerrada.
- Rota nova `POST /voto/assembleias/{id}/link-da-gravacao` (`voto_assembleia_link_da_gravacao`), com CSRF e a mesma guarda da sala virtual; UseCase novo `DefinirLinkDaGravacaoDaAssembleiaUseCase` (outro escritório vira "não encontrada").
- Formulário de criar e editar ganha o campo logo abaixo da "Sala virtual". O cartão da assembleia ganha o item de menu "Link da gravação" (também com a votação encerrada ou em simulação) e a linha "Gravação: link".
- A minuta de ata (DOCX e PDF) e a ata imprimível trazem a linha "Gravação completa da assembleia: link" quando o link está preenchido; vazio, ficam iguais. O link não aparece no portal do eleitor nem na cédula.

## Para o cliente
- Agora você pode guardar na assembleia o link do vídeo da reunião gravada (por exemplo, do Meet ou do Google Drive). Cole depois que a reunião terminar, pelo menu da assembleia em "Link da gravação" ou pelo formulário de editar.
- O link aparece na tela de gestão da assembleia e na ata (minuta em Word, em PDF e ata para imprimir), para quem lê a ata chegar ao vídeo completo.
- Só links seguros (começam com https://) são aceitos. Os moradores e votantes não veem esse link no portal de votação.
