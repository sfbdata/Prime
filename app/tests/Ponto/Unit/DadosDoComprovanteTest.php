<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\DadosDoComprovante;
use App\Ponto\Entity\RegistroPonto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Os dados que o HMAC sela (E15, D9, P49 e P50): nome inteiro, escritório e CNPJ, data e hora do servidor, tipo, método,
 * local do registro, a marca "sem internet" e NSR. Nunca CPF. O local fica na imagem e fora do texto da validação. A
 * forma canônica é estável: o mesmo dado gera sempre o mesmo texto.
 */
#[Group('ponto')]
#[CoversClass(DadosDoComprovante::class)]
final class DadosDoComprovanteTest extends TestCase
{
    #[TestDox('Da batida: nome inteiro, escritório, CNPJ, hora, tipo, método, local com 5 casas e a precisão, e NSR; sem CPF')]
    public function testDaBatidaComLocalSemCpf(): void
    {
        $dados = DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23');
        $canonico = $dados->canonico();

        self::assertSame(
            '{"formato":1,"codigo":"BJP-ABCD-EFGH-JK23","nsr":42,"escritorio_id":7,"nome":"Maria da Silva Pereira",'
            . '"escritorio":"Escritório Modelo","cnpj":"12345678000190","data_hora":"2026-11-09T08:01:02-03:00",'
            . '"tipo":"entrada","metodo":"sistema","local":"-23.55000, -46.63000 · precisão 12 m","sem_internet":false,'
            . '"trabalho_externo":false}',
            $canonico,
        );
        self::assertStringNotContainsStringIgnoringCase('cpf', $canonico, 'o CPF fica no perfil e nunca entra no selo');
        self::assertStringNotContainsString('Sede Centro', $canonico, 'sem o nome da sede');
        self::assertStringNotContainsString('-23.55', DadosDoComprovante::deCanonico($canonico)->textoDaValidacao(), 'o local fica fora da validação (P50)');
    }

    #[TestDox('Batida com o rosto conferido (M19.1): método facial no selo e "Facial" no comprovante; método fora da lista recusa')]
    public function testMetodoFacial(): void
    {
        $dados = DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23', DadosDoComprovante::METODO_FACIAL);

        self::assertStringContainsString('"metodo":"facial"', $dados->canonico());
        self::assertSame('Facial', DadosDoComprovante::deCanonico($dados->canonico())->nomeDoMetodo());
        self::assertSame('Sistema', DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23')->nomeDoMetodo());

        $this->expectException(\InvalidArgumentException::class);
        DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23', 'biometria');
    }

    #[TestDox('Sem coordenadas (home office ou cerca não exigida): "Geolocalização não exigida"; a fila sem internet vai selada')]
    public function testSemGpsESemInternet(): void
    {
        $batida = $this->batida();
        $batida->setLatitude(null);
        $batida->setLongitude(null);
        $batida->setPrecisaoGps(null);
        $batida->setEnviadaSemInternet(true);

        $dados = DadosDoComprovante::daBatida($batida, 'BJP-ABCD-EFGH-JK23');

        self::assertSame('Geolocalização não exigida', $dados->local);
        self::assertTrue($dados->semInternet);
        self::assertTrue(DadosDoComprovante::deCanonico($dados->canonico())->semInternet);
    }

    #[TestDox('Batida aceita pela rede conhecida (sem coordenadas, com a marca): o local é "Rede do escritório", e volta igual do texto selado')]
    public function testLocalDaBatidaPelaRede(): void
    {
        $batida = $this->batida();
        $batida->setLatitude(null);
        $batida->setLongitude(null);
        $batida->setPrecisaoGps(null);
        $batida->setValidadaPelaRede(true);

        $dados = DadosDoComprovante::daBatida($batida, 'BJP-ABCD-EFGH-JK23');

        self::assertSame('Rede do escritório', $dados->local);
        self::assertSame('Rede do escritório', DadosDoComprovante::deCanonico($dados->canonico())->local);
    }

    #[TestDox('Trabalho externo (E12): vem da marca da batida e volta igual do texto selado')]
    public function testTrabalhoExterno(): void
    {
        self::assertFalse(DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23')->trabalhoExterno);

        $externa = $this->batida()->setTrabalhoExterno(true);
        $dados = DadosDoComprovante::daBatida($externa, 'BJP-ABCD-EFGH-JK23');
        self::assertTrue($dados->trabalhoExterno);
        self::assertTrue(DadosDoComprovante::deCanonico($dados->canonico())->trabalhoExterno);
    }

    #[TestDox('Pessoa sem nome: o nome fica vazio, nunca o e-mail')]
    public function testSemNomeNaoUsaEmail(): void
    {
        $semNome = new User();
        $semNome->setEmail('maria@teste.com');
        $batida = $this->batida();
        $batida->setUser($semNome);

        $dados = DadosDoComprovante::daBatida($batida, 'BJP-ABCD-EFGH-JK23');

        self::assertSame('', $dados->nome);
        self::assertStringNotContainsString('maria@teste.com', $dados->canonico());
    }

    #[TestDox('Forma canônica: ida e volta iguais, e o texto da validação no formato do desenho')]
    public function testIdaEVolta(): void
    {
        $dados = DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23');
        $volta = DadosDoComprovante::deCanonico($dados->canonico());

        self::assertSame($dados->canonico(), $volta->canonico());
        self::assertSame('Entrada de Maria da Silva Pereira em 09/11/2026, 08:01:02, NSR 000000042.', $volta->textoDaValidacao());
        self::assertSame('Sistema', $volta->nomeDoMetodo());
        self::assertSame('12.345.678/0001-90', $volta->cnpjFormatado());
    }

    #[TestDox('Texto fora da forma canônica (chave a mais, faltando, fora de ordem ou outro formato) é recusado')]
    public function testRecusaForaDoFormato(): void
    {
        $canonico = DadosDoComprovante::daBatida($this->batida(), 'BJP-ABCD-EFGH-JK23')->canonico();
        $dados = json_decode($canonico, true);
        $variantes = [
            'não é JSON'  => 'xyz',
            'chave a mais' => json_encode($dados + ['cpf' => '123']),
            'faltando'     => json_encode(array_diff_key($dados, ['nsr' => 0])),
            'fora de ordem' => json_encode(['codigo' => $dados['codigo']] + $dados),
            'outro formato' => json_encode(['formato' => 2] + $dados),
        ];
        foreach ($variantes as $caso => $texto) {
            try {
                DadosDoComprovante::deCanonico((string) $texto);
                self::fail('deveria recusar: ' . $caso);
            } catch (\UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    #[TestDox('Sem NSR não há comprovante (D2: o NSR vem antes)')]
    public function testSemNsrNaoTemComprovante(): void
    {
        $batida = $this->batida();
        $semNsr = new RegistroPonto();
        $semNsr->setUser($batida->getUser());
        $semNsr->setTenant($batida->getTenant());
        $semNsr->setTipo(RegistroPonto::TIPO_ENTRADA);
        $semNsr->setDataHora(new \DateTime());

        $this->expectException(\LogicException::class);
        DadosDoComprovante::daBatida($semNsr, 'BJP-ABCD-EFGH-JK23');
    }

    #[TestDox('CNPJ com letras sai com a máscara e sem perder as letras; o de números continua igual')]
    public function testCnpjFormatadoMantemAsLetras(): void
    {
        $batida = $this->batida();
        self::assertSame('12.345.678/0001-90', DadosDoComprovante::daBatida($batida, 'BJP-ABCD-EFGH-JK23')->cnpjFormatado());

        $batida->getTenant()->setCnpj('12ABC34501DE35');
        self::assertSame('12.ABC.345/01DE-35', DadosDoComprovante::daBatida($batida, 'BJP-ABCD-EFGH-JK23')->cnpjFormatado());
    }

    private function batida(): RegistroPonto
    {
        $pessoa = new User();
        $pessoa->setEmail('maria@teste.com');
        $pessoa->setFullName('Maria da Silva Pereira');
        $escritorio = new Tenant();
        $escritorio->setName('Escritório Modelo');
        $escritorio->setCnpj('12345678000190');
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($escritorio, 7);

        $batida = new RegistroPonto();
        $batida->setUser($pessoa);
        $batida->setTenant($escritorio);
        $batida->setTipo(RegistroPonto::TIPO_ENTRADA);
        $batida->setDataHora(new \DateTime('2026-11-09 08:01:02', new \DateTimeZone('America/Sao_Paulo')));
        $batida->setLatitude('-23.55000000');
        $batida->setLongitude('-46.63000000');
        $batida->setPrecisaoGps('12.40');
        $batida->setSedeNomeSnapshot('Sede Centro');
        $batida->setNsr(42);

        return $batida;
    }
}
