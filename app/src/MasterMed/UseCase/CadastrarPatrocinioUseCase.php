<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\CadastroDePatrocinioInput;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Exception\CadastroDePatrocinioRecusado;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDosDadosDoPatrocinio;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * O Master cadastra um patrocínio na aba Patrocínio e publicidade (spec master-med 4 regra 17; desenho 21, `#novoPat`).
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da janela "Novo patrocínio". Objetivo: guardar o
 * patrocínio DESLIGADO; cadastrar nunca manda ordem ao Med (ligar é outro pedido, {@see PedirMudancaDoPatrocinioUseCase}).
 * Pré-condições: patrocinador, segmento (lista fechada), peça, valor mensal (maior que 0 e até R$ 1.000.000,00), início,
 * fim opcional (não antes do início e não no passado) e UFs opcionais (as reais; vazio é todas) conferidos pelo
 * {@see LeitorDosDadosDoPatrocinio}.
 * Fluxos alternativos: qualquer campo fora do que se aceita é {@see CadastroDePatrocinioRecusado} e nada é gravado.
 * Pós-condições: o patrocínio existe, `noAr` falso, com quem cadastrou e quando. A trilha mostra "Patrocínio cadastrado".
 * Auditoria: a entidade é Auditável e grava como "Plataforma (sem conta)".
 */
final class CadastrarPatrocinioUseCase
{
    public function __construct(
        private readonly LeitorDosDadosDoPatrocinio $leitor,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(CadastroDePatrocinioInput $input): MedPatrocinio
    {
        $agora = $this->agoraSemFracao();
        $dados = $this->leitor->ler($input, $agora->setTime(0, 0));
        $nome = trim(mb_scrub((string) $input->cadastradoPor->getFullName(), 'UTF-8'));
        $patrocinio = new MedPatrocinio(
            $dados['patrocinador'],
            $dados['segmento'],
            $dados['peca'],
            $dados['inicio'],
            $dados['fim'],
            $dados['ufs'],
            $dados['valorMensalCentavos'],
            $agora,
            $input->cadastradoPor,
            mb_substr($nome !== '' ? $nome : 'Master', 0, 120),
            $agora,
        );
        $this->escopoDePlataforma->executar(function () use ($patrocinio): void {
            $this->em->persist($patrocinio);
            $this->em->flush();
        });

        return $patrocinio;
    }

    /** Agora no fuso do sistema e sem fração de segundo (a coluna é TIMESTAMP(0)). */
    private function agoraSemFracao(): \DateTimeImmutable
    {
        $agora = InstanteDoMed::noFusoDoSistema(\DateTimeImmutable::createFromInterface($this->relogio->now()));

        return $agora->setTime((int) $agora->format('H'), (int) $agora->format('i'), (int) $agora->format('s'));
    }
}
