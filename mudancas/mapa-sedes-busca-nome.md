---
tipo: novidade
---
## Changelog
- Sedes do escritório: o campo de busca do mapa acha o lugar pelo nome (loja, escritório, fórum), além do CEP e do endereço. Com vários resultados, aparece uma lista para escolher (setas, Enter e Esc funcionam); com um só, o marcador vai direto. A busca prefere o que está perto da área aberta no mapa, sem esconder o resto.
- A busca usa o Nominatim do OpenStreetMap, gratuito e sem chave, dentro da política de uso: no máximo um pedido por segundo (fila única em `js/sedes-busca-lugar.js`, também para o caminho do CEP), sem busca enquanto se digita e sem repetir o mesmo pedido. A máscara do CEP só vale quando o campo tem apenas números.

## Para o cliente
- Na tela de Sedes, dá para achar o endereço digitando o nome do lugar, como nos aplicativos de mapa: o nome da loja, do escritório ou do fórum. Se houver mais de um lugar com aquele nome, o sistema mostra uma lista para você escolher o certo.
