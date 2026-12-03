<?php

declare(strict_types=1);

namespace App\Tests\Cobranca\Functional;

use App\Cliente\Entity\ClientePF;
use App\Cliente\Entity\ClientePJ;
use App\Cliente\Form\ClientePFType;
use App\Cliente\Form\ClientePJType;
use App\Cobranca\DTO\CriarPessoaVinculadaInput;
use App\Cobranca\DTO\EditarQualificacaoPessoaInput;
use App\Cobranca\Form\CriarPessoaVinculadaType;
use App\Cobranca\Form\EditarQualificacaoPessoaType;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/** Dígito verificador de CPF/CNPJ nos formulários Symfony de Pessoa (Cobrança) e de Cliente (edição). */
final class DocumentoNosFormulariosTest extends KernelTestCase
{
    private function fabrica(): FormFactoryInterface
    {
        return self::getContainer()->get('form.factory');
    }

    /** @return list<string> */
    private function erros(FormInterface $form, string $campo): array
    {
        return array_map(static fn ($e): string => $e->getMessage(), iterator_to_array($form->get($campo)->getErrors()));
    }

    #[TestDox('Pessoa (qualificação): CPF e CNPJ com dígito errado recusam; válidos e vazios passam')]
    public function testQualificacaoDaPessoa(): void
    {
        $input = new EditarQualificacaoPessoaInput();
        $form = $this->fabrica()->create(EditarQualificacaoPessoaType::class, $input, ['csrf_protection' => false]);
        $form->submit(['nome' => 'Pessoa Teste', 'cpf' => '529.982.247-35', 'cnpj' => '11.222.333/0001-82']);
        self::assertSame(['CPF inválido. Confira os números.'], $this->erros($form, 'cpf'));
        self::assertSame(['CNPJ inválido. Confira os números.'], $this->erros($form, 'cnpj'));

        $ok = $this->fabrica()->create(EditarQualificacaoPessoaType::class, new EditarQualificacaoPessoaInput(), ['csrf_protection' => false]);
        $ok->submit(['nome' => 'Pessoa Teste', 'cpf' => '529.982.247-25', 'cnpj' => '12.ABC.345/01DE-35']);
        self::assertSame([], $this->erros($ok, 'cpf'));
        self::assertSame([], $this->erros($ok, 'cnpj'));

        $vazio = $this->fabrica()->create(EditarQualificacaoPessoaType::class, new EditarQualificacaoPessoaInput(), ['csrf_protection' => false]);
        $vazio->submit(['nome' => 'Pessoa Teste', 'cpf' => '', 'cnpj' => '']);
        self::assertSame([], $this->erros($vazio, 'cpf'));
    }

    #[TestDox('Pessoa (qualificação): documento antigo e inválido que não foi mexido não trava a edição')]
    public function testQualificacaoComDocumentoAntigo(): void
    {
        $input = new EditarQualificacaoPessoaInput();
        $input->cpf = '52998224735';
        $form = $this->fabrica()->create(EditarQualificacaoPessoaType::class, $input, ['csrf_protection' => false]);
        $form->submit(['nome' => 'Outro nome', 'cpf' => '529.982.247-35', 'cnpj' => '']);
        self::assertSame([], $this->erros($form, 'cpf'));
    }

    #[TestDox('Pessoa vinculada ao objeto: CPF com dígito errado recusa')]
    public function testPessoaVinculada(): void
    {
        $form = $this->fabrica()->create(CriarPessoaVinculadaType::class, new CriarPessoaVinculadaInput(), ['csrf_protection' => false]);
        $form->submit(['nome' => 'Pessoa Teste', 'tipoVinculo' => 'proprietario', 'cpf' => '52998224735', 'cnpj' => '']);
        self::assertSame(['CPF inválido. Confira os números.'], $this->erros($form, 'cpf'));
    }

    #[TestDox('Cliente PF (edição): CPF errado recusa; o número antigo não mexido não trava')]
    public function testClientePf(): void
    {
        $cliente = (new ClientePF())->setCpf('52998224735');
        $form = $this->fabrica()->create(ClientePFType::class, $cliente, ['csrf_protection' => false]);
        $form->submit(['nomeCompleto' => 'Fulano', 'cpf' => '529.982.247-35']);
        self::assertSame([], $this->erros($form, 'cpf'), 'não mexido');

        $cliente2 = (new ClientePF())->setCpf('52998224725');
        $form2 = $this->fabrica()->create(ClientePFType::class, $cliente2, ['csrf_protection' => false]);
        $form2->submit(['nomeCompleto' => 'Fulano', 'cpf' => '52998224735']);
        self::assertSame(['CPF inválido. Confira os números.'], $this->erros($form2, 'cpf'));
    }

    #[TestDox('Cliente PJ (edição): CNPJ e CPF do representante com dígito errado recusam')]
    public function testClientePj(): void
    {
        $cliente = (new ClientePJ())->setCnpj('11222333000181')->setRepresentanteCpf('52998224725');
        $form = $this->fabrica()->create(ClientePJType::class, $cliente, ['csrf_protection' => false]);
        $form->submit(['razaoSocial' => 'Empresa', 'cnpj' => '11222333000182', 'representanteCpf' => '52998224735']);
        self::assertSame(['CNPJ inválido. Confira os números.'], $this->erros($form, 'cnpj'));
        self::assertSame(['CPF inválido. Confira os números.'], $this->erros($form, 'representanteCpf'));
    }
}
