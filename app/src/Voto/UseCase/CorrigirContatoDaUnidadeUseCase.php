<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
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
 * campos, então ele não muda). O link também não muda. Valida com as regras do {@see LeitorDaListaDeUnidades}.
 * E-mail trocado: a unidade volta a "ainda não recebeu" o link (nada sai sozinho; a tela oferece o "Reenviar"). Se a unidade já tem participação em alguma pauta (voto dela ou da mesa), responsável e
 * CPF não mudam mais, só e-mail e telefone; a recusa só confirma o que a relação de votantes já mostra a quem edita.
 * Corrigir também apaga a marca "Corrigir" (CPF ou e-mail inválido da importação): campo válido ou deixado vazio resolve;
 * valor inválido segue recusado. Toda correção que muda algo grava a trilha com os NOMES dos campos, nunca os valores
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
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @param array{responsavel: string, email: string, telefone: string, cpf: string} $campos
     *
     * @return bool true = o e-mail mudou e a unidade pode receber o link no endereço novo (a tela lembra do "Reenviar")
     *
     * @throws AssembleiaNaoEncontradaException      assembleia ou unidade fora do escritório
     * @throws OperacaoInvalidaNaAssembleiaException votação ainda não aberta, já acabada, unidade que já votou ou dado inválido
     */
    public function executar(Tenant $tenant, int $assembleiaId, int $unidadeId, array $campos, User $ator): bool
    {
        return $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $unidadeId, $campos, $ator): bool {
            $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
                ?? throw new AssembleiaNaoEncontradaException();
            if ($assembleia->podeAlterarUnidades()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.gestor.unidades.corrigir.antes_da_abertura'));
            }
            if ($assembleia->acabou()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.gestor.unidades.corrigir.encerrada'));
            }

            $this->unidades->buscarDaAssembleia($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();

            return $this->transacao->executar(fn (): bool => $this->corrigirComAUnidadeTravada($tenant, $assembleia, $unidadeId, $campos, $ator));
        });
    }

    /**
     * @param array{responsavel: string, email: string, telefone: string, cpf: string} $campos
     */
    private function corrigirComAUnidadeTravada(Tenant $tenant, Assembleia $assembleia, int $unidadeId, array $campos, User $ator): bool
    {
        // Trava a linha da unidade e a recarrega: o voto (que trava pauta e depois esta linha) espera ou já está gravado.
        $unidade = $this->unidades->buscarDaAssembleiaTravada($unidadeId, $assembleia) ?? throw new AssembleiaNaoEncontradaException();
        // Os campos travados vêm do próprio cadastro (nunca do pedido); o peso por unidade dispensa reler a fração.
        $linha = $this->leitor->lerUmaLinha([
            $unidade->getIdentificacao(), $unidade->getBloco(), '', '',
            $campos['responsavel'], $campos['email'], $campos['telefone'], '', $campos['cpf'],
        ], PesoDoVoto::Unidade);

        $novos = ['responsavel' => $linha->responsavel, 'email' => $linha->email, 'telefone' => $linha->telefone, 'cpf' => $linha->cpf];
        $atuais = ['responsavel' => $unidade->getResponsavel(), 'email' => $unidade->getEmail(), 'telefone' => $unidade->getTelefone(), 'cpf' => $unidade->getCpf()];
        $valoresMudaram = array_values(array_filter(self::CAMPOS, static fn (string $c): bool => $novos[$c] !== $atuais[$c]));
        // A marca "Corrigir" sai com este envio: o valor mandado passou na validação (válido ou vazio). Conta como correção
        // do campo mesmo que a coluna continue nula (campo deixado vazio).
        $marcados = array_keys($unidade->getMarcaCorrigir());
        $mudaram = array_values(array_filter(self::CAMPOS, static fn (string $c): bool => \in_array($c, $valoresMudaram, true) || \in_array($c, $marcados, true)));
        if ([] === $mudaram) {
            return false;
        }
        // Só a troca de valor trava depois do voto: limpar a marca de um CPF deixado vazio não muda o cadastro.
        if ([] !== array_intersect($valoresMudaram, ['responsavel', 'cpf']) && $this->participacoes->unidadeJaParticipou($unidade)) {
            // Com o CPF marcado "Corrigir", a mensagem diz que deixá-lo vazio resolve (a trava só vale para trocar o valor).
            $chave = isset($unidade->getMarcaCorrigir()['cpf']) ? 'ja_votou_com_marca' : 'ja_votou';

            throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.gestor.unidades.corrigir.' . $chave));
        }

        $unidade->corrigirContato($linha);
        $this->auditoria->corrigiu($tenant, $ator, $assembleia, $unidade, $mudaram);
        $trocouEmail = \in_array('email', $valoresMudaram, true);
        if ($trocouEmail) {
            $this->historico->registrar($unidade, HistoricoDoEnvioDeLinks::MODO_EMAIL_TROCADO, HistoricoDoEnvioDeLinks::EMAIL_TROCADO, $ator);
        }
        $this->unidades->salvar($unidade, flush: true);

        return $trocouEmail && $unidade->isApta() && '' !== (string) $unidade->getEmail();
    }
}
