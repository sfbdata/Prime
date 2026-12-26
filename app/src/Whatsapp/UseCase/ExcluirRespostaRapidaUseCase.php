<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ItemNaoEncontradoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioEditaException;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Excluir resposta rápida no modal (B9): só o primário. A resposta padrão apagada não volta (as cinco só nascem com a
 * configuração do escritório). A exclusão vai para a trilha, na categoria de configuração, com o id e o atalho, sem o
 * texto.
 */
final readonly class ExcluirRespostaRapidaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private RespostaRapidaDoWhatsappRepository $respostas,
        private PrimarioDoWhatsapp $primario,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
    ) {
    }

    /**
     * @throws SoOPrimarioEditaException
     * @throws ItemNaoEncontradoNoWhatsapp a resposta não é do escritório
     */
    public function executar(User $usuario, Tenant $tenant, int $respostaId): void
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw new SoOPrimarioEditaException();
        }
        $resposta = ($respostaId > 0 ? $this->respostas->doEscritorio($tenant, $respostaId) : null)
            ?? throw new ItemNaoEncontradoNoWhatsapp();

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $resposta): void {
            $dados = ['resposta_id' => $resposta->getId(), 'atalho' => $resposta->getAtalho()];
            $this->respostas->remover($resposta, flush: true);
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'resposta_rapida_excluida', $dados, $usuario, $this->papel->de($usuario, $tenant));
            $this->em->flush();
        });
    }
}
