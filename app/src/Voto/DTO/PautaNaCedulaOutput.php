<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\TipoDaPauta;

/**
 * Uma pauta na cédula do morador (spec docs/specs/voto-assembleia-condominio.md, seção 1, Morador): o estado, quando a
 * unidade votou (nunca em quê), as opções só enquanto aberta e o resultado só depois de encerrada.
 */
final readonly class PautaNaCedulaOutput
{
    /**
     * @param list<OpcaoNaCedulaOutput> $opcoes            opções de voto pelo número e a abstenção por último; vazia fora de "aberta"
     * @param int|null                  $segundosAtePrazo  segundos até o prazo da pauta aberta; null sem prazo
     */
    public function __construct(
        public int $id,
        public string $titulo,
        public ?string $descricao,
        public EstadoDaPauta $estado,
        public ?\DateTimeImmutable $votouEm,
        public ?int $segundosAtePrazo,
        public array $opcoes,
        public ?ResultadoDaPauta $resultado,
        /** Quantos nomes a pauta elege: o eleitor escolhe até esse tanto. */
        public int $vagas = 1,
        /** Dígitos do número de cada opção (o número se mostra com zeros à esquerda). */
        public int $digitos = 1,
        public ?string $comprovante = null,
        public TipoDaPauta $tipo = TipoDaPauta::Deliberacao,
        /** A mesa suspendeu: a pauta segue aberta, mas não aceita voto até a retomada. */
        public bool $suspensa = false,
        /** A comissão cancelou: encerrada, cédulas lacradas, sem resultado. */
        public bool $cancelada = false,
        /** Voto aberto (configurado antes de publicar): a cédula avisa que o nome e o voto ficam visíveis. */
        public bool $votoAberto = false,
        /** @var list<string> grupos aptos da pauta; vazio = todos */
        public array $grupos = [],
        /** Unidades que já votaram nesta pauta (só a contagem, para a caixa "Acompanhar"). */
        public int $votaram = 0,
        /** Unidades aptas a votar nesta pauta (dos grupos dela). */
        public int $aptas = 0,
        /**
         * O comprovante que sai sozinho para o e-mail cadastrado: 'enviado', 'enviando' (voto recente, a fila ainda não
         * mandou) ou null (sem voto, sem e-mail, simulação, ou voto antigo que nunca saiu sozinho).
         */
        public ?string $envioDoComprovante = null,
    ) {
    }

    /** Percentual inteiro de 0 a 100 de quem já votou entre as aptas. */
    public function percentualDeParticipacao(): int
    {
        return $this->aptas <= 0 ? 0 : min(100, intdiv($this->votaram * 100, $this->aptas));
    }

    public function variasVagas(): bool
    {
        return $this->vagas > 1;
    }

    public function suspensa(): bool
    {
        return $this->suspensa;
    }

    public function cancelada(): bool
    {
        return $this->cancelada;
    }

    public function aguardando(): bool
    {
        return EstadoDaPauta::Aguardando === $this->estado;
    }

    public function aberta(): bool
    {
        return EstadoDaPauta::Aberta === $this->estado;
    }

    public function encerrada(): bool
    {
        return EstadoDaPauta::Encerrada === $this->estado;
    }
}
