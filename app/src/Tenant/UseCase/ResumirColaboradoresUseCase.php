<?php

declare(strict_types=1);

namespace App\Tenant\UseCase;

use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Ponto\Repository\HomeOfficeConfigRepository;
use App\Tenant\DTO\ColaboradorDesligadoOutput;
use App\Tenant\DTO\ResumoDosColaboradoresOutput;
use App\Tenant\Repository\SaidaDaEquipeRepository;
use Psr\Clock\ClockInterface;

/**
 * Contadores e desligados da tela Colaboradores (desenho 20 VS 30.11.26, pedido M8.1), a partir dos vínculos ativos
 * que a lista já carregou. Só leitura: home office ligado e vigente hoje, quem não registra ponto e quem saiu da
 * equipe (saida_da_equipe) sem ter voltado.
 */
final class ResumirColaboradoresUseCase
{
    public function __construct(
        private readonly HomeOfficeConfigRepository $homeOffice,
        private readonly SaidaDaEquipeRepository $saidas,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @param list<UserTenant> $ativos */
    public function executar(Tenant $tenant, array $ativos): ResumoDosColaboradoresOutput
    {
        $idsAtivos = array_map(static fn (UserTenant $v): int => (int) $v->getUser()->getId(), $ativos);
        $emHomeOffice = array_intersect($this->homeOffice->usuariosComHomeOfficeVigente($tenant, $this->relogio->now()), $idsAtivos);
        $semPonto = array_filter($ativos, static fn (UserTenant $v): bool => !$v->isRegistraPonto());

        return new ResumoDosColaboradoresOutput(
            emHomeOffice: \count($emHomeOffice),
            semPonto: \count($semPonto),
            desligados: array_map(
                static fn (array $l): ColaboradorDesligadoOutput => new ColaboradorDesligadoOutput(
                    $l['user_id'],
                    $l['nome'],
                    $l['email'],
                    $l['codigo'],
                    $l['perfil_de_sistema'] ? TenantRole::NOME_EXIBIDO_PRIMARIO : $l['perfil'],
                    new \DateTimeImmutable($l['saiu_em']),
                    $l['motivo'],
                    $l['foto'] ?? null,
                ),
                $this->saidas->desligadosDoEscritorio((int) $tenant->getId()),
            ),
        );
    }
}
