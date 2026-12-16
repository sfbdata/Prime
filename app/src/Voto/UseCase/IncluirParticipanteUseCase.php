<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\IncluirParticipanteInput;
use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\InclusaoSoDaAdministracaoException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\Service\TransacaoDoVoto;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A Administração inclui UM participante com a assembleia iniciada (spec voto-incluir-participante-1612): motivo
 * obrigatório, vale só nas pautas ainda não encerradas (aguardando, aberta ou suspensa) e abre uma versão nova da lista.
 *
 * Ordem, dentro da transação:
 *  1. trava todas as pautas em id crescente (a ordem da exclusão do histórico) e relê a assembleia: voto, encerramento e
 *     arquivamento em curso terminam antes;
 *  2. encerra as de prazo vencido, para a unidade não contar nelas;
 *  3. confere as regras com o estado travado;
 *  4. prende as pautas encerradas à versão atual e grava a unidade na seguinte, com link próprio.
 *
 * Votos, contadores, links e a lista da abertura (com o hash dela) não são tocados.
 */
final class IncluirParticipanteUseCase
{
    private const MOTIVO_MINIMO = 5;
    private const MOTIVO_MAXIMO = 500;
    private const MENSAGENS = 'voto.assembleia.gestor.unidades.incluir.';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly AcessoAAssembleia $acesso,
        private readonly LeitorDaListaDeUnidades $leitor,
        private readonly TokenDaUnidade $tokens,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly TransacaoDoVoto $transacao,
        private readonly RegistrarAuditoriaDaInclusaoDeParticipanteUseCase $auditoria,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @return int o id da unidade incluída
     *
     * @throws AssembleiaNaoEncontradaException      assembleia de outro escritório (404)
     * @throws InclusaoSoDaAdministracaoException    quem pede não é a Administração (403)
     * @throws OperacaoInvalidaNaAssembleiaException recusa de regra; a mensagem vai para a tela
     */
    public function executar(Tenant $tenant, int $assembleiaId, IncluirParticipanteInput $input, User $ator, string $porNome): int
    {
        $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant) ?? throw new AssembleiaNaoEncontradaException();
        if (!$this->acesso->ehAdministracao($ator, $tenant)) {
            throw new InclusaoSoDaAdministracaoException();
        }
        $motivo = $this->motivoValido($input->motivo);
        try {
            return $this->serializacao->executar($tenant, $assembleiaId, fn (): int => $this->transacao->executar(
                fn (): int => $this->incluirNaTransacao($tenant, $assembleiaId, $input, $motivo, $ator, $porNome),
            ));
        } catch (UniqueConstraintViolationException) {
            // Corrida que escapou das travas: o índice único decide, e a transação inteira voltou.
            throw $this->recusa('simultanea');
        }
    }

    private function incluirNaTransacao(Tenant $tenant, int $assembleiaId, IncluirParticipanteInput $input, string $motivo, User $ator, string $porNome): int
    {
        $assembleia = $this->carregarComPautasTravadas($tenant, $assembleiaId);
        $agora = $this->relogio->now();
        foreach ($assembleia->getPautas() as $pauta) {
            $pauta->encerrarSePrazoVenceu($agora);
        }
        $this->exigirInclusaoPossivel($assembleia, $agora);
        $linha = $this->leitor->lerUmaLinha($input->colunas(), $assembleia->getPeso());
        $this->exigirParticipanteValido($assembleia, $linha);

        $versaoAtual = $this->unidades->versaoAtualDaLista($assembleia);
        $unidade = $this->novaUnidade($assembleia, $linha);
        $assembleia->registrarInclusao($unidade, $versaoAtual, $motivo, $porNome, $agora);
        $this->unidades->salvar($unidade);
        // Grava já: a trilha leva o id da unidade.
        $this->transacao->gravar();
        $this->auditoria->incluiu($tenant, $ator, $assembleia, $unidade);

        return (int) $unidade->getId();
    }

    /** As linhas das pautas travadas em id crescente (ordem fixa evita impasse) e a assembleia relida depois da espera. */
    private function carregarComPautasTravadas(Tenant $tenant, int $assembleiaId): Assembleia
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant) ?? throw new AssembleiaNaoEncontradaException();
        $ids = array_map(static fn (PautaDaAssembleia $pauta): int => (int) $pauta->getId(), $assembleia->getPautas()->toArray());
        sort($ids);
        foreach ($ids as $id) {
            $this->pautas->buscarTravadaDaAssembleia($id, $assembleia);
        }
        $this->assembleias->reler($assembleia);

        return $assembleia;
    }

    private function exigirInclusaoPossivel(Assembleia $assembleia, \DateTimeImmutable $agora): void
    {
        $assembleia->exigirHistoricoPresente();
        if ($assembleia->podeAlterarUnidades()) {
            throw $this->recusa('antes_da_abertura');
        }
        if (!$assembleia->aceitaInclusao($agora)) {
            throw $this->recusa('encerrada');
        }
    }

    private function exigirParticipanteValido(Assembleia $assembleia, LinhaDeUnidade $linha): void
    {
        if (!UnidadeDaAssembleia::situacaoPermiteVotar($linha->situacao)) {
            throw $this->recusa('so_apto');
        }
        foreach ($assembleia->getUnidades() as $existente) {
            if (LinhaDeUnidade::chaveDe($existente->getBloco(), $existente->getIdentificacao()) === $linha->chave()) {
                throw $this->recusa('repetida');
            }
        }
        // O portal só identifica por nome e CPF com CPF em todas as aptas: uma inclusão sem CPF tiraria isso dos demais.
        if (null === $linha->cpf && $this->unidades->portalPedeCpf($assembleia)) {
            throw $this->recusa('falta_cpf');
        }
    }

    private function novaUnidade(Assembleia $assembleia, LinhaDeUnidade $linha): UnidadeDaAssembleia
    {
        $semente = $this->tokens->novaSemente();

        return new UnidadeDaAssembleia(
            assembleia: $assembleia,
            identificacao: $linha->identificacao,
            semente: $semente,
            tokenHash: $this->tokens->hash($this->tokens->token($semente)),
            bloco: $linha->bloco,
            situacao: $linha->situacao,
            fracao: $linha->fracao,
            responsavel: $linha->responsavel,
            email: $linha->email,
            telefone: $linha->telefone,
            cpf: $linha->cpf,
        );
    }

    private function motivoValido(string $motivo): string
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < self::MOTIVO_MINIMO || mb_strlen($motivo) > self::MOTIVO_MAXIMO) {
            throw $this->recusa('motivo_invalido');
        }

        return $motivo;
    }

    private function recusa(string $chave): OperacaoInvalidaNaAssembleiaException
    {
        return new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans(self::MENSAGENS . $chave));
    }
}
