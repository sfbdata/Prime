<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Auth\DTO\IdentidadeDoGoogle;
use App\Auth\UseCase\LigarContaAoGoogleUseCase;
use App\Entity\Auth\User;
use App\Security\LimitadorDeTentativasDeLogin;
use App\Security\UserAuthenticator;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * O fim da entrada depois do código certo (spec duas-etapas, "Entrada", passo 3): apaga a pendência, liga a conta ao
 * Google quando a entrada veio de lá, zera o limitador do login por senha daquela conta e abre a sessão com
 * `Security::login` pelo `UserAuthenticator`. Daí segue o caminho de hoje: `LoginSuccessEvent` uma vez só, véu,
 * escolha do escritório e `target_path`.
 *
 * O cookie de "Manter conectado" só nasce aqui, e só se a pessoa marcou a caixa na senha (o valor vai explícito no
 * badge: o pedido do código não leva `_remember_me`). O `Security::login` não dispara `CheckPassportEvent`, então a
 * entrada não volta a pedir o código.
 */
final class ConclusaoDaEntrada
{
    private const FIREWALL = 'main';

    public function __construct(
        private readonly Security $security,
        private readonly LigarContaAoGoogleUseCase $ligarConta,
        private readonly LimitadorDeTentativasDeLogin $limitadorDeLogin,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return Response|null a resposta da entrada (o véu); null se a ligação com o Google falhou e nada foi aberto
     */
    public function concluir(Request $request, User $usuario, PendenciaDaSegundaEtapa $pendencia): ?Response
    {
        PendenciaDaSegundaEtapa::esquecer($request->getSession());
        if (!$this->ligarAoGoogle($usuario, $pendencia)) {
            return null;
        }
        $this->zerarLimitadorDoLogin($request, $usuario);
        $manter = new RememberMeBadge(['_remember_me' => $pendencia->manterConectado ? 'on' : '0']);

        // O UserAuthenticator sempre responde (o véu, ou o /oauth/authorize do conector).
        return $this->security->login($usuario, UserAuthenticator::class, self::FIREWALL, [$manter])
            ?? throw new \LogicException('A entrada pela verificação em duas etapas ficou sem resposta.');
    }

    private function ligarAoGoogle(User $usuario, PendenciaDaSegundaEtapa $pendencia): bool
    {
        $identidade = null === $pendencia->identidadeDoGoogle ? null : IdentidadeDoGoogle::daSessao($pendencia->identidadeDoGoogle);
        if (null === $identidade) {
            return true;
        }
        try {
            $this->ligarConta->executar($usuario, $identidade);

            return true;
        } catch (\Throwable $e) {
            // Como no GoogleAuthenticator: sem a ligação valer, a pessoa não fica logada.
            $this->logger->error('Verificação em duas etapas: a ligação com o Google falhou na conclusão.', ['exception' => $e]);

            return false;
        }
    }

    /**
     * O usuário+IP do limitador padrão é zerado pelo listener do Symfony no `LoginSuccessEvent`, com o e-mail lido
     * deste atributo; o teto da conta (só do POST /login) é zerado aqui.
     */
    private function zerarLimitadorDoLogin(Request $request, User $usuario): void
    {
        $email = (string) $usuario->getEmail();
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $email);
        $this->limitadorDeLogin->zerarConta($email);
    }
}
