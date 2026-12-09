<?php

declare(strict_types=1);

namespace App\Ponto\Model;

use App\Ponto\Enum\ResultadoDaConferenciaDeLocal;

/**
 * A batida como a folha a conta depois de ajustada (E10, plano-e10-ponto §6): a cabeça de uma linhagem de
 * `ponto_ajuste`, com o tipo e a data/hora que o último ajuste deu. A raiz é o registro original (alvo 'b{id}') ou a
 * inclusão feita pelo gestor (alvo 'a{id}', sem registro: `getId()` nulo).
 *
 * Da original ficam o home office e o trabalho externo (o lugar do trabalho, E12), a marca da rede do escritório (spec
 * ponto-sem-gps-rede-do-escritorio E3) e a conferência do local dela (§5.4), o reconhecimento facial (M19.1: o
 * ajuste muda a hora ou o tipo, não quem bateu) e a observação, se quem monta quiser preservá-la; a ajustada nunca é "sem internet" nem "feita pelo colaborador": quem deu a forma atual foi o gestor.
 * A inclusão do gestor não tem original: nem home office, nem trabalho externo, nem rede do escritório, nem facial.
 */
final readonly class BatidaAjustada implements MarcacaoDoPonto
{
    public function __construct(
        private ?int $registroId,
        private ?int $inclusaoId,
        private int $cabecaId,
        private int $pessoaId,
        private string $tipo,
        private \DateTimeImmutable $dataHora,
        private AjusteDaMarcacao $ajuste,
        private bool $homeOffice = false,
        private ?string $observacao = null,
        private bool $trabalhoExterno = false,
        private ?bool $facialConferida = null,
        private bool $validadaPelaRede = false,
        private ?ResultadoDaConferenciaDeLocal $conferenciaDoLocal = null,
    ) {
        if (($registroId === null) === ($inclusaoId === null)) {
            throw new \LogicException('A batida ajustada tem uma raiz só: o registro original ou a inclusão.');
        }
    }

    public function getId(): ?int
    {
        return $this->registroId;
    }

    public function getDataHora(): \DateTimeImmutable
    {
        return $this->dataHora;
    }

    public function getTipo(): string
    {
        return $this->tipo;
    }

    public function getObservacao(): ?string
    {
        return $this->observacao;
    }

    public function isHomeOffice(): bool
    {
        return $this->homeOffice;
    }

    public function isEnviadaSemInternet(): bool
    {
        return false;
    }

    public function isTrabalhoExterno(): bool
    {
        return $this->trabalhoExterno;
    }

    public function isValidadaPelaRede(): bool
    {
        return $this->validadaPelaRede;
    }

    public function resultadoDaConferenciaDoLocal(): ?ResultadoDaConferenciaDeLocal
    {
        return $this->conferenciaDoLocal;
    }

    public function getFacialConferida(): ?bool
    {
        return $this->facialConferida;
    }

    public function feitaPeloColaborador(): bool
    {
        return false;
    }

    public function pessoaId(): int
    {
        return $this->pessoaId;
    }

    public function alvo(): string
    {
        return $this->registroId !== null ? 'b' . $this->registroId : 'a' . $this->inclusaoId;
    }

    public function cabeca(): int
    {
        return $this->cabecaId;
    }

    public function ajuste(): AjusteDaMarcacao
    {
        return $this->ajuste;
    }
}
