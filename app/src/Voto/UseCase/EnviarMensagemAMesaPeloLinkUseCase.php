<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\MensagemDaMesaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\QualificacaoDoEleitor;
use App\Voto\Service\TextoDoCanalDaMesa;
use App\Voto\Service\TransacaoDoVoto;
use App\Voto\Service\UnidadeDoLink;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O morador escreve à mesa pelo link pessoal da unidade, sem conta (Canal com a mesa, desenho 18 de 09/12/26). Por
 * votação: a pauta é obrigatória, da MESMA assembleia da unidade, não retirada e do bloco dela (guarda de posse). Texto
 * de 1 a 1000 caracteres; no máximo 20 mensagens por unidade em cada assembleia (o link não tem login: o limite segura
 * abuso). O limite é atômico: a linha da unidade é travada antes da contagem, dentro da transação, e a da pauta antes dela.
 *
 * Só em assembleia publicada e não arquivada. Nome e unidade congelados na gravação. Token que não leva a nenhuma
 * unidade: {@see CedulaNaoEncontradaException}. Recusa de negócio: {@see OperacaoInvalidaNaAssembleiaException}.
 */
final class EnviarMensagemAMesaPeloLinkUseCase
{
    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly MensagemDaMesaRepository $mensagens,
        private readonly TransacaoDoVoto $transacao,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @throws CedulaNaoEncontradaException
     * @throws OperacaoInvalidaNaAssembleiaException texto vazio ou longo, votação inválida, assembleia fechada ou limite
     */
    public function executar(string $token, ?int $pautaId, string $texto): MensagemDaMesa
    {
        $unidade = $this->link->localizar($token) ?? throw new CedulaNaoEncontradaException();
        $texto = TextoDoCanalDaMesa::valido($texto, $this->tradutor);

        return $this->transacao->executar(function () use ($unidade, $pautaId, $texto): MensagemDaMesa {
            // Ordem única de bloqueio: pauta e depois a unidade, a mesma do voto ({@see RegistrarVotoUseCase}). Ao contrário,
            // o INSERT pediria a pauta pela chave estrangeira com a unidade já presa, e o voto no mesmo instante travaria.
            $pauta = null === $pautaId ? null : $this->pautas->buscarTravadaDaAssembleia($pautaId, $unidade->getAssembleia());
            // A trava serializa dois envios do mesmo morador: a contagem abaixo já enxerga o que o outro gravou.
            $unidade = $this->unidades->buscarDaAssembleiaTravada((int) $unidade->getId(), $unidade->getAssembleia()) ?? throw new CedulaNaoEncontradaException();
            $assembleia = $unidade->getAssembleia();
            if (EstadoDaAssembleia::Publicada !== $assembleia->getEstado() || $assembleia->arquivada()) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.fechado'));
            }
            if ($this->mensagens->contarDaUnidade($unidade) >= MensagemDaMesa::MAXIMO_POR_UNIDADE) {
                throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.limite', ['n' => MensagemDaMesa::MAXIMO_POR_UNIDADE]));
            }
            $mensagem = new MensagemDaMesa(
                $assembleia,
                $this->pautaDaUnidade($unidade, $pauta),
                $unidade,
                null,
                QualificacaoDoEleitor::nome($unidade),
                QualificacaoDoEleitor::rotulo($unidade),
                $texto,
                $this->relogio->now(),
            );
            $this->mensagens->salvar($mensagem);

            return $mensagem;
        });
    }

    /** A pauta pedida, já travada, se for visível à unidade. */
    private function pautaDaUnidade(UnidadeDaAssembleia $unidade, ?PautaDaAssembleia $pauta): PautaDaAssembleia
    {
        if (null === $pauta || $pauta->retirada() || !$pauta->aceitaBloco($unidade->getBloco())) {
            throw new OperacaoInvalidaNaAssembleiaException($this->tradutor->trans('voto.assembleia.canal.escolha_votacao'));
        }

        return $pauta;
    }
}
