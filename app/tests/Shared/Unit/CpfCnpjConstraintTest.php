<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Profile\DTO\DadosPessoaisInput;
use App\Validator\Cnpj;
use App\Validator\CnpjValidator;
use App\Validator\Cpf;
use App\Validator\CpfValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[CoversClass(Cpf::class)]
#[CoversClass(CpfValidator::class)]
#[CoversClass(Cnpj::class)]
#[CoversClass(CnpjValidator::class)]
#[CoversClass(DadosPessoaisInput::class)]
final class CpfCnpjConstraintTest extends TestCase
{
    private function validador(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    }

    #[TestDox('CPF: válido e vazio passam; dígito errado recusa com a mensagem em português')]
    public function testCpf(): void
    {
        $v = $this->validador();
        self::assertCount(0, $v->validate('529.982.247-25', new Cpf()));
        self::assertCount(0, $v->validate('', new Cpf()));
        self::assertCount(0, $v->validate(null, new Cpf()));
        $erros = $v->validate('529.982.247-35', new Cpf());
        self::assertCount(1, $erros);
        self::assertSame('CPF inválido. Confira os números.', $erros[0]->getMessage());
    }

    #[TestDox('CPF antigo e inválido, igual ao que já estava gravado, não trava; alterado volta a valer')]
    public function testCpfInicial(): void
    {
        $v = $this->validador();
        self::assertCount(0, $v->validate('529.982.247-35', new Cpf(inicial: '52998224735')));
        self::assertCount(1, $v->validate('529.982.247-36', new Cpf(inicial: '52998224735')));
    }

    #[TestDox('CNPJ: numérico e alfanumérico válidos passam; dígito errado recusa; inicial não trava')]
    public function testCnpj(): void
    {
        $v = $this->validador();
        self::assertCount(0, $v->validate('11.222.333/0001-81', new Cnpj()));
        self::assertCount(0, $v->validate('12.ABC.345/01DE-35', new Cnpj()));
        self::assertCount(0, $v->validate('', new Cnpj()));
        self::assertCount(1, $v->validate('11.222.333/0001-82', new Cnpj()));
        self::assertCount(1, $v->validate('12.ABC.345/01DE-36', new Cnpj(message: 'CNPJ inválido. Confira os números.')));
        self::assertCount(0, $v->validate('11.222.333/0001-82', new Cnpj(inicial: '11222333000182')));
    }

    #[TestDox('Perfil: CPF com dígito errado recusa; o mesmo número que já estava gravado não trava')]
    public function testPerfil(): void
    {
        $v = $this->validador();
        $input = new DadosPessoaisInput();
        $input->nomeCompleto = 'Pessoa Teste';
        $input->cpf = '52998224735';
        $erros = $v->validate($input);
        self::assertCount(1, $erros);
        self::assertSame('CPF inválido. Confira os números.', $erros[0]->getMessage());

        $input->cpfInicial = '529.982.247-35';
        self::assertCount(0, $v->validate($input));

        $input->cpfInicial = null;
        $input->cpf = '52998224725';
        self::assertCount(0, $v->validate($input));
    }

    #[TestDox('Perfil: CNPJ com letras e só com números valem; dígito errado recusa e o já gravado não trava')]
    public function testCnpjDoPerfil(): void
    {
        $v = $this->validador();
        $input = new DadosPessoaisInput();
        $input->nomeCompleto = 'Pessoa Teste';
        foreach (['12.ABC.345/01DE-35', '12abc34501de35', '11.222.333/0001-81'] as $valido) {
            $input->cnpj = $valido;
            self::assertCount(0, $v->validate($input), $valido);
        }
        foreach (['12.ABC.345/01DE-36', '11.222.333/0001-82'] as $errado) {
            $input->cnpj = $errado;
            $erros = $v->validate($input);
            self::assertCount(1, $erros, $errado);
            self::assertSame('CNPJ inválido. Confira os números.', $erros[0]->getMessage());
        }

        $input->cnpj = '12.ABC.345/01DE-36';
        $input->cnpjInicial = '12ABC34501DE36';
        self::assertCount(0, $v->validate($input));
        $input->cnpjInicial = '12XYZ34501DE36';
        self::assertCount(1, $v->validate($input), 'só as letras mudaram: confere de novo');
    }
}
