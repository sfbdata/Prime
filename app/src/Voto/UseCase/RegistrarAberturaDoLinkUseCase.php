<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Voto\Repository\PresencaDaUnidadeRepository;
use App\Voto\Service\EquipeNoLink;
use App\Voto\Service\UnidadeDoLink;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * "Abriu o link" (spec docs/specs/voto-presenca-1612.md, 6.1): a primeira vez que a cédula da unidade foi aberta com a
 * assembleia publicada e em andamento. Prova que o convite chegou, não que alguém leu (o antivírus do e-mail abre links
 * sozinho), por isso nunca vira presença nem vai para ata ou lista.
 *
 * Não abre transação nem trava nada e nunca impede a cédula de abrir: a falha vai para o log, sem o token.
 */
final class RegistrarAberturaDoLinkUseCase
{
    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly PresencaDaUnidadeRepository $presencas,
        private readonly EquipeNoLink $equipe,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executar(string $token, ?User $logado = null): void
    {
        $unidadeId = null;
        try {
            $unidade = $this->link->localizar($token);
            $agora = $this->relogio->now();
            if (null === $unidade || !$unidade->getAssembleia()->contaAberturaDoLinkEm($agora)
                || $this->equipe->estaConferindo($logado, $unidade->getTenant())) {
                return;
            }
            $unidadeId = $unidade->getId();
            $this->presencas->marcarAberturaDoLink($unidade, $agora);
        } catch (\Throwable $falha) {
            $this->logger->warning('Voto: a abertura do link não foi gravada.', ['unidade' => $unidadeId, 'erro' => $falha::class]);
        }
    }
}
