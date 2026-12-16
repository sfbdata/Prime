<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\EstadoDoEnvioDoLink;
use App\Voto\Enum\MotivoDaFalhaDoEnvio;

/** A situação do e-mail com o link de uma unidade, para a lista "Unidades e links". Sem nome, e-mail nem link. */
final readonly class SituacaoDoEnvioDoLink
{
    public function __construct(
        public EstadoDoEnvioDoLink $estado,
        /** Hora da falha (o envio aceito já tem a hora na própria unidade). */
        public ?\DateTimeImmutable $falhouEm = null,
        /** Em `Falhou` e `TentandoDeNovo`: o motivo. Em `Enviado` e `Reenviado`: o motivo de um reenvio posterior que falhou. */
        public ?MotivoDaFalhaDoEnvio $motivo = null,
    ) {
    }

    /** Falha que um novo envio pode resolver. Endereço inválido não: primeiro é preciso corrigir o e-mail. */
    public function valeTentarDeNovo(): bool
    {
        return EstadoDoEnvioDoLink::Falhou === $this->estado && MotivoDaFalhaDoEnvio::EnderecoInvalido !== $this->motivo;
    }
}
