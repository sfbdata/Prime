<?php

declare(strict_types=1);

namespace App\Tests\Cobranca\Functional;

use App\Cobranca\Entity\Pessoa;
use App\Cobranca\Repository\PessoaRepository;
use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Cobranca\PessoaFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * `PessoaRepository::buscarPossiveisDuplicadas` contra o banco real, com o CNPJ novo (letras). O SQL tem de
 * espelhar o PHP: CPF e CNPJ só com números casam as mesmas pessoas de sempre (inclusive gravados com máscara),
 * e o CNPJ com letras compara as letras.
 */
#[CoversClass(PessoaRepository::class)]
final class PessoaDuplicadaPorCnpjComLetrasTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private PessoaRepository $repo;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var PessoaRepository $repo */
        $repo = $this->em->getRepository(Pessoa::class);
        $this->repo = $repo;
    }

    /** @param list<Pessoa> $pessoas @return list<int> */
    private static function ids(array $pessoas): array
    {
        return array_map(static fn (Pessoa $p): int => (int) $p->getId(), $pessoas);
    }

    #[Test]
    #[TestDox('CPF e CNPJ só com números casam as mesmas pessoas de hoje, gravados com ou sem máscara')]
    public function documentosSoComNumerosCasamComEPorMascara(): void
    {
        $tenant = $this->tenant();
        $comMascara = PessoaFactory::createOne(['tenant' => $tenant, 'nome' => 'A', 'cpf' => '529.982.247-25', 'cnpj' => '11.444.777/0001-61'])->_real();
        $semMascara = PessoaFactory::createOne(['tenant' => $tenant, 'nome' => 'B', 'cpf' => '39053344705', 'cnpj' => '11222333000181'])->_real();

        self::assertSame([(int) $comMascara->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, '52998224725', null)));
        self::assertSame([(int) $comMascara->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, '529.982.247-25', null)));
        self::assertSame([(int) $semMascara->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, '390.533.447-05', null)));
        self::assertSame([(int) $comMascara->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, '11444777000161')));
        self::assertSame([(int) $comMascara->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, '11.444.777/0001-61')));
        self::assertSame([(int) $semMascara->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, '11.222.333/0001-81')));
        self::assertSame([], $this->repo->buscarPossiveisDuplicadas($tenant, null, '99999999000191'));
    }

    #[Test]
    #[TestDox('CNPJ com letras casa por letras e números, com ou sem máscara, em qualquer caixa')]
    public function cnpjComLetrasCasaPelasLetras(): void
    {
        $tenant = $this->tenant();
        $gravada = PessoaFactory::createOne(['tenant' => $tenant, 'nome' => 'C', 'cnpj' => '12.ABC.345/01DE-35'])->_real();
        self::assertSame('12ABC34501DE35', $gravada->getCnpj());

        foreach (['12ABC34501DE35', '12.abc.345/01de-35', '12.ABC.345/01DE-35'] as $busca) {
            self::assertSame([(int) $gravada->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, $busca)), $busca);
        }
    }

    #[Test]
    #[TestDox('CNPJ com letras gravado antes, com máscara e minúsculas, também casa (o SQL espelha o PHP)')]
    public function cnpjComLetrasGravadoComMascaraCasa(): void
    {
        $tenant = $this->tenant();
        $pessoa = PessoaFactory::createOne(['tenant' => $tenant, 'nome' => 'D'])->_real();
        $this->em->getConnection()->executeStatement(
            'UPDATE cobranca_pessoa SET cnpj = :c WHERE id = :id',
            ['c' => '12.abc.345/01de-35', 'id' => $pessoa->getId()],
        );

        self::assertSame([(int) $pessoa->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, '12ABC34501DE35')));
    }

    #[Test]
    #[TestDox('Dois CNPJs com letras diferentes e os mesmos números são pessoas diferentes')]
    public function mesmosNumerosLetrasDiferentesNaoCasam(): void
    {
        $tenant = $this->tenant();
        $abc = PessoaFactory::createOne(['tenant' => $tenant, 'nome' => 'E', 'cnpj' => '12ABC34501DE35'])->_real();
        $xyz = PessoaFactory::createOne(['tenant' => $tenant, 'nome' => 'F', 'cnpj' => '12XYZ34501DE35'])->_real();

        self::assertSame([(int) $abc->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, '12ABC34501DE35')));
        self::assertSame([(int) $xyz->getId()], self::ids($this->repo->buscarPossiveisDuplicadas($tenant, null, '12XYZ34501DE35')));
        // Só os números (o que sobraria se as letras fossem descartadas) não acha nenhum dos dois.
        self::assertSame([], $this->repo->buscarPossiveisDuplicadas($tenant, null, '123450135'));
    }

    #[Test]
    #[TestDox('CNPJ com letras de outro escritório não aparece')]
    public function outroTenantNaoVaza(): void
    {
        $meu = $this->tenant();
        $outro = $this->tenant();
        PessoaFactory::createOne(['tenant' => $outro, 'nome' => 'G', 'cnpj' => '12ABC34501DE35']);

        self::assertSame([], $this->repo->buscarPossiveisDuplicadas($meu, null, '12ABC34501DE35'));
    }

    private function tenant(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Tenant CnpjLetras ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }
}
