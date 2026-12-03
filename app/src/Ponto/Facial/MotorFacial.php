<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * O motor do reconhecimento facial do Ponto (M19.1, spec `docs/specs/facial-sem-fornecedor-m19-1.md`, seção 3): manda
 * os quadros ao serviço `facial` (rede interna `facial_net`) e devolve a prova de vida e o vetor do rosto.
 *
 * Implementações: {@see HttpMotorFacial} (com `PONTO_FACIAL_URL` e `PONTO_FACIAL_TOKEN`) e
 * {@see MotorFacialNaoConfigurado} (sem eles: a facial some da tela). Quem escolhe é a {@see EscolhaDoMotorFacial}.
 *
 * Nunca lança por falha do serviço: fora do ar, lento ou com resposta estranha, o resultado é
 * {@see ResultadoFacial::indisponivel()} e a batida segue pelo sistema (decisão P2). Os quadros nunca vão para disco
 * nem para log.
 */
interface MotorFacial
{
    /** O lado é sempre o da pessoa (ela vira o rosto para a esquerda dela); o front manda o quadro sem espelho. */
    public const LADO_ESQUERDA = 'esquerda';
    public const LADO_DIREITA = 'direita';
    public const LADOS = [self::LADO_ESQUERDA, self::LADO_DIREITA];

    /** O protocolo do serviço: de 6 a 12 quadros JPEG de até 60 KB cada. */
    public const QUADROS_MINIMOS = 6;
    public const QUADROS_MAXIMOS = 12;
    public const QUADRO_MAXIMO = 60 * 1024;

    /** A pose de um quadro só, na ordem do protocolo do `POST /pose` do serviço (`facial-ponto/facial/vida.py`). */
    public const POSES = ['frente', 'virado', 'oposto', 'transicao', 'sem_rosto', 'mais_de_um_rosto', 'rosto_pequeno'];

    /** Se o serviço está configurado (URL e token). Sem ele, a facial não aparece. */
    public function configurado(): bool;

    /**
     * A prova de vida contra o desafio sorteado pelo servidor e, se passar, o vetor do rosto.
     *
     * @param string       $lado         um dos {@see self::LADOS}, o do desafio guardado na sessão
     * @param list<string> $quadrosJpeg  os bytes de cada quadro JPEG (sem base64), na ordem da captura
     *
     * @throws \InvalidArgumentException só se o lado estiver fora de {@see self::LADOS} (erro de programação)
     */
    public function analisar(string $lado, array $quadrosJpeg): ResultadoFacial;

    /**
     * A pose do rosto num quadro, para a tela guiar a pessoa ao vivo. Só detecção: não prova vida nem identidade, e a
     * captura continua valendo só pelo {@see self::analisar()}.
     *
     * @param string $lado       um dos {@see self::LADOS}, o do desafio guardado na sessão
     * @param string $quadroJpeg os bytes do quadro JPEG (sem base64)
     *
     * @return string uma das {@see self::POSES}, {@see ResultadoFacial::MOTIVO_QUADROS_INVALIDOS} (o serviço não leu o
     *                quadro) ou {@see ResultadoFacial::MOTIVO_INDISPONIVEL}
     *
     * @throws \InvalidArgumentException só se o lado estiver fora de {@see self::LADOS} (erro de programação)
     */
    public function pose(string $lado, string $quadroJpeg): string;
}
