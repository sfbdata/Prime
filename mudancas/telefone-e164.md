---
tipo: interno
---
## Changelog
- Serviço único de telefone em `App\Shared\Telefone`: `NormalizadorDeTelefone` transforma o telefone escrito de qualquer jeito (máscara, com ou sem 55, celular sem o nono dígito, prefixo 0 ou 00, `wa_id` da Meta) no E.164 só com dígitos, e recusa o que não fecha (sem DDD, DDD inexistente, dígitos a mais ou a menos, dois números no mesmo campo, ramal, prefixo de operadora, 0800). Base da frente do WhatsApp pela API oficial; nenhum cadastro existente muda.

## Para o cliente
- Preparação para a central de WhatsApp: o sistema passa a reconhecer o mesmo telefone escrito de jeitos diferentes, como "(61) 9999-8888" e "+55 61 99999-8888". Os telefones já cadastrados continuam como estão.
