---
tipo: interno
---
## Changelog
- Gancho do certbot para o desafio DNS-01 pela API de DNS da Hostinger
  (`scripts/vps/certbot-dns-hostinger.sh`), para emitir e renovar sozinho o certificado curinga
  `*.bluejus.com.br` do Med. Token só em arquivo do root, nunca na linha de comando. Teste:
  `bash scripts/testar-certbot-dns-hostinger.sh`.
