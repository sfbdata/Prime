<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\Entity\Auth\User;
use App\MasterMed\DTO\ConfiguracaoDoMed;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use Psr\Log\LoggerInterface;

/**
 * Manda ao Med a ordem `configuracao.definir` depois que o BlueJus guardou a configuração (spec master-med 4, regra 8).
 *
 * DESLIGADO por padrão (`$ligado = false`): o Med ainda responde `nao_suportada` a esse tipo, então nenhuma ordem sai e a
 * tela diz "Guardado no BlueJus, aguardando o Med". Para ligar, quando o PR do Med aceitar o tipo e confirmar as
 * chaves: troque o padrão do construtor para `true` (ou ligue por `services.yaml` com `$ligado: true`). Nada além disso.
 * Ligado, chama {@see PedirOrdemAoMedUseCase}; a falha do envio não desfaz a configuração já guardada.
 */
final class EnvioDaConfiguracaoAoMed
{
    public const TIPO_DA_ORDEM = 'configuracao.definir';

    public function __construct(
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        private readonly LoggerInterface $logger,
        private readonly bool $ligado = false,
    ) {
    }

    public function enviar(ConfiguracaoDoMed $configuracao, User $pedidaPor): void
    {
        if (!$this->ligado) {
            return;
        }
        try {
            $this->pedirOrdem->executar(new PedidoDeOrdemInput(self::TIPO_DA_ORDEM, null, $configuracao->dadosDaOrdem(), $pedidaPor));
        } catch (\Throwable $falha) {
            $this->logger->error('med_api.configuracao_nao_enviada', ['erro' => $falha::class]);
        }
    }
}
