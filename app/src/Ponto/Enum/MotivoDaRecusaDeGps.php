<?php

declare(strict_types=1);

namespace App\Ponto\Enum;

use App\Ponto\Service\PosicaoNaCerca;

/**
 * O motivo de uma batida recusada por GPS (spec `ponto-recusas-de-gps.md` §2), um por recusa de GPS que o
 * `POST /ponto/batida` já devolve. O valor é o que fica na coluna `motivo` de `ponto_batida_recusada`.
 */
enum MotivoDaRecusaDeGps: string
{
    /** 403, a cerca diz FORA, com uma sede válida (mesmo que longe). */
    case ForaDoRaio = 'fora_do_raio';

    /** 422, a cerca diz INCERTA (a precisão não basta para confirmar o raio). */
    case GpsImpreciso = 'gps_impreciso';

    /** 422, latitude ou longitude ausente. */
    case SemPosicao = 'sem_posicao';

    /** 422, coordenada que não é número ou está fora da faixa, ou precisão inválida. */
    case PosicaoInvalida = 'posicao_invalida';

    /**
     * 403, a cerca diz FORA porque o escritório não tem nenhuma sede válida (spec §10.2, S1). A resposta ao aparelho não
     * muda (S3): o mesmo 403 de hoje; só a linha gravada diz o motivo.
     */
    case SemSede = 'sem_sede';

    /** O motivo da recusa da cerca pela situação da posição: INCERTA é GPS impreciso; qualquer outra é fora do raio. */
    public static function daSituacaoDaCerca(string $situacao): self
    {
        return $situacao === PosicaoNaCerca::INCERTA ? self::GpsImpreciso : self::ForaDoRaio;
    }

    /**
     * O motivo da recusa pela posição inteira (spec §10.2, S1): FORA sem nenhuma sede válida é sem sede; o resto segue
     * {@see self::daSituacaoDaCerca()} (FORA com sede, mesmo longe, é fora do raio; INCERTA é GPS impreciso).
     */
    public static function daPosicaoNaCerca(PosicaoNaCerca $posicao): self
    {
        if ($posicao->situacao === PosicaoNaCerca::FORA && $posicao->sede === null) {
            return self::SemSede;
        }

        return self::daSituacaoDaCerca($posicao->situacao);
    }
}
