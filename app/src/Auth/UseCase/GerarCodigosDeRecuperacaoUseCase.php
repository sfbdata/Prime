<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\AvisoDeSeguranca;
use App\Auth\DoisFatores\CodigoRecusado;
use App\Auth\DoisFatores\CodigosDeRecuperacao;
use App\Auth\DoisFatores\ConferenciaDoCodigo;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\TentativasDemais;
use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Auth\DTO\CodigosDeRecuperacaoOutput;
use App\Auth\DoisFatores\TravaDoUsuario;
use App\Entity\Auth\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * História: nas Configurações, quem já usou ou perdeu os códigos de recuperação gera novos. Pede o código atual do
 * aplicativo ou um código de recuperação ainda válido. Os oito novos aparecem uma vez só e os anteriores deixam de valer na hora.
 *
 * Fluxo, numa transação com a linha travada: confere que a verificação está ativa, a tentativa livre e o código (o
 * errado gasta tentativa); troca os resumos; registra na trilha. Pós-condição: a pessoa recebe o aviso por e-mail.
 * As sessões não mudam (a verificação continua ligada).
 */
final class GerarCodigosDeRecuperacaoUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ConferenciaDoCodigo $conferencia,
        private readonly CodigosDeRecuperacao $codigos,
        private readonly TrilhaDosDoisFatores $trilha,
        private readonly AvisoDeSeguranca $aviso,
    ) {
    }

    /**
     * @throws ForaDeOrdem      sem a verificação ativa
     * @throws TentativasDemais
     * @throws CodigoRecusado
     */
    public function executar(User $usuario, string $codigo, bool $porRecuperacao = false): CodigosDeRecuperacaoOutput
    {
        /** @var list<string> $visiveis */
        // Pela conexão, não pelo wrapInTransaction do ORM: a recusa (exceção) não fecha o EntityManager do pedido.
        $visiveis = $this->em->getConnection()->transactional(fn (): array => $this->trocar($usuario, $codigo, $porRecuperacao));
        $this->aviso->enviar($usuario, AvisoDeSeguranca::CODIGOS_NOVOS);

        return new CodigosDeRecuperacaoOutput($visiveis);
    }

    /** @return list<string> */
    private function trocar(User $usuario, string $codigo, bool $porRecuperacao): array
    {
        TravaDoUsuario::travarERecarregar($this->em, $usuario);
        if (!$usuario->temDoisFatores()) {
            throw new ForaDeOrdem(ForaDeOrdem::NAO_ATIVA);
        }
        $this->conferencia->exigirTentativaLivre($usuario);
        if (!$this->conferencia->conferir($usuario, $codigo, $porRecuperacao)) {
            throw new CodigoRecusado();
        }

        $novos = $this->codigos->gerar($usuario);
        $usuario->trocarCodigosDeRecuperacao($novos['resumos']);
        $this->trilha->registrar(TrilhaDosDoisFatores::CODIGOS_NOVOS, $usuario, ['codigo' => $porRecuperacao ? 'recuperacao' : $usuario->getFormaDaSegundaEtapa()->value]);
        $this->em->flush();

        return $novos['visiveis'];
    }
}
