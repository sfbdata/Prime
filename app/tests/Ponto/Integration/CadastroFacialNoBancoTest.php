<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * O cadastro facial no banco (M19.1): o template binário (BYTEA) vai e volta inteiro e abre no cofre; a consulta é
 * sempre da pessoa no escritório; uma linha por pessoa e escritório; a recusa nunca guarda template (CHECK).
 */
#[Group('ponto')]
#[CoversClass(CadastroFacialDoPontoRepository::class)]
#[CoversClass(CadastroFacialDoPonto::class)]
final class CadastroFacialNoBancoTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CadastroFacialDoPontoRepository $cadastros;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->cadastros = static::getContainer()->get(CadastroFacialDoPontoRepository::class);
    }

    #[TestDox('O template cifrado (binário, com NUL) grava no BYTEA, volta igual depois de limpar o EntityManager e abre no cofre')]
    public function testTemplateIdaEVoltaNoBanco(): void
    {
        [$escritorio, $pessoa] = [$this->escritorio(), $this->pessoa()];
        $cofre = new CofreDoTemplateFacial(bin2hex(random_bytes(32)));
        $vetor = array_map(static fn (int $i): float => sin($i) / 2, range(0, 127));
        $cadastro = CadastroFacialDoPonto::autorizado($escritorio, $pessoa, 1, '10.0.0.1', 'Firefox', new \DateTimeImmutable('2026-12-01 09:00:00'));
        $cadastro->gravarTemplate($cifrado = $cofre->cifrar($vetor, $escritorio, $pessoa), 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->cadastros->salvar($cadastro, flush: true);
        $this->em->clear();

        $lido = $this->cadastros->daPessoa($this->em->getReference(Tenant::class, $escritorio->getId()), $this->em->getReference(User::class, $pessoa->getId()));

        self::assertNotNull($lido);
        self::assertSame($cifrado, $lido->templateCifrado());
        self::assertSame([1, 'sface_2021dec', '10.0.0.1'], [$lido->getVersaoChave(), $lido->getVersaoModelo(), $lido->getIp()]);
        self::assertCount(128, $cofre->decifrar((string) $lido->templateCifrado(), $lido->getTenant() ?? new Tenant(), $lido->getUser()));
    }

    #[TestDox('A consulta é da pessoa no escritório: a mesma pessoa em outro escritório e outra pessoa no mesmo não aparecem')]
    public function testConsultaDaPessoaNoEscritorio(): void
    {
        [$a, $b] = [$this->escritorio(), $this->escritorio()];
        [$ana, $bruno] = [$this->pessoa(), $this->pessoa()];
        $this->cadastros->salvar(CadastroFacialDoPonto::autorizado($a, $ana, 1, null, null, new \DateTimeImmutable()), flush: true);

        self::assertNotNull($this->cadastros->daPessoa($a, $ana));
        self::assertNull($this->cadastros->daPessoa($b, $ana));
        self::assertNull($this->cadastros->daPessoa($a, $bruno));

        $this->em->getConnection()->beginTransaction();
        try {
            self::assertNotNull($this->cadastros->daPessoaTravado($a, $ana));
            self::assertNull($this->cadastros->daPessoaTravado($b, $ana));
        } finally {
            $this->em->getConnection()->rollBack();
        }
    }

    #[TestDox('Uma linha por pessoa e escritório (constraint nomeada)')]
    public function testUmaLinhaPorPessoa(): void
    {
        [$escritorio, $pessoa] = [$this->escritorio(), $this->pessoa()];
        $this->cadastros->salvar(CadastroFacialDoPonto::autorizado($escritorio, $pessoa, 1, null, null, new \DateTimeImmutable()), flush: true);

        try {
            $this->em->getConnection()->executeStatement(
                "INSERT INTO ponto_cadastro_facial (situacao, versao_texto_aceite, decidido_em, tenant_id, user_id) VALUES ('recusado', 1, NOW(), ?, ?)",
                [$escritorio->getId(), $pessoa->getId()],
            );
            self::fail('duas linhas para a mesma pessoa no mesmo escritório');
        } catch (UniqueConstraintViolationException $e) {
            self::assertStringContainsString('uniq_ponto_cadastro_facial_pessoa', $e->getMessage());
        }
    }

    #[TestDox('O banco recusa template numa recusa e situação fora das duas')]
    public function testChecksDoBanco(): void
    {
        [$escritorio, $pessoa] = [$this->escritorio(), $this->pessoa()];
        $casos = [
            'chk_ponto_cadastro_facial_recusa_sem_template' => "('recusado', '\\x01'::bytea)",
            'chk_ponto_cadastro_facial_situacao' => "('pendente', NULL)",
        ];
        foreach ($casos as $constraint => $valores) {
            $this->em->getConnection()->executeStatement('SAVEPOINT chk');
            try {
                $this->em->getConnection()->executeStatement(
                    "INSERT INTO ponto_cadastro_facial (situacao, template_cifrado, versao_texto_aceite, decidido_em, tenant_id, user_id) SELECT v.s, v.t::bytea, 1, NOW(), ?, ? FROM (VALUES {$valores}) AS v(s, t)",
                    [$escritorio->getId(), $pessoa->getId()],
                );
                self::fail('o banco aceitou: ' . $constraint);
            } catch (DriverException $e) {
                self::assertStringContainsString($constraint, $e->getMessage());
                $this->em->getConnection()->executeStatement('ROLLBACK TO SAVEPOINT chk');
            }
        }
    }

    private function escritorio(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório facial ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function pessoa(): User
    {
        $pessoa = new User();
        $pessoa->setEmail('facial_' . uniqid('', true) . '@test.com');
        $pessoa->setFullName('Pessoa facial');
        $pessoa->setRoles(['ROLE_USER']);
        $pessoa->setIsActive(true);
        $pessoa->setPassword('x');
        $this->em->persist($pessoa);
        $this->em->flush();

        return $pessoa;
    }
}
