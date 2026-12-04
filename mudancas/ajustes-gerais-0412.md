---
tipo: alteracao
---
## Changelog
- Código de verificação do PDF do Cálculo: os novos têm 12 caracteres (BJC- mais 12 letras ou números, no lugar de 8). Os já emitidos, de 8, continuam sendo verificados na página pública.
- Comandos de sincronização com o Drive: a reconciliação em modo importar só age em escritório onde o usuário informado tem vínculo ativo, e o vínculo de arquivos usa o Drive do próprio escritório.
- Conferência de segredos de produção (app:conferir-segredos e go-live-check.sh): passa a recusar a senha do banco, a chave do DataJud e o endereço de e-mail que ainda são os do modelo, e segredos curtos do Ponto e do Voto. Valores nunca aparecem na saída. O go-live-check.sh passa a falhar (antes só avisava) para valor de exemplo.
- Varredura semanal de segredos no histórico e nos arquivos (workflow separado, somente leitura, saída com valores ocultos). Lista de exceções conhecidas atualizada.
- Build da imagem ignora arquivos de chave e certificado (mesmas regras do .gitignore).
- nginx de produção: cabeçalho de política de conteúdo com frame-ancestors e base-uri restritos ao próprio site.
- Redirecionamento de volta no Push Processual recusa barra invertida e caracteres de controle no endereço.
- JavaScript: BJ_T.th() para montar HTML com parâmetros escapados; filtro Twig json_no_script no lugar de json_encode|raw nos blocos de script; testes que mantêm essas regras e a lista de rotas liberadas sem escritório.

## Para o cliente
- O código de verificação dos PDFs de cálculo emitidos a partir de agora é mais longo (12 caracteres depois de BJC-). Os PDFs já emitidos continuam sendo conferidos normalmente na página de verificação.
- No Push Processual, o botão Voltar leva sempre a uma tela do próprio BlueJus.
