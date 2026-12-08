<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\ConferenciaDeLocal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As conferências do local das batidas aceitas pela rede do escritório (`ponto_conferencia_de_local`, spec
 * `ponto-sem-gps-rede-do-escritorio.md` §5.1). Toda consulta leva o escritório.
 *
 * A gravação é por DBAL, na transação de quem chama (a do evento da trilha, V7): não dá `flush()` na unidade de trabalho
 * e, com dois pedidos ao mesmo tempo, a única do banco decide sem erro (`ON CONFLICT DO NOTHING`): o segundo recebe
 * `false` e o UseCase responde o 409.
 *
 * Não é `final`: o teste do UseCase mocka o repositório do domínio (skill criar-repository).
 *
 * @extends ServiceEntityRepository<ConferenciaDeLocal>
 */
class ConferenciaDeLocalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConferenciaDeLocal::class);
    }

    /** A batida (pelo id) já tem conferência neste escritório (V4). */
    public function existeDaBatida(Tenant $escritorio, int $batidaId): bool
    {
        $existe = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM ponto_conferencia_de_local WHERE tenant_id = :tenant AND registro_ponto_id = :batida',
            ['tenant' => $escritorio->getId(), 'batida' => $batidaId],
            ['tenant' => ParameterType::INTEGER, 'batida' => ParameterType::INTEGER],
        );

        return $existe !== false;
    }

    /**
     * Grava a conferência, sem entrar no EntityManager. Devolve false quando a batida já tinha a dela (a única em
     * `registro_ponto_id` decidiu, V7): nada foi gravado.
     */
    public function gravar(ConferenciaDeLocal $conferencia): bool
    {
        $linhas = $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO ponto_conferencia_de_local
                 (tenant_id, registro_ponto_id, user_id, resultado, latitude, longitude, precisao_gps, distancia_metros, sede_id, lida_em)
             VALUES (:tenant, :batida, :pessoa, :resultado, :latitude, :longitude, :precisao, :distancia, :sede, :lida)
             ON CONFLICT (registro_ponto_id) DO NOTHING',
            self::valores($conferencia),
            [
                'tenant' => ParameterType::INTEGER,
                'batida' => ParameterType::INTEGER,
                'pessoa' => ParameterType::INTEGER,
                'distancia' => ParameterType::INTEGER,
                'sede' => ParameterType::INTEGER,
                'lida' => Types::DATETIME_IMMUTABLE,
            ],
        );

        return $linhas === 1;
    }

    /** @return array<string, mixed> */
    private static function valores(ConferenciaDeLocal $conferencia): array
    {
        return [
            'tenant'    => $conferencia->getTenant()->getId(),
            'batida'    => $conferencia->getRegistroPonto()->getId(),
            'pessoa'    => $conferencia->getUser()->getId(),
            'resultado' => $conferencia->getResultado()->value,
            'latitude'  => $conferencia->getLatitude(),
            'longitude' => $conferencia->getLongitude(),
            'precisao'  => $conferencia->getPrecisaoGps(),
            'distancia' => $conferencia->getDistanciaMetros(),
            'sede'      => $conferencia->getSede()?->getId(),
            'lida'      => $conferencia->getLidaEm(),
        ];
    }
}
