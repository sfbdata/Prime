---
tipo: interno
---
## Changelog
- Varredura semanal de segredos: os dois tokens fictícios dos testes do Voto (`RegistrarVotoUseCaseTest` e `EnviarComprovantePorEmailUseCaseTest`) entram na lista de falsos positivos (`.gitleaksignore`), no formato da varredura da árvore. A varredura de 15/12 parou neles.

## Para o cliente
- A conferência automática que procura senhas esquecidas no código passou a reconhecer dois valores de teste do Voto, que são fictícios, e voltou a rodar até o fim toda semana.
