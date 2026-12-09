---
tipo: interno
---
## Changelog
- Vhost do Med BlueJus para o nginx compartilhado (`scripts/vps/vhosts/med.conf.https-pendente`):
  `med.bluejus.com.br` e `*.bluejus.com.br` repassados ao `med_nginx_prod`, com certificado curinga,
  IP real sobrescrito no `X-Forwarded-For` e log de acesso sem o token da troca de senha. Ainda não ativo.
