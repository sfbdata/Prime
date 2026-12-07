<?php

declare(strict_types=1);

namespace App\Master\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\DTO\MasterAlteradoOutput;
use App\Master\DTO\PromoverMasterInput;
use App\Master\Enum\ProdutoDoMaster;
use App\Master\Exception\OperacaoDeMasterRecusada;
use App\Master\Service\RegraDosMasters;
use App\Repository\UserRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Repository\UserTenantRepository;

/**
 * Promove um usuário da conta (secundário ou primário do escritório) a Master secundário (spec docs/specs/perfis-1.2-masters.md, M1 a M7)
 * ou a Master Med (spec docs/specs/master-med-perfil-e-casca.md §4c, P1 a P3 e P8).
 *
 * Quem dispara: o Master primário, no bloco "Masters do sistema" da aba Permissões de /master. O
 * controller exige ROLE_SUPER_ADMIN; a regra de que só o PRIMÁRIO promove (M3) mora aqui, para o
 * Master secundário ser recusado mesmo forjando o POST.
 * Objetivo: no produto BlueJus (o padrão), dar a outra pessoa os poderes do sistema (o bypass total do
 * ROLE_SUPER_ADMIN); no produto Med BlueJus, dar só a administração do Med (ROLE_MASTER_MED), sem nenhum poder do
 * sistema BlueJus.
 * Pré-condições (M5, as mesmas nos dois produtos): o alvo existe, a conta dele está ativa e tem vínculo ATIVO com o
 * escritório em que o Master primário está. Qualquer perfil serve, inclusive o de sistema (o primário do escritório):
 * decisão do dono em 29/10, que revogou a recusa antiga. BlueJus: o alvo ainda não é Master. Med: o alvo não é Master
 * do BlueJus (que já administra o Med) nem já Master Med.
 * Fluxo principal: carrega o alvo, aplica as recusas, acrescenta aos papéis dele SÓ o papel do produto
 * (ProdutoDoMaster::papel(): ROLE_SUPER_ADMIN ou ROLE_MASTER_MED; os demais ficam como estão) e grava.
 * Fluxos alternativos: ator não é o primário; sem escritório na sessão; alvo inexistente, inativo,
 * já Master (ou já Master Med, no Med) ou sem vínculo ativo com o escritório. Todos recusados com mensagem.
 * Pós-condições: o alvo é Master secundário (BlueJus) ou Master Med (Med); o vínculo com o escritório não muda. O
 * produto Med nunca dá ROLE_SUPER_ADMIN nem ROLE_MASTER_PRIMARIO.
 * Auditoria (M7, P8): User é Auditavel; o AuditLogSubscriber grava a troca de `roles` no flush, dentro do
 * EscopoDeAuditoriaDePlataforma: sem escritório, visível só na trilha do Master.
 * Regra não óbvia: a busca do vínculo é pelo par (alvo, escritório da sessão). Usuário de outro
 * escritório não encontra vínculo e para aqui, mesmo com um id forjado. As guardas são as mesmas nos dois produtos
 * e moram só aqui; o produto muda apenas a recusa de "já é" e o papel gravado.
 */
final class PromoverMasterUseCase
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserTenantRepository $userTenantRepository,
        private readonly RegraDosMasters $regraDosMasters,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
    ) {
    }

    public function executar(PromoverMasterInput $input): MasterAlteradoOutput
    {
        $this->exigirMasterPrimario($input->ator);
        $escritorio = $this->exigirEscritorio($input->escritorio);
        $alvo = $this->carregarAlvo($input->alvoId, $input->produto);
        $this->exigirUsuarioDoEscritorio($alvo, $escritorio);

        // Só o papel do produto: no Med, ROLE_MASTER_MED e nada mais (nunca ROLE_SUPER_ADMIN).
        RegraDosMasters::darPapeis($alvo, $input->produto->papel());
        // Ato de plataforma: a troca de roles vai para o audit_log sem escritório (M7).
        $this->escopoDePlataforma->executar(fn () => $this->userRepository->salvar($alvo, flush: true));

        return MasterAlteradoOutput::fromEntity($alvo);
    }

    private function exigirMasterPrimario(User $ator): void
    {
        if (!$this->regraDosMasters->ehMasterPrimario($ator)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_SO_PRIMARIO);
        }
    }

    private function exigirEscritorio(?Tenant $escritorio): Tenant
    {
        if ($escritorio === null) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_OUTRO_ESCRITORIO);
        }

        return $escritorio;
    }

    private function carregarAlvo(int $alvoId, ProdutoDoMaster $produto): User
    {
        $alvo = $alvoId > 0 ? $this->userRepository->find($alvoId) : null;
        if ($alvo === null) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_SEM_ESCOLHA);
        }

        if (!$alvo->isActive()) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_CONTA_DESATIVADA);
        }

        $this->exigirQueAindaNaoAdministra($alvo, $produto);

        return $alvo;
    }

    /**
     * BlueJus: o alvo ainda não é Master. Med: o Master do BlueJus já administra o Med (MM3) e quem já é Master Med
     * não é promovido de novo.
     */
    private function exigirQueAindaNaoAdministra(User $alvo, ProdutoDoMaster $produto): void
    {
        if ($this->regraDosMasters->ehMaster($alvo)) {
            throw new OperacaoDeMasterRecusada($produto === ProdutoDoMaster::Med
                ? OperacaoDeMasterRecusada::RECUSA_JA_ADMINISTRA_O_MED
                : OperacaoDeMasterRecusada::RECUSA_JA_MASTER);
        }

        if ($produto === ProdutoDoMaster::Med && $this->regraDosMasters->ehMasterMed($alvo)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_JA_MASTER_MED);
        }
    }

    private function exigirUsuarioDoEscritorio(User $alvo, Tenant $escritorio): void
    {
        $vinculo = $this->userTenantRepository->findAtivoPorUserETenant($alvo, $escritorio);
        if ($vinculo === null || !$vinculo->isActive() || !$this->mesmoEscritorio($vinculo->getTenant(), $escritorio)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_SO_USUARIO_ATIVO);
        }
    }

    /** Mesma conta: identidade, ou id igual quando os dois têm id (proxy x entidade carregada). */
    private function mesmoEscritorio(?Tenant $a, Tenant $b): bool
    {
        return $a === $b || ($a !== null && $a->getId() !== null && $a->getId() === $b->getId());
    }
}
