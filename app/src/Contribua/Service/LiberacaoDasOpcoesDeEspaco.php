<?php

declare(strict_types=1);

namespace App\Contribua\Service;

use App\Contribua\DTO\Solicitante;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Repository\PlanoRepository;

/**
 * Quando as opções de compra de espaço extra aparecem para o escritório (desenho Contribua 14 e 15/11; regras da versão
 * 136, `bj-plano.js`): liberação do Master (pedido aprovado, à mão ou pela liberação automática) OU uso em 97% ou mais.
 * Qualquer liberação vale pelas horas de exibição da configuração (padrão 24 h), contadas de quando foi gravada. Vencido
 * o prazo, ou concluída a compra (`Fechada`), as opções voltam a ficar recolhidas e o escritório solicita de novo. A
 * marca `auto` dos 97% é gravada uma vez só: depois de qualquer registro, os 97% não liberam mais sozinhos.
 *
 * Também é a trava D2: o servidor recusa o pedido de plano e o checkout sem liberação, menos para o Master e para quem já
 * paga um plano. Desde a versão 136 o plano pago só VÊ os pacotes com liberação, mas a trava do servidor continua
 * deixando-o comprar (de propósito: o checkout é feito em mais de uma etapa e não pode cair no meio por vencer o prazo).
 */
final class LiberacaoDasOpcoesDeEspaco
{
    public const LIMIAR_EM_PERCENTUAL = 97;

    public const NAO_LIBERADAS = 'As opções de compra de espaço ainda não foram liberadas para o seu escritório. Use "Solicitar mais espaço".';

    public function __construct(
        private readonly SituacaoDoEspaco $situacao,
        private readonly PlanoRepository $planos,
    ) {
    }

    /** O uso chegou a 97% do limite? Pelos bytes exatos (sem o arredondamento do percentual). Sem limite, nunca. */
    public static function usoNoLimiar(int $bytesUsados, ?int $bytesLimite): bool
    {
        return $bytesLimite !== null && $bytesLimite > 0 && $bytesUsados * 100 >= self::LIMIAR_EM_PERCENTUAL * $bytesLimite;
    }

    /**
     * Quem libera agora: o Master, o uso em 97% (`Auto`) ou ninguém. Sem registro e com o uso em 97% ou mais, vale `Auto`
     * (a primeira tela grava a marca, `RegistrarLiberacaoAutomaticaUseCase`).
     */
    public static function origem(?EspacoDoEscritorio $espaco, int $bytesUsados, ?int $bytesLimite, \DateTimeImmutable $agora, int $horasDeExibicao): ?OrigemDaLiberacao
    {
        $por = $espaco?->getOpcoesLiberadasPor();
        if ($por === null) {
            return self::usoNoLimiar($bytesUsados, $bytesLimite) ? OrigemDaLiberacao::Auto : null;
        }
        $ate = self::visiveisAte($espaco, $horasDeExibicao);

        return $ate !== null && $agora < $ate ? $por : null;
    }

    /** Até quando as opções gravadas ficam visíveis. Nulo sem liberação gravada (ou com a compra concluída). */
    public static function visiveisAte(?EspacoDoEscritorio $espaco, int $horasDeExibicao): ?\DateTimeImmutable
    {
        $por = $espaco?->getOpcoesLiberadasPor();
        $em = $espaco?->getOpcoesLiberadasEm();
        if ($em === null || ($por !== OrigemDaLiberacao::Master && $por !== OrigemDaLiberacao::Auto)) {
            return null;
        }

        return $em->modify(sprintf('+%d hours', $horasDeExibicao));
    }

    /** Trava D2 de "Quero +N GB" e do checkout. */
    public function exigirParaComprar(Solicitante $quem): void
    {
        if ($quem->ehMaster) {
            return;
        }
        $retrato = $this->situacao->doEscritorio($quem->tenantId());
        if ($retrato->opcoesLiberadas || $retrato->planoCodigo !== $this->planos->free()->getCodigo()) {
            return;
        }

        throw new \DomainException(self::NAO_LIBERADAS);
    }
}
