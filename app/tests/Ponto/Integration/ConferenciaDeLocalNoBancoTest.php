<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\ConferenciaDeLocal;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Enum\ResultadoDaConferenciaDeLocal;
use App\Ponto\Model\LeituraDoGps;
use App\Ponto\Repository\ConferenciaDeLocalRepository;
use App\Ponto\Repository\RegistroPontoRepository;
use App\Ponto\Service\PosicaoNaCerca;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A conferência do local no banco (spec `ponto-sem-gps-rede-do-escritorio.md` §5.1 e §5.4): a única em
 * `registro_ponto_id` decide a corrida sem erro (V7) e a leitura do espelho traz o resultado na mesma consulta das
 * batidas, só do mesmo escritório (G4).
 */
#[CoversClass(ConferenciaDeLocalRepository::class)]
#[CoversClass(RegistroPontoRepository::class)]
final class ConferenciaDeLocalNoBancoTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ConferenciaDeLocalRepository $conferencias;
    private RegistroPontoRepository $registros;
    private Tenant $a;
    private Tenant $b;
    private User $pessoa;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->conferencias = $c->get(ConferenciaDeLocalRepository::class);
        $this->registros = $c->get(RegistroPontoRepository::class);

        $this->a = $this->escritorio('A');
        $this->b = $this->escritorio('B');
        $this->pessoa = $this->usuario();
        $this->em->flush();
    }

    #[TestDox('V7: a segunda gravação da mesma batida não grava nem dá erro; fica uma linha só')]
    public function testSegundaGravacaoNaoGrava(): void
    {
        $batida = $this->batida($this->a, '2026-10-21 08:00:00');

        self::assertTrue($this->conferencias->gravar($this->conferencia($batida, PosicaoNaCerca::fora(null, null, null, 10.0))));
        self::assertFalse($this->conferencias->gravar($this->conferencia($batida, PosicaoNaCerca::fora(null, null, null, 10.0))));

        self::assertSame(1, $this->contar($batida));
        self::assertTrue($this->conferencias->existeDaBatida($this->a, (int) $batida->getId()));
        self::assertFalse($this->conferencias->existeDaBatida($this->b, (int) $batida->getId()), 'outro escritório não enxerga a conferência');
    }

    #[TestDox('G4: o espelho do mês traz o resultado da conferência anotado na batida; a batida sem conferência vem sem')]
    public function testEspelhoTrazOResultado(): void
    {
        $entrada = $this->batida($this->a, '2026-10-21 08:00:00');
        $saida = $this->batida($this->a, '2026-10-21 17:00:00');
        $this->conferencias->gravar($this->conferencia($entrada, PosicaoNaCerca::fora(null, null, null, 10.0)));
        $this->em->clear();

        $mes = $this->registros->findByUserAndCompetencia($this->pessoaGerenciada(), $this->tenant($this->a), 2026, 10);

        self::assertSame([$entrada->getId(), $saida->getId()], array_map(static fn (RegistroPonto $r): ?int => $r->getId(), $mes));
        self::assertSame(ResultadoDaConferenciaDeLocal::Divergente, $mes[0]->resultadoDaConferenciaDoLocal());
        self::assertNull($mes[1]->resultadoDaConferenciaDoLocal());
    }

    #[TestDox('G4: uma conferência forjada com o id de outro escritório não marca a batida')]
    public function testConferenciaDeOutroEscritorioNaoConta(): void
    {
        $batida = $this->batida($this->a, '2026-10-21 08:00:00');
        $this->conexao()->insert('ponto_conferencia_de_local', [
            'tenant_id' => $this->b->getId(), 'registro_ponto_id' => $batida->getId(), 'user_id' => $this->pessoa->getId(),
            'resultado' => 'divergente', 'latitude' => '-23.5', 'longitude' => '-46.6', 'precisao_gps' => '10.00',
            'distancia_metros' => null, 'sede_id' => null, 'lida_em' => '2026-10-21 08:01:00',
        ]);
        $this->em->clear();

        $mes = $this->registros->findByUserAndCompetencia($this->pessoaGerenciada(), $this->tenant($this->a), 2026, 10);

        self::assertCount(1, $mes);
        self::assertNull($mes[0]->resultadoDaConferenciaDoLocal());
        self::assertFalse($this->conferencias->existeDaBatida($this->a, (int) $batida->getId()));
    }

    private function conferencia(RegistroPonto $batida, PosicaoNaCerca $posicao): ConferenciaDeLocal
    {
        return ConferenciaDeLocal::daLeitura($batida, LeituraDoGps::doPedido(-23.5, -46.6, 10), $posicao, new \DateTimeImmutable('2026-10-21 08:01:00'));
    }

    private function contar(RegistroPonto $batida): int
    {
        return (int) $this->conexao()->fetchOne('SELECT COUNT(*) FROM ponto_conferencia_de_local WHERE registro_ponto_id = ?', [$batida->getId()]);
    }

    private function conexao(): Connection
    {
        return $this->em->getConnection();
    }

    private function pessoaGerenciada(): User
    {
        return $this->em->find(User::class, $this->pessoa->getId()) ?? throw new \LogicException('Pessoa sumiu.');
    }

    private function tenant(Tenant $escritorio): Tenant
    {
        return $this->em->find(Tenant::class, $escritorio->getId()) ?? throw new \LogicException('Escritório sumiu.');
    }

    private function batida(Tenant $escritorio, string $quando): RegistroPonto
    {
        $batida = (new RegistroPonto())->setTenant($escritorio)->setUser($this->pessoa)->setTipo('entrada')->setDataHora(new \DateTime($quando));
        $this->em->persist($batida);
        $this->em->flush();

        return $batida;
    }

    private function escritorio(string $nome): Tenant
    {
        $escritorio = (new Tenant())->setName('Escritório da conferência ' . $nome . ' ' . uniqid());
        $this->em->persist($escritorio);

        return $escritorio;
    }

    private function usuario(): User
    {
        $usuario = (new User())->setEmail('conferencia_' . uniqid() . '@test.com')->setFullName('Ana Colaboradora');
        $usuario->setRoles(['ROLE_USER']);
        $usuario->setPassword('x');
        $this->em->persist($usuario);

        return $usuario;
    }
}
