<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Support;

use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\PoseDoRosto;
use App\Ponto\Facial\ResultadoFacial;

/**
 * O dublê do {@see MotorFacial} dos testes (M19.1): devolve o resultado combinado e anota o lado e a quantidade de quadros
 * de cada chamada. Nenhum pedido sai. Só a consulta de pose guarda o quadro (falso), para conferir o que chegou.
 */
final class MotorFacialDeTeste implements MotorFacial
{
    /** @var list<array{lado: string, quadros: int}> */
    public array $chamadas = [];

    /** @var list<array{lado: string, quadro: string}> as consultas de pose, à parte das análises */
    public array $poses = [];

    /** O que a próxima consulta de pose devolve. */
    public string $pose = 'frente';

    /** @var array<string, float>|null a posição do rosto que vai junto com a pose */
    public ?array $rosto = null;

    /** Chamado dentro da consulta de pose, para o teste olhar o estado do pedido naquele momento. */
    public ?\Closure $duranteAPose = null;

    public function __construct(
        private ResultadoFacial $resultado,
        private readonly bool $configurado = true,
    ) {
    }

    /** O motor que aprova com um vetor qualquer de 128 números. */
    public static function aprovando(): self
    {
        return new self(ResultadoFacial::aprovado(array_map(static fn (int $i): float => cos($i) / 4, range(0, 127))));
    }

    public function devolver(ResultadoFacial $resultado): void
    {
        $this->resultado = $resultado;
    }

    public function configurado(): bool
    {
        return $this->configurado;
    }

    public function analisar(string $lado, array $quadrosJpeg): ResultadoFacial
    {
        $this->chamadas[] = ['lado' => $lado, 'quadros' => \count($quadrosJpeg)];

        return $this->resultado;
    }

    public function pose(string $lado, string $quadroJpeg): PoseDoRosto
    {
        $this->poses[] = ['lado' => $lado, 'quadro' => $quadroJpeg];
        if ($this->duranteAPose !== null) {
            ($this->duranteAPose)();
        }

        return new PoseDoRosto($this->pose, $this->rosto);
    }
}
