<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * A fábrica do {@see MotorFacial} em `config/services.yaml`, no molde da `EscolhaDoSeladorDePdf`: sem
 * `PONTO_FACIAL_URL` ou sem `PONTO_FACIAL_TOKEN` (vazios = não configurado), vale o {@see MotorFacialNaoConfigurado} e
 * nenhum pedido sai; com os dois, o {@see HttpMotorFacial}.
 *
 * Nunca lança: o contêiner sobe com as variáveis vazias (a suíte não tem o serviço facial).
 */
final readonly class EscolhaDoMotorFacial
{
    public function __construct(
        private HttpMotorFacial $http,
    ) {
    }

    public function motor(): MotorFacial
    {
        return $this->http->configurado() ? $this->http : new MotorFacialNaoConfigurado();
    }
}
