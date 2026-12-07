<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use App\Entity\Auth\User;
use App\Master\Repository\ContasDoSistemaRepository;
use App\Master\Service\RegraDosMasters;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Master Med (spec docs/specs/master-med-perfil-e-casca.md, MM1 a MM3): papel separado, de menor privilégio. Quem só tem
 * `ROLE_MASTER_MED` administra o Med e não é Master do BlueJus; o Master do BlueJus administra os dois.
 */
#[CoversClass(RegraDosMasters::class)]
final class RegraDosMastersMedTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, bool, bool, bool}> papéis, ehMaster, ehMasterMed, podeAdministrarOMed
     */
    public static function papeis(): iterable
    {
        yield 'só Master Med'           => [['ROLE_MASTER_MED'], false, true, true];
        yield 'Master do BlueJus'       => [['ROLE_SUPER_ADMIN'], true, false, true];
        yield 'Master primário'         => [['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO'], true, false, true];
        yield 'Master e Master Med'     => [['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED'], true, true, true];
        yield 'usuário comum'           => [['ROLE_USER'], false, false, false];
        yield 'só o papel de primário'  => [['ROLE_MASTER_PRIMARIO'], false, false, false];
        yield 'papel parecido não vale' => [['ROLE_MASTER_MEDICO', 'ROLE_MASTER'], false, false, false];
    }

    /** @param list<string> $papeis */
    #[DataProvider('papeis')]
    #[TestDox('$_dataName: ehMaster, ehMasterMed e podeAdministrarOMed')]
    public function testRegrasDoMasterMed(array $papeis, bool $master, bool $masterMed, bool $administraOMed): void
    {
        $regra = new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class));
        $user = (new User())->setRoles($papeis);

        self::assertSame($master, $regra->ehMaster($user), 'ehMaster');
        self::assertSame($masterMed, $regra->ehMasterMed($user), 'ehMasterMed');
        self::assertSame($administraOMed, $regra->podeAdministrarOMed($user), 'podeAdministrarOMed');
    }

    #[TestDox('o Master Med não é Master primário, mesmo com o papel de primário gravado')]
    public function testMasterMedNaoEhPrimario(): void
    {
        $regra = new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class));

        self::assertFalse($regra->ehMasterPrimario((new User())->setRoles(['ROLE_MASTER_MED', 'ROLE_MASTER_PRIMARIO'])));
    }

    #[TestDox('o nome do papel mora na constante e não casa com o texto do Master (busca por LIKE entre aspas)')]
    public function testNomeDoPapel(): void
    {
        self::assertSame('ROLE_MASTER_MED', RegraDosMasters::PAPEL_MASTER_MED);
        self::assertStringNotContainsString('"' . RegraDosMasters::PAPEL_MASTER . '"', json_encode([RegraDosMasters::PAPEL_MASTER_MED], JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('"' . RegraDosMasters::PAPEL_MASTER_PRIMARIO . '"', json_encode([RegraDosMasters::PAPEL_MASTER_MED], JSON_THROW_ON_ERROR));
    }
}
