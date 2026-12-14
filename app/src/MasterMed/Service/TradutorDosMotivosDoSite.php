<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Traduz os códigos de `MedConta.motivosDoSite` para o texto que o Master lê (R6 do P5). Nunca devolve o código cru:
 * o que não é conhecido vira "outro motivo".
 */
final class TradutorDosMotivosDoSite
{
    public function __construct(
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @param list<mixed> $codigos
     *
     * @return list<string> um texto por código, sem repetição, na ordem recebida
     */
    public function traduzir(array $codigos, ?int $questionario): array
    {
        $textos = [];
        foreach ($codigos as $codigo) {
            $texto = $this->textoDe(\is_string($codigo) ? $codigo : '', $questionario);
            if (!\in_array($texto, $textos, true)) {
                $textos[] = $texto;
            }
        }

        return $textos;
    }

    private function textoDe(string $codigo, ?int $questionario): string
    {
        return match ($codigo) {
            'questionario_incompleto' => $questionario === null
                ? $this->tradutor->trans('master.med.motivo.questionario_incompleto')
                : $this->tradutor->trans('master.med.motivo.questionario_em', ['n' => $questionario]),
            'rqe_nao_conferido' => $this->tradutor->trans('master.med.motivo.rqe_nao_conferido'),
            'master' => $this->tradutor->trans('master.med.motivo.master'),
            'conta_suspensa' => $this->tradutor->trans('master.med.motivo.conta_suspensa'),
            'conta_excluida' => $this->tradutor->trans('master.med.motivo.conta_excluida'),
            // O Med segura o site enquanto o campo do CRM está vazio (CFM 2.336).
            'sem_registro_profissional' => $this->tradutor->trans('master.med.motivo.sem_registro_profissional'),
            default => $this->tradutor->trans('master.med.motivo.outro'),
        };
    }
}
