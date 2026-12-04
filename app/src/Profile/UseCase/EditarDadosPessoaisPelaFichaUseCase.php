<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\DTO\DadosPessoaisInput;
use App\Profile\Entity\UserProfile;
use App\Tenant\Service\HistoricoDaFicha;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Dados pessoais pela ficha do colaborador: grava como o Meu Perfil e, na mesma transação, registra no histórico do
 * escritório quem alterou, de quem e quais campos. Quem pode editar é conferido antes, no controller.
 */
final class EditarDadosPessoaisPelaFichaUseCase
{
    public function __construct(
        private readonly AtualizarDadosPessoaisUseCase $atualizar,
        private readonly HistoricoDaFicha $historico,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function executar(User $ator, Tenant $tenant, UserProfile $perfil, DadosPessoaisInput $input): void
    {
        $this->em->wrapInTransaction(function () use ($ator, $tenant, $perfil, $input): void {
            $antes = self::valores($perfil);
            $this->atualizar->executar($perfil, $input);
            $campos = array_keys(array_diff_assoc(self::valores($perfil), $antes));
            if ($campos !== []) {
                $this->historico->registrar(HistoricoDaFicha::DADOS_PESSOAIS, $ator, $perfil->getUser(), $tenant, $campos);
            }
        });
    }

    /**
     * Os campos que a ficha edita. A pontuação do CPF não conta: a tela a põe ao exibir e devolve ao salvar.
     *
     * @return array<string, string>
     */
    private static function valores(UserProfile $perfil): array
    {
        return [
            'nomeCompleto'   => (string) $perfil->getNomeCompleto(),
            'cpf'            => str_replace(['.', '-', ' '], '', (string) $perfil->getCpf()),
            'dataNascimento' => (string) $perfil->getDataNascimento()?->format('Y-m-d'),
            'ctps'           => (string) $perfil->getCtps(),
            'serie'          => (string) $perfil->getSerie(),
        ];
    }
}
