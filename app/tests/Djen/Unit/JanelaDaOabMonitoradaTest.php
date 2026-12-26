<?php

declare(strict_types=1);

namespace App\Tests\Djen\Unit;

use App\Djen\Entity\OabMonitorada;
use App\Djen\Repository\OabMonitoradaRepository;
use App\Djen\Service\JanelaDaOabMonitorada;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A regra da janela da OAB (decisão A38): aparece quando o escritório não monitora nenhuma OAB, ou quando a OAB do
 * perfil não está entre as monitoradas; o número compara só os dígitos, sem zeros à esquerda, e a UF sem caixa.
 */
#[CoversClass(JanelaDaOabMonitorada::class)]
final class JanelaDaOabMonitoradaTest extends TestCase
{
    #[TestDox('Escritório sem OAB monitorada e perfil sem OAB: a janela aparece, sem a linha da OAB do perfil')]
    public function testSemNenhumaESemOabNoPerfil(): void
    {
        self::assertSame(['numero' => null, 'uf' => null], $this->janela([])->pedido($this->usuario(null, null), new Tenant()));
    }

    #[TestDox('Escritório sem OAB monitorada e perfil com OAB: a janela aparece com a OAB do perfil')]
    public function testSemNenhumaComOabNoPerfil(): void
    {
        self::assertSame(['numero' => '12345', 'uf' => 'SP'], $this->janela([])->pedido($this->usuario('12.345', ' sp '), new Tenant()));
    }

    #[TestDox('A OAB do perfil já monitorada (mesmo com zero à esquerda, ponto ou UF minúscula): a janela não aparece')]
    public function testOabDoPerfilJaMonitorada(): void
    {
        $janela = $this->janela([$this->oab('99999', 'RJ'), $this->oab('012345', 'sp')]);

        self::assertNull($janela->pedido($this->usuario('12.345', 'SP'), new Tenant()));
    }

    #[TestDox('O escritório monitora outra OAB e a do perfil falta: a janela aparece com a OAB do perfil')]
    public function testOabDoPerfilFaltando(): void
    {
        $janela = $this->janela([$this->oab('12345', 'RJ')]);

        self::assertSame(['numero' => '12345', 'uf' => 'SP'], $janela->pedido($this->usuario('12345', 'SP'), new Tenant()));
    }

    #[TestDox('O escritório já monitora alguma OAB e o perfil não tem OAB (secretaria, estagiário): a janela não aparece')]
    public function testComMonitoradaEPerfilSemOab(): void
    {
        $janela = $this->janela([$this->oab('12345', 'RJ')]);

        self::assertNull($janela->pedido($this->usuario(null, 'SP'), new Tenant()));
        self::assertNull($janela->pedido($this->usuario('123', null), new Tenant()));
        self::assertNull($janela->pedido($this->usuario('-', 'SP'), new Tenant()));
    }

    /** @param OabMonitorada[] $ativas */
    private function janela(array $ativas): JanelaDaOabMonitorada
    {
        $repositorio = $this->createStub(OabMonitoradaRepository::class);
        $repositorio->method('listarAtivasDoTenant')->willReturn($ativas);

        return new JanelaDaOabMonitorada($repositorio);
    }

    private function usuario(?string $numero, ?string $uf): User
    {
        return (new User())->setOabNumero($numero)->setOabUf($uf);
    }

    private function oab(string $numero, string $uf): OabMonitorada
    {
        $oab = new OabMonitorada();
        $oab->setNumero($numero);
        $oab->setUf($uf);

        return $oab;
    }
}
