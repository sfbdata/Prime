<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedSiteDoDia;
use App\MasterMed\Enum\OrigemDaVisita;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedSiteDoDiaRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `site.visitas_do_dia` no espelho (spec master-med 7.1 e 8): cria ou atualiza a linha da conta no dia e na origem, com o
 * retrato completo do fato. Fato mais velho que o aplicado é descartado; conta fora do espelho não aplica. Só persiste:
 * o flush é do UseCase.
 */
final class AplicadorDoFatoDeVisitas
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedSiteDoDiaRepository $visitas,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $fato->inteiro('conta'));
        if ($conta === null) {
            return AplicacaoDoFato::naoAplicado(null, AplicacaoDoFato::CONTA_DESCONHECIDA);
        }
        $dia = InstanteDoMed::data($fato->texto('dia'));
        $origem = OrigemDaVisita::tryFrom($fato->texto('origem'));
        if ($dia === null || $origem === null) {
            return AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::SEM_ESPELHO);
        }
        [$visitas, $contatos] = [$fato->inteiro('visitas'), $fato->inteiro('contatos')];
        $linha = $this->visitas->daContaNoDia($conta, $dia, $origem);
        if ($linha === null) {
            $this->em->persist(new MedSiteDoDia($conta, $dia, $origem, $instanteDoFato, $agora, $agora, $visitas, $contatos));

            return AplicacaoDoFato::aplicado($conta);
        }

        return $linha->aplicarRetrato($visitas, $contatos, $instanteDoFato, $agora)
            ? AplicacaoDoFato::aplicado($conta)
            : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::MAIS_VELHO);
    }
}
