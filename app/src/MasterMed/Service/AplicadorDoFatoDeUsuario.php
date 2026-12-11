<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedUsuarioRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `usuario.criado`, `usuario.atualizado` e `usuario.removido` no espelho (spec master-med 7.1). A conta tem de estar
 * no espelho (senão `conta_desconhecida`, e a conferência diária corrige); o usuário que não existe é criado e o
 * removido continua na tabela, com a situação removido. Só persiste: o flush é do UseCase.
 */
final class AplicadorDoFatoDeUsuario
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedUsuarioRepository $usuarios,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $fato->inteiro('conta'));
        if ($conta === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CONTA_DESCONHECIDA);
        }
        $nome = $fato->texto('nome');
        $papel = PapelDoUsuario::from($fato->texto('papel'));
        $situacao = SituacaoDoUsuario::from($fato->texto('situacao'));
        $usuario = $this->usuarios->daContaPeloIdNoMed($conta, $fato->inteiro('id'));
        if ($usuario === null) {
            $this->em->persist(new MedUsuario($conta, $fato->inteiro('id'), $nome, $papel, $situacao, $instanteDoFato, $agora, $agora));

            return AplicacaoDoFato::aplicado($conta);
        }

        return $usuario->aplicarRetrato($nome, $papel, $situacao, $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($conta)
            : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
    }
}
