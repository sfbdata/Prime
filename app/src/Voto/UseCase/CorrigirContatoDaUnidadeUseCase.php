<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TransacaoDoVoto;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Corrige o contato de uma unidade COM a votação aberta (pedido do dono em 15/12/2026, durante uma assembleia): só
 * responsável, e-mail, telefone e CPF, enquanto a assembleia não acabou. Antes da abertura vale o
 * {@see EditarUnidadeUseCase}, que edita tudo.
 *
 * Unidade, bloco, situação, fração e aptidão não são lidos do pedido: ficam como estão (o hash da lista só leva esses
 * campos, então ele não muda). O link e a hora do último envio também não mudam. Valida com as regras do
 * {@see LeitorDaListaDeUnidades}. Se a unidade já tem participação em alguma pauta (voto dela ou da mesa), responsável e
 * CPF não mudam mais, só e-mail e telefone; a recusa só confirma o que a relação de votantes já mostra a quem edita.
 * Toda correção que muda algo grava a trilha com os NOMES dos campos, nunca os valores
 * ({@see RegistrarAuditoriaDaCorrecaoDaUnidadeUseCase}).
 */
final class CorrigirContatoDaUnidadeUseCase
{
    public const CAMPOS = ['responsavel', 'email', 'telefone', 'cpf'];

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly ParticipacaoNaPautaRepository $participacoes,
        private readonly LeitorDaListaDeUnidades $leitor,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly RegistrarAuditoriaDaCorrecaoDaUnidadeUseCase $auditoria,
        private readonly TransacaoDoVoto $transacao,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @param array{responsavel: string, email: string, telefone: string, cpf: string} $campos
     *
     * @throws AssembleiaNaoEncontradaException      assembleia ou unidade fora do escritório
     * @throws OperacaoInvalidaNaAssembleiaException votação ainda não aberta, já acabada, unidade que já votou ou dado inválido
     */
    public function executar(Tenant $tenant, int $assembleiaId, int $unidadeId, array $campos, User $ator): void
    {
        $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $unidadeId, $campos, $ator): void {
            $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
                ?? throw new AssembleiaNaoEncontradaException();
            if ($assembleia->podeAlterarUnidades()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.gestor.unidades.corrigir.antes_da_abertura'));
            }
            if ($assembleia->acabou()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.gestor.unidades.corrigir.encerrada'));
            }

            $this->unidades->buscarDaAssembleia($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
            $this->transacao->executar(function () use ($assembleia, $unidadeId, $campos, $tenant, $ator): void {
                // Trava a linha da unidade e a recarrega: o voto (que trava pauta e depois esta linha) espera ou já está gravado.
                $unidade = $this->unidades->buscarDaAssembleiaTravada($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
                // Os campos travados vêm do próprio cadastro (nunca do pedido); o peso por unidade dispensa reler a fração.
                $linha = $this->leitor->lerUmaLinha([
                    $unidade->getIdentificacao(), $unidade->getBloco(), '', '',
                    $campos['responsavel'], $campos['email'], $campos['telefone'], '', $campos['cpf'],
                ], PesoDoVoto::Unidade);

                $novos = ['responsavel' => $linha->responsavel, 'email' => $linha->email, 'telefone' => $linha->telefone, 'cpf' => $linha->cpf];
                $atuais = ['responsavel' => $unidade->getResponsavel(), 'email' => $unidade->getEmail(), 'telefone' => $unidade->getTelefone(), 'cpf' => $unidade->getCpf()];
                $mudaram = array_values(array_filter(self::CAMPOS, static fn (string $c): bool => $novos[$c] !== $atuais[$c]));
                if ([] === $mudaram) {
                    return;
                }
                if ([] !== array_intersect($mudaram, ['responsavel', 'cpf']) && $this->participacoes->unidadeJaParticipou($unidade)) {
                    throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.gestor.unidades.corrigir.ja_votou'));
                }

                $unidade->corrigirContato($linha);
                $this->auditoria->corrigiu($tenant, $ator, $assembleia, $unidade, $mudaram);
                $this->unidades->salvar($unidade, flush: true);
            });
        });
    }
}
