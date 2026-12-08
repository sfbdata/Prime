<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A rede conhecida no banco (spec `ponto-sem-gps-rede-do-escritorio.md` §4.1, C1 a C4): vista em 2 dias diferentes ou
 * por 2 pessoas nos últimos 14 dias, numa sede ativa do escritório; em mais de uma sede, vale a vista por último.
 */
#[Group('ponto')]
#[CoversClass(RedeDaSedeRepository::class)]
final class RedeConhecidaNoBancoTest extends KernelTestCase
{
    private const REDE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const REDE_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const HOJE = '2026-12-08 10:00:00';

    private EntityManagerInterface $em;
    private RedeDaSedeRepository $redes;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->redes = static::getContainer()->get(RedeDaSedeRepository::class);
        $this->redes->apagarAnterioresA(new \DateTimeImmutable('+2 days'));   // o banco de teste começa sem redes
    }

    #[TestDox('C1: vista num dia só, por uma pessoa só (mesmo várias vezes), a rede não é conhecida')]
    public function testUmDiaEUmaPessoaNaoBasta(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $ana] = [$this->sede($escritorio), $this->pessoa()];
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-07 08:00:00');
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-07 18:00:00');

        self::assertNull($this->conhecida($escritorio, self::REDE_A));
    }

    #[TestDox('C1: vista pela mesma pessoa em 2 dias diferentes, a rede é conhecida na sede')]
    public function testDoisDiasBasta(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $ana] = [$this->sede($escritorio), $this->pessoa()];
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-01 08:00:00');
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-08 08:00:00');

        self::assertSame($sede->getId(), $this->conhecida($escritorio, self::REDE_A)?->getId());
    }

    #[TestDox('C1: vista no mesmo dia por 2 pessoas diferentes, a rede é conhecida na sede')]
    public function testDuasPessoasBasta(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $ana, $bia] = [$this->sede($escritorio), $this->pessoa(), $this->pessoa()];
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($sede, $bia, self::REDE_A, '2026-12-08 08:10:00');

        self::assertSame($sede->getId(), $this->conhecida($escritorio, self::REDE_A)?->getId());
    }

    #[TestDox('C1: a observação de antes do corte de 14 dias não conta; a de 14 dias exatos conta')]
    public function testForaDosQuatorzeDiasNaoConta(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $ana] = [$this->sede($escritorio), $this->pessoa()];
        $this->anotar($sede, $ana, self::REDE_A, '2026-11-23 23:59:59');   // 15 dias: fora
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-08 08:00:00');
        self::assertNull($this->conhecida($escritorio, self::REDE_A));

        $this->anotar($sede, $ana, self::REDE_A, '2026-11-24 00:00:00');   // 14 dias exatos: dentro
        self::assertSame($sede->getId(), $this->conhecida($escritorio, self::REDE_A)?->getId());
    }

    #[TestDox('C2: a rede conhecida numa sede encerrada não vale')]
    public function testSedeEncerradaNaoVale(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $ana, $bia] = [$this->sede($escritorio), $this->pessoa(), $this->pessoa()];
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($sede, $bia, self::REDE_A, '2026-12-08 08:10:00');
        $sede->encerrar(new \DateTimeImmutable('2026-12-08 09:00:00'));
        $this->em->flush();

        self::assertNull($this->conhecida($escritorio, self::REDE_A));
    }

    #[TestDox('C2: a rede conhecida em outro escritório não vale para este, mesmo com o mesmo valor')]
    public function testRedeDeOutroEscritorioNaoVale(): void
    {
        [$este, $outro] = [$this->escritorio(), $this->escritorio()];
        $sedeDoOutro = $this->sede($outro);
        $this->sede($este);
        $this->anotar($sedeDoOutro, $this->pessoa(), self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($sedeDoOutro, $this->pessoa(), self::REDE_A, '2026-12-08 08:10:00');

        self::assertNull($this->conhecida($este, self::REDE_A));
        self::assertSame($sedeDoOutro->getId(), $this->conhecida($outro, self::REDE_A)?->getId());
    }

    #[TestDox('C2: a linha com o escritório de um e a sede de outro não vale para nenhum dos dois')]
    public function testLinhaComEscritorioTrocadoNaoVale(): void
    {
        [$este, $outro] = [$this->escritorio(), $this->escritorio()];
        $sedeDoOutro = $this->sede($outro);
        foreach ([$this->pessoa(), $this->pessoa()] as $pessoa) {
            $this->redes->anotarEmTransacaoPropria(new RedeDaSede($este, $sedeDoOutro, $pessoa, self::REDE_A, new \DateTimeImmutable('2026-12-08 08:00:00')));
        }

        self::assertNull($this->conhecida($este, self::REDE_A));
        self::assertNull($this->conhecida($outro, self::REDE_A));
    }

    #[TestDox('C3: a mesma rede conhecida em duas sedes vale a vista por último; no empate, a de menor id')]
    public function testDuasSedesValeAVistaPorUltimo(): void
    {
        $escritorio = $this->escritorio();
        [$primeira, $segunda] = [$this->sede($escritorio), $this->sede($escritorio)];
        [$ana, $bia] = [$this->pessoa(), $this->pessoa()];
        $this->anotar($primeira, $ana, self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($primeira, $bia, self::REDE_A, '2026-12-08 09:30:00');
        $this->anotar($segunda, $ana, self::REDE_A, '2026-12-07 08:00:00');
        $this->anotar($segunda, $ana, self::REDE_A, '2026-12-08 09:00:00');
        self::assertSame($primeira->getId(), $this->conhecida($escritorio, self::REDE_A)?->getId());

        $this->anotar($segunda, $ana, self::REDE_A, '2026-12-08 09:45:00');
        self::assertSame($segunda->getId(), $this->conhecida($escritorio, self::REDE_A)?->getId());

        $this->anotar($primeira, $bia, self::REDE_A, '2026-12-08 09:45:00');   // empate na última vista
        self::assertSame(min($primeira->getId(), $segunda->getId()), $this->conhecida($escritorio, self::REDE_A)?->getId());
    }

    #[TestDox('C4: a sede com duas redes conhecidas responde pelas duas; a rede nunca vista, não')]
    public function testSedeComVariasRedes(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $ana, $bia] = [$this->sede($escritorio), $this->pessoa(), $this->pessoa()];
        foreach ([self::REDE_A, self::REDE_B] as $rede) {
            $this->anotar($sede, $ana, $rede, '2026-12-08 08:00:00');
            $this->anotar($sede, $bia, $rede, '2026-12-08 08:10:00');
        }

        self::assertSame($sede->getId(), $this->conhecida($escritorio, self::REDE_A)?->getId());
        self::assertSame($sede->getId(), $this->conhecida($escritorio, self::REDE_B)?->getId());
        self::assertNull($this->conhecida($escritorio, str_repeat('c', 64)));
    }

    private function conhecida(Tenant $escritorio, string $rede): ?Sede
    {
        return $this->redes->sedeDaRedeConhecida($escritorio, $rede, new \DateTimeImmutable(self::HOJE));
    }

    private function anotar(Sede $sede, User $pessoa, string $rede, string $quando): void
    {
        $this->redes->anotarEmTransacaoPropria(new RedeDaSede($sede->getTenant(), $sede, $pessoa, $rede, new \DateTimeImmutable($quando)));
    }

    private function escritorio(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório rede conhecida ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function sede(Tenant $tenant): Sede
    {
        $sede = new Sede();
        $sede->setNome('Sede ' . uniqid());
        $sede->setLatitude('-23.55');
        $sede->setLongitude('-46.63');
        $sede->setRaioPermitido(100);
        $sede->setTimezone('America/Sao_Paulo');
        $sede->setTenant($tenant);
        $this->em->persist($sede);
        $this->em->flush();

        return $sede;
    }

    private function pessoa(): User
    {
        $pessoa = new User();
        $pessoa->setEmail('rede_conhecida_' . uniqid('', true) . '@test.com');
        $pessoa->setFullName('Pessoa rede conhecida');
        $pessoa->setRoles(['ROLE_USER']);
        $pessoa->setIsActive(true);
        $pessoa->setPassword('x');
        $this->em->persist($pessoa);
        $this->em->flush();

        return $pessoa;
    }
}
