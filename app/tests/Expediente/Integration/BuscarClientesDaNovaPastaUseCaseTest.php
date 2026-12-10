<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\UseCase\BuscarClientesDaNovaPastaUseCase;
use App\Pasta\Entity\Pasta;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Factory\Cliente\ClientePJFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * A busca da Nova Pasta sem HTTP: ordem, limite, homônimo e o documento do PJ. A visibilidade (cadeado e acesso
 * restrito) é provada pelos testes funcionais, que passam pela sessão.
 */
#[CoversClass(BuscarClientesDaNovaPastaUseCase::class)]
final class BuscarClientesDaNovaPastaUseCaseTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private BuscarClientesDaNovaPastaUseCase $sut;
    private Tenant $tenant;
    private User $quemBusca;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->sut = static::getContainer()->get(BuscarClientesDaNovaPastaUseCase::class);
        $this->tenant = (new Tenant())->setName('Tenant M1 ' . uniqid());
        $this->em->persist($this->tenant);
        $this->quemBusca = (new User())->setEmail('m1_' . uniqid() . '@test.com')->setFullName('Quem Busca')->setPassword('x');
        $this->em->persist($this->quemBusca);
        $this->vincular($this->quemBusca, true);
    }

    #[TestDox('no empate da posição do trecho, quem tem mais pastas vem antes; no máximo 7 linhas')]
    public function testOrdemELimite(): void
    {
        $ids = [];
        foreach (range(1, 8) as $i) {
            $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Silva ' . $i])->_real();
            for ($n = 0; $n < $i % 4; ++$n) {
                $this->pastaDe($cliente);
            }
            $ids[$i] = $cliente->getId();
        }
        $this->em->flush();

        $achados = $this->sut->executar('silva', $this->quemBusca, $this->tenant);

        self::assertCount(BuscarClientesDaNovaPastaUseCase::LIMITE, $achados);
        $pastas = array_map(static fn ($a): int => $a->pastas, $achados);
        self::assertSame([3, 3, 2, 2, 1, 1, 0], $pastas);
        self::assertContains($ids[3], [$achados[0]->id, $achados[1]->id]);
    }

    #[TestDox('o trecho mais cedo no nome vem antes, mesmo com menos pastas')]
    public function testPosicaoDoTrechoManda(): void
    {
        $meio = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Ana Lima'])->_real();
        $inicio = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Lima Neto'])->_real();
        $this->pastaDe($meio);
        $this->pastaDe($meio);
        $this->em->flush();

        $achados = $this->sut->executar('LIMA', $this->quemBusca, $this->tenant);

        self::assertSame([$inicio->getId(), $meio->getId()], array_map(static fn ($a): int => $a->id, $achados));
    }

    #[TestDox('homônimo pelo nome normalizado (acento, caixa e pontuação não separam); PJ sai com o CNPJ sem o final')]
    public function testHomonimoEPj(): void
    {
        ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'José da Silva']);
        ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'JOSE DA SILVA.']);
        ClientePJFactory::createOne(['tenant' => $this->tenant, 'razaoSocial' => 'José da Silva Comércio Ltda', 'cnpj' => '11222333000144']);

        $porNome = [];
        foreach ($this->sut->executar('jose da', $this->quemBusca, $this->tenant) as $achado) {
            $porNome[$achado->nome] = [$achado->homonimo, $achado->tipo, $achado->documento];
        }

        self::assertTrue($porNome['JOSÉ DA SILVA'][0]);
        self::assertTrue($porNome['JOSE DA SILVA.'][0]);
        $pj = array_values(array_filter($porNome, static fn (array $v): bool => $v[1] === 'CNPJ'));
        self::assertSame([[false, 'CNPJ', '11.222.333/00**-**']], $pj);
    }

    #[TestDox('quem não pode ver clientes não encontra nenhum; o corte de 7 conta só quem a pessoa vê')]
    public function testQuemNaoVeOClienteNaoOEncontra(): void
    {
        ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Silva Escondido']);
        $semPermissao = static::getContainer()->get(BuscarClientesDaNovaPastaUseCase::class);
        $colaborador = (new User())->setEmail('m1c_' . uniqid() . '@test.com')->setFullName('Sem Clientes')->setPassword('x');
        $this->em->persist($colaborador);
        $this->vincular($colaborador, false);

        self::assertSame([], $semPermissao->executar('silva', $colaborador, $this->tenant));
    }

    /** O administrador (perfil de sistema) vê todos os clientes; o perfil sem permissões não vê nenhum. */
    private function vincular(User $user, bool $administrador): void
    {
        $role = (new \App\Entity\Tenant\TenantRole())->setTenant($this->tenant)->setName('Perfil ' . uniqid());
        $role->setIsSystem($administrador);
        $this->em->persist($role);
        $vinculo = new \App\Entity\Auth\UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($role);
        $this->em->persist($vinculo);
        $this->em->flush();
    }

    private function pastaDe(object $cliente): void
    {
        $pasta = new Pasta();
        $pasta->setNup('M1' . strtoupper(substr(uniqid(), -7)) . random_int(10, 99));
        $pasta->setTenant($this->tenant);
        $pasta->addCliente($cliente);
        $this->em->persist($pasta);
    }
}
