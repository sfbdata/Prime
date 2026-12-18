<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use App\Whatsapp\Exception\EscritorioNaoEncontradoException;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * "Liberar todos" e "Bloquear todos" da aba "WhatsApp" do Master: aplica o estado aos escritórios ativos de uma vez.
 * Quem já está no estado pedido não é regravado (nem ganha linha). Cada escritório passa pelo mesmo caminho da chave
 * individual. Devolve quantos escritórios mudaram.
 */
final class AlterarLiberacaoDoWhatsappParaTodosUseCase
{
    public function __construct(
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
        private readonly AlterarLiberacaoDoWhatsappUseCase $porEscritorio,
    ) {
    }

    public function executar(bool $liberado, User $master): int
    {
        if (!in_array(RegraDosMasters::PAPEL_MASTER, $master->getRoles(), true)) {
            throw new AccessDeniedException('Só o Master libera o WhatsApp para um escritório.');
        }

        $alterados = 0;
        foreach ($this->configuracoes->listarEscritoriosParaOMaster() as $linha) {
            if ($linha['liberado'] === $liberado) {
                continue;
            }
            try {
                $this->porEscritorio->executar($linha['tenant_id'], $liberado, $master);
            } catch (EscritorioNaoEncontradoException) {
                // Suspenso ou excluído no meio do laço: pula.
                continue;
            }
            ++$alterados;
        }

        return $alterados;
    }
}
