---
tipo: correcao
---
## Changelog
- nginx de produção: `Permissions-Policy` passa de `camera=()` para `camera=(self)` nos dois blocos com TLS. Com `camera=()` o navegador recusava a câmera sem perguntar, e a selfie da assinatura da folha do Ponto (v3.18.0) e a leitura de QR Code da aba Validar da assinatura eletrônica não abriam a câmera em produção. Microfone segue bloqueado. Teste novo `CameraNoNginxDeProducaoArquiteturaTest` e runbook da selfie atualizado.

## Para o cliente
- Na assinatura da folha de ponto, o botão "Abrir a câmera" volta a abrir a câmera do celular ou do computador para a selfie. O navegador pede a sua permissão na primeira vez. A leitura de QR Code para validar um documento assinado também passa a funcionar pela câmera.
