<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\TelaDoWhatsappOutput;
use App\Whatsapp\DTO\TopoDoWhatsappOutput;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use Psr\Clock\ClockInterface;

/**
 * A conexão do escritório da sessão, se quem olha é primário (mostra ou não o botão F13) e, com o número conectado, os
 * selos do topo (número, conta verificada, expediente). Só leitura.
 */
final class ObterTelaDoWhatsappUseCase
{
    public function __construct(
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly PrimarioDoWhatsapp $primario,
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant): TelaDoWhatsappOutput
    {
        $conexao = $this->conexoes->doEscritorio($tenant);
        $topo = null !== $conexao && SituacaoDaConexao::Conectada === $conexao->getSituacao()
            ? TopoDoWhatsappOutput::de(
                $conexao,
                $this->configuracoes->doEscritorio($tenant) ?? new ConfiguracaoDoWhatsapp($tenant),
                \DateTimeImmutable::createFromInterface($this->relogio->now()),
            )
            : null;

        return TelaDoWhatsappOutput::de($conexao, $this->primario->ehPrimario($usuario, $tenant), $topo);
    }
}
