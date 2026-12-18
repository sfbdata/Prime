<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\Exception\EscritorioDoPlanoBNaoEncontrado;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\EscritorioDoPlanoB;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * O Master abre o plano B de um escritório e vê a conexão: estado, origem, número, identificadores da Meta e datas. Nada
 * de conteúdo (B5): quem monta a resposta usa {@see ConexaoDoWhatsappOutput::paraOMaster()}. Sem conexão: null.
 */
final class VerConexaoParaOMasterUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $guarda,
        private readonly EscritorioDoPlanoB $escritorios,
        private readonly ConexaoWhatsappRepository $conexoes,
    ) {
    }

    /**
     * @throws AccessDeniedException
     * @throws EscritorioDoPlanoBNaoEncontrado
     */
    public function executar(User $master, int $tenantId): ?ConexaoDoWhatsappOutput
    {
        $this->guarda->exigirMaster($master);
        $conexao = $this->conexoes->doEscritorioParaOMaster($this->escritorios->ativo($tenantId));

        return null === $conexao ? null : ConexaoDoWhatsappOutput::de($conexao);
    }
}
