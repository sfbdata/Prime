<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use App\Whatsapp\DTO\EscritorioNaLiberacaoDoWhatsappOutput;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A grade "Liberação por escritório" da aba "WhatsApp" do Master (spec whatsapp-api-oficial-1812, A17): os escritórios
 * ativos (nem suspensos nem excluídos), cada um com o nome e se o WhatsApp está liberado para ele. Só leitura; visão de
 * plataforma, por isso exige o Master de novo (o controller já exige, mas o UseCase não confia).
 */
final class ObterLiberacoesDoWhatsappUseCase
{
    public function __construct(
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
    ) {
    }

    /** @return list<EscritorioNaLiberacaoDoWhatsappOutput> */
    public function executar(User $master): array
    {
        if (!in_array(RegraDosMasters::PAPEL_MASTER, $master->getRoles(), true)) {
            throw new AccessDeniedException('Só o Master libera o WhatsApp para um escritório.');
        }

        return array_map(
            EscritorioNaLiberacaoDoWhatsappOutput::daLinha(...),
            $this->configuracoes->listarEscritoriosParaOMaster(),
        );
    }
}
