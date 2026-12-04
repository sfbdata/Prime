<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Profile\DTO\ContratoPelaFichaInput;
use App\Profile\Entity\VinculoNoEscritorio;
use App\Profile\Repository\VinculoNoEscritorioRepository;
use App\Tenant\Service\HistoricoDaFicha;

/**
 * Data de admissão, tipo de vínculo, início do contrato e CNPJ pela ficha do colaborador (decisão do dono, 04/12/2026:
 * no Meu Perfil ficam só para leitura; quem altera é o RH e os administradores). Quem pode editar a ficha é conferido
 * antes, no controller. Só grava o que foi enviado e só registra no histórico do escritório o que mudou (nome do campo,
 * nunca o valor). Trocar o tipo não apaga o que era do tipo anterior. Só persiste: o `flush` é de quem chama.
 */
final class AlterarContratoPelaFichaUseCase
{
    public function __construct(
        private readonly VinculoNoEscritorioRepository $vinculos,
        private readonly HistoricoDaFicha $historico,
    ) {
    }

    public function executar(User $ator, UserTenant $userTenant, ContratoPelaFichaInput $input): void
    {
        $campos = [];

        if ($input->enviouAdmissao
            && self::texto($userTenant->getDataAdmissao()) !== self::texto($input->dataAdmissao)) {
            $userTenant->setDataAdmissao($input->dataAdmissao);
            $campos[] = 'dataAdmissao';
        }

        if ($input->tipoVinculo !== null || $input->enviouContratoInicio || $input->enviouCnpj) {
            $campos = [...$campos, ...$this->gravarVinculo($userTenant, $input)];
        }

        if ($campos !== []) {
            $this->historico->registrar(HistoricoDaFicha::DADOS_PESSOAIS, $ator, $userTenant->getUser(), $userTenant->getTenant(), $campos);
        }
    }

    /** @return list<string> os campos que mudaram */
    private function gravarVinculo(UserTenant $userTenant, ContratoPelaFichaInput $input): array
    {
        $tenant  = $userTenant->getTenant();
        $usuario = $userTenant->getUser();
        $vinculo = $this->vinculos->doUsuarioNoEscritorio($tenant, $usuario) ?? new VinculoNoEscritorio($tenant, $usuario);
        $campos  = [];

        if ($input->tipoVinculo !== null && $input->tipoVinculo !== $vinculo->getTipo()) {
            $vinculo->definirTipo($input->tipoVinculo);
            $campos[] = 'tipoVinculo';
        }
        if ($input->enviouContratoInicio
            && self::texto($vinculo->getContratoInicio()) !== self::texto($input->contratoInicio)) {
            $vinculo->definirContratoInicio($input->contratoInicio);
            $campos[] = 'contratoInicio';
        }
        if ($input->enviouCnpj) {
            $antes = $vinculo->getCnpj();
            $vinculo->definirCnpj($input->cnpj);
            if ($vinculo->getCnpj() !== $antes) {
                $campos[] = 'cnpj';
            }
        }

        if ($campos !== []) {
            $this->vinculos->salvar($vinculo);
        }

        return $campos;
    }

    private static function texto(?\DateTimeInterface $data): string
    {
        return $data?->format('Y-m-d') ?? '';
    }
}
