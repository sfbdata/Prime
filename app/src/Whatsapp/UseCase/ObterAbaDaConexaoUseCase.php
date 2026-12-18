<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\AbaDaConexaoOutput;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * Monta a aba Conexão do WhatsApp (desenho 22, C01 a C12) para o primário do escritório da sessão: a conexão, o
 * horário, as mensagens automáticas e o aceite. Só leitura; os repositórios filtram pelo escritório. Sem configuração
 * gravada, valem os padrões do desenho (a mesma entidade, sem persistir).
 */
final class ObterAbaDaConexaoUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
    ) {
    }

    /** @throws SoOPrimarioConfiguraOWhatsapp */
    public function executar(User $usuario, Tenant $tenant, ?\DateTimeImmutable $agora = null): AbaDaConexaoOutput
    {
        $this->primario->exigir($usuario, $tenant);

        return AbaDaConexaoOutput::de(
            $this->conexoes->doEscritorio($tenant),
            $this->configuracoes->doEscritorio($tenant) ?? new ConfiguracaoDoWhatsapp($tenant),
            $tenant,
            $usuario,
            $agora ?? new \DateTimeImmutable(),
        );
    }
}
