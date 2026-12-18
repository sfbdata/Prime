<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\AvisoDeSeguranca;
use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\ConferenciaDoCodigo;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\TentativasDemais;
use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Auth\DoisFatores\TravaDoUsuario;
use App\Entity\Auth\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * História: na entrada, depois da senha certa, quem tem a verificação ativa digita o código de seis dígitos do
 * aplicativo (ou o que chegou por e-mail, na forma e-mail); quem está sem o celular usa um dos códigos de recuperação,
 * que vale uma vez só (spec duas-etapas e entrada-google-apple-codigo-por-email).
 *
 * Fluxo, numa transação com a linha travada (dois pedidos com o mesmo código não passam os dois): confere que a
 * verificação segue ativa e que há tentativa livre; confere o código (o do aplicativo não vale duas vezes; o de
 * recuperação sai da lista). O errado gasta tentativa; o certo não conta. Pós-condições do código de recuperação: a
 * trilha registra o uso e a pessoa recebe o aviso por e-mail com quantos restam. Quem abre a sessão é o controller.
 */
final class ConferirSegundaEtapaUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ConferenciaDoCodigo $conferencia,
        private readonly TrilhaDosDoisFatores $trilha,
        private readonly AvisoDeSeguranca $aviso,
    ) {
    }

    /**
     * @return bool o código valeu
     *
     * @throws TentativasDemais
     * @throws ForaDeOrdem      a verificação foi desligada enquanto a entrada esperava
     * @throws \RuntimeException a chave do servidor faltou ou não abriu o segredo
     */
    public function executar(User $usuario, string $codigo, bool $porRecuperacao): bool
    {
        // Pela conexão, não pelo wrapInTransaction do ORM: a recusa (exceção) não fecha o EntityManager do pedido.
        $valeu = (bool) $this->em->getConnection()->transactional(fn (): bool => $this->conferir($usuario, $codigo, $porRecuperacao));
        if ($valeu && $porRecuperacao) {
            $this->aviso->enviar($usuario, AvisoDeSeguranca::RECUPERACAO_USADA, $usuario->quantosCodigosDeRecuperacao());
        }

        return $valeu;
    }

    private function conferir(User $usuario, string $codigo, bool $porRecuperacao): bool
    {
        TravaDoUsuario::travarERecarregar($this->em, $usuario);
        if (!$usuario->temDoisFatores()) {
            throw new ForaDeOrdem(ForaDeOrdem::NAO_ATIVA);
        }
        $this->conferencia->exigirTentativaLivre($usuario);
        $valeu = $this->conferencia->conferir($usuario, $codigo, $porRecuperacao, CodigoPorEmail::ENTRADA);
        if ($valeu && $porRecuperacao) {
            $this->trilha->registrar(TrilhaDosDoisFatores::RECUPERACAO_USADA, $usuario, ['restantes' => $usuario->quantosCodigosDeRecuperacao()]);
        }
        $this->em->flush();

        return $valeu;
    }
}
