<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Repository\JornadaColaboradorRepository;

/**
 * Quando a assinatura da folha pede selfie e localização (spec ponto-folha-code128-e-selfie, M16.1, §3; desenho de 01/12,
 * `assForte`, L465):
 *
 *     exige = Global liberado E (pessoa !== null ? pessoa : escritório)
 *
 * - Global: a camada Master da chave {@see FuncoesDoPonto::ASSINATURA_COM_SELFIE} (`recurso_estado`, nasce ligada).
 * - Pessoa: `jornada_colaborador.assinatura_com_selfie` da versão da jornada que vale na data (nula, ou sem jornada
 *   pessoal, segue o escritório). A escolha da pessoa vale mais que a do escritório.
 * - Escritório: a camada Escritório da mesma chave (`ponto_config_escritorio`, nasce DESLIGADA).
 *
 * A janela "Assinar folha", o caso de uso e a tela de Jornada perguntam aqui: a regra mora num lugar só.
 */
final class AssinaturaComSelfie
{
    public function __construct(
        private readonly FuncoesDoPonto $funcoes,
        private readonly JornadaColaboradorRepository $jornadas,
    ) {
    }

    /** A assinatura da folha desta pessoa, neste escritório, na data, pede selfie e localização? */
    public function exige(User $pessoa, Tenant $escritorio, \DateTimeInterface $data): bool
    {
        if (!$this->liberadaPeloMaster()) {
            return false;
        }

        return $this->escolhaDaPessoa($pessoa, $escritorio, $data) ?? $this->padraoDoEscritorio($escritorio);
    }

    /** A camada Global (Master), para todos os escritórios. */
    public function liberadaPeloMaster(): bool
    {
        return $this->funcoes->liberadaPeloMaster(FuncoesDoPonto::ASSINATURA_COM_SELFIE);
    }

    /** A camada Escritório, o padrão de quem não tem escolha própria: "Segue o escritório (ligada|desligada)". */
    public function padraoDoEscritorio(Tenant $escritorio): bool
    {
        return $this->funcoes->ligadaNoEscritorio(FuncoesDoPonto::ASSINATURA_COM_SELFIE, $escritorio);
    }

    /**
     * A chave da aba Jornada Personalizada (§5, desenho 20): null sem a liberação do Master (a chave não aparece); senão,
     * a escolha da versão que vale hoje ou, sem escolha (ou sem versão), o padrão do escritório.
     */
    public function naAbaDaJornada(?JornadaColaborador $vigenteHoje, Tenant $escritorio): ?bool
    {
        if (!$this->liberadaPeloMaster()) {
            return null;
        }

        return $vigenteHoje?->getAssinaturaComSelfie() ?? $this->padraoDoEscritorio($escritorio);
    }

    /** A escolha da versão da jornada que vale na data: sim, não ou null (segue o escritório, ou sem jornada pessoal). */
    private function escolhaDaPessoa(User $pessoa, Tenant $escritorio, \DateTimeInterface $data): ?bool
    {
        return $this->jornadas->historicoDe($pessoa, $escritorio)?->vigenteEm($data)?->getAssinaturaComSelfie();
    }
}
