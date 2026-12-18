<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Audit\AuditLog;
use App\Service\Audit\AuditLogSubscriber;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/** O modelo de mensagem do WhatsApp é auditado como configuração do escritório, sem os carimbos que mudam sozinhos. */
#[CoversClass(AuditLogSubscriber::class)]
#[CoversClass(ModeloDoWhatsapp::class)]
final class AuditoriaDoModeloTest extends KernelTestCase
{
    use Factories;

    #[TestDox('registrar na Meta e o aviso de aprovação ficam no audit_log; os carimbos da Meta não, e o aviso sem mudança não gera linha')]
    public function testTrilhaDoModelo(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $escritorio = TenantFactory::createOne(['name' => 'Escritório do modelo ' . uniqid()])->_real();
        $agora = new \DateTimeImmutable('2026-12-18 10:00:00');

        $modelo = ModeloDoWhatsapp::criadoNoBluejus($escritorio, 'lembrete_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, 'Olá {{1}}', ['Maria'], null, $agora);
        $em->persist($modelo);
        $em->flush();
        $modelo->registrarNaMeta('9001', SituacaoDoModelo::Pendente, $agora->modify('+1 minute'));
        $em->flush();
        $modelo->aplicarAvisoDaMeta(SituacaoDoModelo::Aprovado, null, $agora->modify('+2 minutes'), $agora->modify('+2 minutes'));
        $em->flush();
        // Aviso mais novo com a mesma situação: só o carimbo muda, e ele é ignorado.
        $modelo->aplicarAvisoDaMeta(SituacaoDoModelo::Aprovado, null, $agora->modify('+3 minutes'), $agora->modify('+3 minutes'));
        $em->flush();

        $em->clear();
        $logs = $em->getRepository(AuditLog::class)->findBy(['entityClass' => ModeloDoWhatsapp::class, 'entityId' => (string) $modelo->getId()], ['id' => 'ASC']);
        self::assertSame(['update', 'update'], array_map(static fn (AuditLog $l): string => $l->getAction(), $logs), 'registrar na Meta e a aprovação; a criação entra sem id, como na conexão');
        $texto = (string) json_encode(array_map(static fn (AuditLog $l): ?array => $l->getChanges(), $logs), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('APPROVED', $texto);
        foreach (['situacaoDaMetaEm', 'sincronizadoEm', 'atualizadoEm'] as $campo) {
            self::assertStringNotContainsString($campo, $texto, $campo . ' não é diff útil');
        }
    }
}
