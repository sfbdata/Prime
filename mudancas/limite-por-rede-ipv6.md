---
tipo: seguranca
---
## Changelog
- Limites por IP (login, recuperação de senha, cadastro, convite, suporte, assinatura, Voto, vagas, conector e os demais): a chave passa a ser a rede do cliente, pela função única `App\Shared\Http\RedeDoCliente`. IPv4 continua inteiro; IPv6 conta pelo prefixo /64, para quem troca de endereço dentro da própria rede não ganhar um limite novo. Vale também para o teto diário de códigos de senha por conta e IP, contado no banco. IPv4 escrito em IPv6 vira IPv4. Auditoria, aceite de termos e evidência de assinatura seguem com o IP inteiro. Teste de arquitetura recusa limite novo com `getClientIp()` cru.
- API do Med: o 404 e o 405 também saem com `Cache-Control: no-store` quando o caminho vem codificado.

## Para o cliente
- A proteção contra muitas tentativas seguidas (na entrada, na recuperação de senha, no cadastro e nas páginas públicas) ficou mais forte para conexões de internet do tipo IPv6: trocar de endereço dentro da mesma rede não libera novas tentativas.
