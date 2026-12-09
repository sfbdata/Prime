<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\DTO\CanalDoEleitor;
use App\Voto\DTO\MensagemNoCanal;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Repository\MensagemDaMesaRepository;
use App\Voto\Service\QualificacaoDoEleitor;
use App\Voto\Service\UnidadeDoLink;

/**
 * Monta o "Falar com a mesa" do morador pelo link `/votar/{token}/mesa`: as votações da unidade (não retiradas e do bloco
 * dela) e SÓ as mensagens da própria unidade, com a resposta da mesa. Token que não leva a nenhuma unidade: null (404).
 */
final class MontarCanalDoEleitorUseCase
{
    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly MensagemDaMesaRepository $mensagens,
    ) {
    }

    public function executar(string $token): ?CanalDoEleitor
    {
        $unidade = $this->link->localizar($token);
        if (null === $unidade) {
            return null;
        }
        $minhas = $this->mensagens->daUnidade($unidade);

        return new CanalDoEleitor(
            $unidade->getAssembleia()->getTitulo(),
            QualificacaoDoEleitor::nome($unidade),
            QualificacaoDoEleitor::rotulo($unidade),
            self::pautasDa($unidade),
            array_map(static fn (MensagemDaMesa $m): MensagemNoCanal => MensagemNoCanal::daMensagem($m), $minhas),
            max(0, MensagemDaMesa::MAXIMO_POR_UNIDADE - count($minhas)),
            MensagemDaMesa::MAXIMO_DO_TEXTO,
            MensagemDaMesa::MAXIMO_POR_UNIDADE,
            EstadoDaAssembleia::Publicada === $unidade->getAssembleia()->getEstado() && !$unidade->getAssembleia()->arquivada(),
        );
    }

    /** @return array<int, string> */
    public static function pautasDa(UnidadeDaAssembleia $unidade): array
    {
        $pautas = [];
        foreach ($unidade->getAssembleia()->getPautas() as $pauta) {
            if (!$pauta->retirada() && $pauta->aceitaBloco($unidade->getBloco())) {
                $pautas[(int) $pauta->getId()] = $pauta->getTitulo();
            }
        }

        return $pautas;
    }
}
