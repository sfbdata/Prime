<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RegraDosMasters;
use App\Repository\TenantRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Exception\EscritorioNaoEncontradoException;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\RespostasRapidasPadrao;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * O Master libera (ou bloqueia) o WhatsApp para UM escritório (spec whatsapp-api-oficial-1812, A17). Liberar não liga
 * nada sozinho: só abre a tela de conexão para o escritório. Sem linha de configuração, ela nasce aqui, com as cinco
 * respostas rápidas padrão ({@see RespostasRapidasPadrao}, PR 2.3); a configuração que já existe não ganha as respostas de
 * novo (o escritório pode ter apagado alguma). O "Liberar todos" passa por aqui, escritório a escritório.
 *
 * Escritório inexistente, suspenso ou excluído: {@see EscritorioNaoEncontradoException} (404). A auditoria vai para o
 * escritório alterado, não para o da sessão do Master.
 */
final class AlterarLiberacaoDoWhatsappUseCase
{
    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly RespostasRapidasPadrao $respostasPadrao,
    ) {
    }

    public function executar(int $tenantId, bool $liberado, User $master): void
    {
        if (!in_array(RegraDosMasters::PAPEL_MASTER, $master->getRoles(), true)) {
            throw new AccessDeniedException('Só o Master libera o WhatsApp para um escritório.');
        }
        $tenant = $this->escritorioAtivo($tenantId);

        $this->escopoDePlataforma->executarComoConta(
            (int) $tenant->getId(),
            fn () => $this->gravar($tenant, $liberado),
        );
    }

    private function gravar(Tenant $tenant, bool $liberado): void
    {
        $configuracao = $this->configuracoes->doEscritorioParaOMaster($tenant);
        if ($configuracao === null) {
            $configuracao = new ConfiguracaoDoWhatsapp($tenant);
            $this->respostasPadrao->semear($tenant);
        }
        if ($liberado) {
            $configuracao->liberarPeloMaster();
        } else {
            $configuracao->bloquearPeloMaster();
        }
        $this->configuracoes->salvar($configuracao, flush: true);
    }

    private function escritorioAtivo(int $tenantId): Tenant
    {
        $tenant = $tenantId > 0 ? $this->tenants->find($tenantId) : null;
        if (!$tenant instanceof Tenant || $tenant->isActive() !== true || $tenant->getExcluidoEm() !== null) {
            throw new EscritorioNaoEncontradoException($tenantId);
        }

        return $tenant;
    }
}
