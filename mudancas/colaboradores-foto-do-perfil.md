---
tipo: alteracao
---
## Changelog
- Colaboradores (`/tenant/{id}/users`, desenho 20): o círculo `.av` mostra a foto do perfil de quem tem foto, na lista dos ativos, na seção "Desligados", no "Ver" do desligado e na ficha do colaborador. Sem foto, ou se a foto não carregar, voltam as iniciais. Mesmo tamanho e cor do `.av`; a foto sai da rota `app_profile_foto_serve`, a mesma do avatar da pasta. Ativos pelo mapa `findFotoPorColaboradores` (uma consulta) e desligados na mesma consulta da lista de desligados: nenhuma consulta por pessoa.

## Para o cliente
- Na tela Colaboradores, cada pessoa agora aparece com a foto do perfil, inclusive quem já saiu do escritório. Quem ainda não pôs foto continua com as iniciais do nome.
