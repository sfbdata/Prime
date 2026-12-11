<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Enum\SituacaoDoUsuario;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A seção `usuarios` da conferência diária no espelho (spec master-med 7.2(a)); vale o Med. Chave (conta, id). Usuário
 * novo é criado, o que difere recebe o retrato ({@see MedUsuario::aplicarRetrato()}) e o que o Med não devolveu sai.
 * Usuário de conta que não fica no espelho (nem estava, nem veio no retrato de contas, ou saiu agora) é ignorado.
 * Usuário com fato mais novo que a leitura não é tocado. Só persiste: o flush é do UseCase.
 */
final class ConferidorDeUsuariosDoMed
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @param array<int, MedConta> $contas as contas que ficam no espelho (idNoMed => conta) */
    public function aplicar(RetratoDoMed $retrato, PlanoDaConferencia $plano, array $contas, CorrecoesDaConferencia $correcoes, \DateTimeImmutable $agora): void
    {
        foreach ($retrato->itens(SecaoDaConferencia::Usuarios) as $fato) {
            $conta = $contas[$fato->inteiro('conta')] ?? null;
            if ($conta === null) {
                continue;
            }
            $usuario = $plano->usuariosNoEspelho[PlanoDaConferencia::chaveDoUsuario($conta->getIdNoMed(), $fato->inteiro('id'))] ?? null;
            $instante = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);
            if ($usuario === null) {
                $this->criar($conta, $fato, $instante, $agora, $correcoes);
                continue;
            }
            $this->corrigir($usuario, $fato, $instante, $agora, $correcoes);
        }
        foreach ($plano->usuariosARemover as $usuario) {
            $this->em->remove($usuario);
            $correcoes->removido(SecaoDaConferencia::Usuarios, $usuario->getIdNoMed(), $usuario->getConta()->getIdNoMed());
        }
    }

    private function criar(MedConta $conta, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        $papel = PapelDoUsuario::from($fato->texto('papel'));
        $situacao = SituacaoDoUsuario::from($fato->texto('situacao'));
        $this->em->persist(new MedUsuario($conta, $fato->inteiro('id'), $fato->texto('nome'), $papel, $situacao, $instante, $agora, $agora));
        $correcoes->criado(SecaoDaConferencia::Usuarios, $fato->inteiro('id'), $conta->getIdNoMed());
    }

    private function corrigir(MedUsuario $usuario, FatoDoMed $fato, \DateTimeImmutable $instante, \DateTimeImmutable $agora, CorrecoesDaConferencia $correcoes): void
    {
        if ($usuario->getInstanteDoUltimoFato() > $instante) {
            return;
        }
        $noEspelho = ['nome' => $usuario->getNome(), 'papel' => $usuario->getPapel()->value, 'situacao' => $usuario->getSituacao()->value];
        $campos = ComparacaoDoRetrato::camposDiferentes($noEspelho, $fato->dados);
        $papel = PapelDoUsuario::from($fato->texto('papel'));
        $situacao = SituacaoDoUsuario::from($fato->texto('situacao'));
        if ($campos !== [] && $usuario->aplicarRetrato($fato->texto('nome'), $papel, $situacao, $instante, $agora)) {
            $correcoes->campos(SecaoDaConferencia::Usuarios, $usuario->getIdNoMed(), $usuario->getConta()->getIdNoMed(), $campos);
        }
    }
}
