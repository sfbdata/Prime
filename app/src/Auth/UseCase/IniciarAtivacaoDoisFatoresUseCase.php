<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\SegredoDoUsuario;
use App\Auth\DoisFatores\Totp;
use App\Auth\DTO\AtivacaoDoisFatoresOutput;
use App\Auth\DoisFatores\TravaDoUsuario;
use App\Entity\Auth\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * História: nas Configurações, a pessoa logada clica em "Ativar" a verificação em duas etapas (opcional para todos,
 * spec duas-etapas). O passo 1 mostra a chave e o endereço para cadastrar no aplicativo.
 *
 * Fluxo: com a linha travada, confere que a verificação não está ativa, gera um segredo novo, guarda-o cifrado como
 * ativação em curso (`dois_fatores_ativado_em` nulo) e devolve chave, endereço e nome da conta. Iniciar de novo troca
 * o segredo em curso. Nada liga ainda: a entrada continua pedindo só a senha até a confirmação. Sem a chave do
 * servidor o cifrador lança e nada é gravado (falha fechada).
 */
final class IniciarAtivacaoDoisFatoresUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Totp $totp,
        private readonly SegredoDoUsuario $segredo,
    ) {
    }

    /** @throws ForaDeOrdem com a verificação já ativa */
    public function executar(User $usuario): AtivacaoDoisFatoresOutput
    {
        $chave = $this->totp->novoSegredo();
        // Pela conexão, não pelo wrapInTransaction do ORM: a recusa (exceção) não fecha o EntityManager do pedido.
        $this->em->getConnection()->transactional(function () use ($usuario, $chave): void {
            TravaDoUsuario::travarERecarregar($this->em, $usuario);
            if ($usuario->temDoisFatores()) {
                throw new ForaDeOrdem(ForaDeOrdem::JA_ATIVA);
            }
            $usuario->iniciarDoisFatores($this->segredo->cifrar($usuario, $chave));
            $this->em->flush();
        });
        $email = (string) $usuario->getEmail();

        return new AtivacaoDoisFatoresOutput($chave, $this->totp->endereco($chave, $email), Totp::EMISSOR . ': ' . $email);
    }
}
