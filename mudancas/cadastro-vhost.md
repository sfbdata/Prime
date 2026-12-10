---
tipo: interno
---
## Changelog
- Vhost do Cadastro Urbano para o nginx compartilhado (`scripts/vps/vhosts/cadastro.conf.https-pendente`):
  `cadastro.bluejus.com.br` repassado ao `cadastro_nginx_prod`, com certificado curinga, IP real
  sobrescrito no `X-Forwarded-For`, corpo de até 16 MB e limite de pedidos nas rotas de entrada. Ainda não ativo.

## Para o cliente
- O Cadastro Urbano ganha o endereço próprio, cadastro.bluejus.com.br. Ele será
  publicado em breve, quando o sistema entrar no ar.
