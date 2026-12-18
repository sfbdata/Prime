<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\ResultadoDoCodigo;
use App\Whatsapp\Exception\LimiteDeConferenciasDoCodigo;
use App\Whatsapp\Service\CodigoDoDia;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\ConferirCodigoDoDiaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * "Verificar" do modal F120 (PR 5.1): confere, registra na trilha quem conferiu e o resultado (nunca o código
 * digitado) e recusa quem passou do limite por usuário, sem registrar.
 */
#[CoversClass(ConferirCodigoDoDiaUseCase::class)]
#[CoversClass(LimiteDeConferenciasDoCodigo::class)]
final class ConferirCodigoDoDiaTest extends KernelTestCase
{
    #[TestDox('confere, registra o resultado na trilha sem o código e recusa a terceira conferência com limite de 2')]
    public function testConfereRegistraELimita(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $codigo = $c->get(CodigoDoDia::class);
        $escritorio = TenantFactory::createOne()->_real();
        $usuario = UserFactory::createOne()->_real();
        $outro = UserFactory::createOne()->_real();
        $limite = new RateLimiterFactory(['id' => 'teste', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 hour'], new InMemoryStorage());
        $conferir = new ConferirCodigoDoDiaUseCase($codigo, $c->get(TrilhaDoWhatsapp::class), $em, $limite);
        $hoje = $codigo->deHoje($escritorio);

        self::assertSame(ResultadoDoCodigo::Confere, $conferir->executar($usuario, $escritorio, $hoje));
        self::assertSame(ResultadoDoCodigo::FormatoInvalido, $conferir->executar($usuario, $escritorio, 'golpe'));
        try {
            $conferir->executar($usuario, $escritorio, $hoje);
            self::fail('a terceira conferência devia passar do limite');
        } catch (LimiteDeConferenciasDoCodigo $e) {
            self::assertSame('whatsapp.codigo_do_dia.limite', $e->getMessage());
        }
        self::assertSame(ResultadoDoCodigo::Confere, $conferir->executar($outro, $escritorio, $hoje), 'o limite é de cada usuário');

        $eventos = $em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $escritorio], ['id' => 'ASC']);
        self::assertCount(3, $eventos);
        self::assertSame(CategoriaDaTrilha::Geral, $eventos[0]->getCategoria());
        self::assertSame('codigo_conferido', $eventos[0]->getAcao());
        self::assertSame(['resultado' => 'confere'], $eventos[0]->getDados());
        self::assertSame($usuario->getId(), $eventos[0]->getUsuario()?->getId());
        self::assertSame(['resultado' => 'formato_invalido'], $eventos[1]->getDados());
        self::assertSame($outro->getId(), $eventos[2]->getUsuario()?->getId());
        self::assertStringNotContainsString(str_replace(' ', '', $hoje), (string) json_encode(array_map(static fn (EventoDaTrilhaDoWhatsapp $e): array => $e->getDados(), $eventos)));
    }
}
