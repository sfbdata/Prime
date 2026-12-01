<?php

declare(strict_types=1);

namespace App\Indicacao\UseCase;

use App\Entity\Auth\User;
use App\Indicacao\DTO\ConviteDeAmigoOutput;
use App\Indicacao\DTO\ConvitesDeAmigosOutput;
use App\Indicacao\Entity\Indicacao;
use App\Indicacao\Repository\IndicacaoRepository;
use Psr\Clock\ClockInterface;

/**
 * A lista "Convites enviados" da tela Convidar Amigos (desenho 19 VS 30.11.26): os convites por e-mail de quem está
 * logado que não foram limpos, com ou sem escritório (o dado é da pessoa, sem tenant, como a janela "Indicar o BlueJus").
 */
final class ObterConvitesDeAmigosUseCase
{
    public function __construct(
        private readonly IndicacaoRepository $indicacoes,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(User $user): ConvitesDeAmigosOutput
    {
        $agora = $this->relogio->now();
        $convites = array_map(
            static function (array $l) use ($agora): ConviteDeAmigoOutput {
                $enviadoEm = new \DateTimeImmutable($l['enviado_em']);
                $expiraEm = $enviadoEm->modify('+' . Indicacao::VALIDADE_EM_DIAS . ' days');

                return new ConviteDeAmigoOutput(
                    id: $l['id'],
                    email: $l['email'],
                    nome: $l['nome'] !== null && trim($l['nome']) !== '' ? $l['nome'] : null,
                    situacao: ConviteDeAmigoOutput::situacao($l['cancelada'], $l['aceito'], $expiraEm, $agora),
                    enviadoEm: $enviadoEm,
                    expiraEm: $expiraEm,
                    reenvios: $l['reenvios'],
                );
            },
            $this->indicacoes->convitesPorEmailDoUsuario((int) $user->getId()),
        );

        return new ConvitesDeAmigosOutput($convites);
    }
}
