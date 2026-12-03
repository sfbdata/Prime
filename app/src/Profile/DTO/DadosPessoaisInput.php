<?php

declare(strict_types=1);

namespace App\Profile\DTO;

use App\Profile\Enum\Atuacao;
use App\Profile\Enum\Genero;
use App\Profile\Enum\VinculoColaborador;
use App\Profile\Service\ChavePix;
use App\Shared\Service\DigitoVerificador;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Modal "Editar informações" do Meu Perfil (desenho "07 - Meu Perfil", VS 18.10.26, ED.info).
 * O vínculo só vale para quem pode alterá-lo (o UseCase decide); as datas do contrato e o CNPJ
 * valem conforme o vínculo escolhido. Spec: docs/specs/meu-perfil-pagina.md §2.
 */
final class DadosPessoaisInput
{
    #[Assert\NotBlank(message: 'Informe o nome completo.')]
    #[Assert\Length(max: 255)]
    public ?string $nomeCompleto = null;

    #[Assert\Length(max: 255, maxMessage: 'A frase do perfil pode ter até {{ limit }} caracteres.')]
    public ?string $status = null;

    #[Assert\Length(max: 20, maxMessage: 'Telefone inválido.')]
    #[Assert\Regex(pattern: '/^[\d\s()+\-.]*$/', message: 'Telefone inválido.')]
    public ?string $telefone = null;

    /** Desenho 07 (`pixRecomp`): onde a pessoa recebe recompensas de indicação; vazio vale. */
    #[Assert\Length(max: ChavePix::TAMANHO_MAXIMO, maxMessage: 'Informe uma chave PIX válida: CPF, CNPJ, e-mail, celular ou chave aleatória.')]
    #[Assert\Callback(callback: [self::class, 'validarChavePix'], groups: ['perfil'])]
    public ?string $chavePixRecompensa = null;

    #[Assert\Length(max: 14, maxMessage: 'CPF inválido.')]
    public ?string $cpf = null;

    public ?\DateTimeInterface $dataNascimento = null;

    /** Desenho 05 de 21/10 (filtros): declarado pela pessoa; nulo = não preenchido. */
    public ?Genero $genero = null;

    public ?Atuacao $atuacao = null;

    public ?VinculoColaborador $vinculo = null;

    #[Assert\Length(max: 20)]
    public ?string $ctps = null;

    #[Assert\Length(max: 20)]
    public ?string $serie = null;

    public ?\DateTimeInterface $dataAdmissao = null;

    public ?\DateTimeInterface $contratoInicio = null;

    #[Assert\Length(max: 18, maxMessage: 'CNPJ inválido.')]
    public ?string $cnpj = null;

    /** CPF e CNPJ como estavam gravados ao abrir o modal: número antigo errado e não mexido não trava o resto. */
    public ?string $cpfInicial = null;
    public ?string $cnpjInicial = null;

    /** Modal aberto com o que já está gravado. */
    public static function dePerfil(PerfilOutput $perfil): self
    {
        $input                 = new self();
        $input->nomeCompleto   = $perfil->nomeExibido;
        $input->status         = $perfil->status;
        $input->telefone       = $perfil->telefone;
        $input->chavePixRecompensa = $perfil->chavePixRecompensa;
        $input->cpf            = $perfil->cpf;
        $input->dataNascimento = $perfil->dataNascimento;
        // O legado `nao_informado` (D1 da spec genero-no-cadastro) abre como vazio: não é mais uma opção.
        $input->genero         = $perfil->genero?->preenchido() === true ? $perfil->genero : null;
        $input->atuacao        = $perfil->atuacao;
        $input->vinculo        = $perfil->vinculo;
        $input->ctps           = $perfil->ctps;
        $input->serie          = $perfil->serie;
        $input->dataAdmissao   = $perfil->dataAdmissao;
        $input->contratoInicio = $perfil->contratoInicio;
        $input->cnpj           = $perfil->cnpj;
        $input->cpfInicial     = $perfil->cpf;
        $input->cnpjInicial    = $perfil->cnpj;

        return $input;
    }

    public static function validarChavePix(?string $chave, \Symfony\Component\Validator\Context\ExecutionContextInterface $contexto): void
    {
        if (trim((string) $chave) !== '' && !ChavePix::valida((string) $chave)) {
            $contexto->buildViolation('Informe uma chave PIX válida: CPF, CNPJ, e-mail, celular ou chave aleatória.')->addViolation();
        }
    }

    /**
     * CPF e CNPJ em qualquer tela que use estes dados (modal do perfil e ficha do colaborador): confere tamanho e dígito
     * verificador só do que foi preenchido ou alterado agora.
     */
    #[Assert\Callback]
    public function validarDocumentos(\Symfony\Component\Validator\Context\ExecutionContextInterface $contexto): void
    {
        $cpf = DigitoVerificador::digitos($this->cpf);
        if ($cpf !== '' && $cpf !== DigitoVerificador::digitos($this->cpfInicial) && !DigitoVerificador::cpfValido($cpf)) {
            $mensagem = \strlen($cpf) === 11 ? 'CPF inválido. Confira os números.' : 'O CPF precisa ter 11 números.';
            $contexto->buildViolation($mensagem)->atPath('cpf')->addViolation();
        }
        // O CNPJ novo tem letras: elas contam na conferência e na comparação com o que já estava gravado.
        $cnpj = DigitoVerificador::cnpjSemMascara($this->cnpj);
        if ($cnpj !== '' && $cnpj !== DigitoVerificador::cnpjSemMascara($this->cnpjInicial) && !DigitoVerificador::cnpjValido($cnpj)) {
            $mensagem = \strlen($cnpj) === 14 ? 'CNPJ inválido. Confira os números.' : 'O CNPJ precisa ter 14 números (ou letras e números, no formato novo).';
            $contexto->buildViolation($mensagem)->atPath('cnpj')->addViolation();
        }
    }
}
