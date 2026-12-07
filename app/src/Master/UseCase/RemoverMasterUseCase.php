<?php

declare(strict_types=1);

namespace App\Master\UseCase;

use App\Entity\Auth\User;
use App\Master\DTO\MasterAlteradoOutput;
use App\Master\DTO\RemoverMasterInput;
use App\Master\Enum\ProdutoDoMaster;
use App\Master\Exception\OperacaoDeMasterRecusada;
use App\Master\Service\RegraDosMasters;
use App\Repository\UserRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;

/**
 * Remove um Master secundário: ele deixa de ser Master (spec docs/specs/perfis-1.2-masters.md, M3, M4, M6). Ou remove
 * o Master Med de alguém: ele deixa de administrar o Med (spec docs/specs/master-med-perfil-e-casca.md §4c, P5 e P8).
 *
 * Quem dispara: o Master primário, na lixeira da linha do Master secundário (ou do Master Med) em /master (aba
 * Permissões). O controller exige ROLE_SUPER_ADMIN; a regra de que só o PRIMÁRIO remove mora aqui, nos dois produtos.
 * Objetivo: BlueJus (o padrão, também quando o POST não traz produto), tirar de alguém os poderes do sistema; Med,
 * tirar só a administração do Med.
 * Pré-condições: BlueJus, o alvo existe, é Master e não é o Master primário. Med, o alvo existe e é Master Med (pode
 * ser o próprio Master primário: tirar o Med dele não mexe nos papéis do BlueJus, e ele continua administrando o Med
 * por ser Master).
 * Fluxo principal: carrega o alvo, aplica as recusas do produto, tira SÓ o papel do produto
 * (ProdutoDoMaster::papel(): ROLE_SUPER_ADMIN ou ROLE_MASTER_MED) e grava.
 * Fluxos alternativos: ator não é o primário; BlueJus, alvo inexistente, que não é Master ou que é o primário
 * (cadeado: trocar o primário é do comando app:master:definir); Med, alvo inexistente ou que não é Master Med. Todos
 * recusados com mensagem.
 * Pós-condições (M6): o alvo perde só o papel do produto; o vínculo dele com o escritório e os demais papéis ficam
 * como estão. O produto Med nunca tira ROLE_SUPER_ADMIN nem ROLE_MASTER_PRIMARIO.
 * Auditoria (M7, P8): User é Auditavel; o AuditLogSubscriber grava a troca de `roles` no flush, dentro do
 * EscopoDeAuditoriaDePlataforma: sem escritório, visível só na trilha do Master.
 */
final class RemoverMasterUseCase
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly RegraDosMasters $regraDosMasters,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
    ) {
    }

    public function executar(RemoverMasterInput $input): MasterAlteradoOutput
    {
        if (!$this->regraDosMasters->ehMasterPrimario($input->ator)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_SO_PRIMARIO);
        }

        $alvo = match ($input->produto) {
            ProdutoDoMaster::BlueJus => $this->carregarMasterSecundario($input->alvoId),
            ProdutoDoMaster::Med => $this->carregarMasterMed($input->alvoId),
        };

        // Só o papel do produto: no Med, ROLE_MASTER_MED e nada mais (nunca ROLE_SUPER_ADMIN).
        RegraDosMasters::tirarPapeis($alvo, $input->produto->papel());
        // Ato de plataforma: a troca de roles vai para o audit_log sem escritório (M7).
        $this->escopoDePlataforma->executar(fn () => $this->userRepository->salvar($alvo, flush: true));

        return MasterAlteradoOutput::fromEntity($alvo);
    }

    private function carregarMasterSecundario(int $alvoId): User
    {
        $alvo = $alvoId > 0 ? $this->userRepository->find($alvoId) : null;
        if ($alvo === null || !$this->regraDosMasters->ehMaster($alvo)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_NAO_E_MASTER);
        }

        if ($this->regraDosMasters->ehMasterPrimario($alvo)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_EXCLUIR_PRIMARIO);
        }

        return $alvo;
    }

    private function carregarMasterMed(int $alvoId): User
    {
        $alvo = $alvoId > 0 ? $this->userRepository->find($alvoId) : null;
        if ($alvo === null || !$this->regraDosMasters->ehMasterMed($alvo)) {
            throw new OperacaoDeMasterRecusada(OperacaoDeMasterRecusada::RECUSA_NAO_E_MASTER_MED);
        }

        return $alvo;
    }
}
