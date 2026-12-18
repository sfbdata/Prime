<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\DestinoDaCampanha;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoDestino;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Os contatos de cada campanha. Sem `tenant_id` na tabela: toda consulta parte da campanha, que já é do escritório.
 *
 * @extends ServiceEntityRepository<DestinoDaCampanha>
 */
class DestinoDaCampanhaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DestinoDaCampanha::class);
    }

    /**
     * O destino travado para o envio (o worker pode receber o mesmo id duas vezes, ao pausar e retomar): só um envia.
     * Chamar dentro de transação.
     */
    public function travado(int $id): ?DestinoDaCampanha
    {
        return $this->find($id, LockMode::PESSIMISTIC_WRITE);
    }

    /** @return list<int> os ids na fila, na ordem de envio */
    public function idsNaFila(CampanhaDoWhatsapp $campanha): array
    {
        return array_map('intval', $this->createQueryBuilder('d')
            ->select('d.id')
            ->andWhere('d.campanha = :campanha')
            ->andWhere('d.situacao = :fila')
            ->setParameter('campanha', $campanha)
            ->setParameter('fila', SituacaoDoDestino::NaFila)
            ->orderBy('d.posicao', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult());
    }

    public function quantosNaFila(CampanhaDoWhatsapp $campanha): int
    {
        return $this->count(['campanha' => $campanha, 'situacao' => SituacaoDoDestino::NaFila]);
    }

    /**
     * Os números da campanha: cada situação do destino, com `entregue` e `lida` lidos da mensagem (o carimbo da Meta
     * atualiza a mensagem, não o destino), e os de fora por motivo.
     *
     * @return array{na_fila: int, enviada: int, entregue: int, lida: int, falha: int, fora: int, fora_por_motivo: array<string, int>}
     */
    public function numeros(CampanhaDoWhatsapp $campanha): array
    {
        $numeros = ['na_fila' => 0, 'enviada' => 0, 'entregue' => 0, 'lida' => 0, 'falha' => 0, 'fora' => 0, 'fora_por_motivo' => []];
        $linhas = $this->createQueryBuilder('d')
            ->select('d.situacao AS destino, m.situacao AS mensagem, d.motivoFora AS motivo, COUNT(d.id) AS quantos')
            ->leftJoin('d.mensagem', 'm')
            ->andWhere('d.campanha = :campanha')
            ->setParameter('campanha', $campanha)
            ->groupBy('d.situacao, m.situacao, d.motivoFora')
            ->getQuery()
            ->getArrayResult();
        foreach ($linhas as $linha) {
            $quantos = (int) $linha['quantos'];
            $chave = self::chave($linha['destino'], $linha['mensagem']);
            $numeros[$chave] += $quantos;
            if (SituacaoDoDestino::Fora === $linha['destino'] && null !== $linha['motivo']) {
                $numeros['fora_por_motivo'][$linha['motivo']->value] = ($numeros['fora_por_motivo'][$linha['motivo']->value] ?? 0) + $quantos;
            }
        }

        return $numeros;
    }

    private static function chave(SituacaoDoDestino $destino, ?SituacaoDaMensagem $mensagem): string
    {
        if (SituacaoDoDestino::Enviada !== $destino) {
            return $destino->value;
        }

        return match ($mensagem) {
            SituacaoDaMensagem::Entregue => 'entregue',
            SituacaoDaMensagem::Lida => 'lida',
            SituacaoDaMensagem::Falha => 'falha',
            default => 'enviada',
        };
    }
}
