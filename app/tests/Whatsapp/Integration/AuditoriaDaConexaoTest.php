<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Audit\AuditLog;
use App\Service\Audit\AuditLogSubscriber;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/** A conexão do WhatsApp é auditada (conectar, suspender, desconectar), sem o token da Meta. */
#[CoversClass(AuditLogSubscriber::class)]
final class AuditoriaDaConexaoTest extends KernelTestCase
{
    use Factories;

    private const TOKEN_CIFRADO = 'cifrado-que-nao-vai-para-o-log';

    #[TestDox('conectar, suspender pela Meta e desconectar ficam no audit_log com a situação; o token cifrado nunca')]
    public function testTrilhaSemToken(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $escritorio = TenantFactory::createOne(['name' => 'Escritório da auditoria ' . uniqid()])->_real();

        $conexao = new ConexaoWhatsapp($escritorio, OrigemDaConexao::CadastroMeta, null, null);
        $em->persist($conexao);
        $em->flush();
        $conexao->concluir('5561982569322', '7001', '6001', self::TOKEN_CIFRADO, 1, null);
        $em->flush();
        $conexao->aplicarAvisoDaMeta(true, new \DateTimeImmutable());
        $em->flush();
        $conexao->desconectar(null);
        $em->flush();

        $em->clear();
        $logs = $em->getRepository(AuditLog::class)->findBy(['entityClass' => ConexaoWhatsapp::class, 'entityId' => (string) $conexao->getId()], ['id' => 'ASC']);
        self::assertSame(['update', 'update', 'update'], array_map(static fn (AuditLog $l): string => $l->getAction(), $logs), 'conectar, suspender e desconectar');
        $texto = (string) json_encode(array_map(static fn (AuditLog $l): ?array => $l->getChanges(), $logs), JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString(self::TOKEN_CIFRADO, $texto);
        self::assertStringNotContainsString('tokenCifrado', $texto);
        foreach (['conectada', 'suspensa', 'desconectada'] as $situacao) {
            self::assertStringContainsString($situacao, $texto);
        }
    }
}
