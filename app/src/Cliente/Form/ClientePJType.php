<?php

namespace App\Cliente\Form;

use App\Cliente\Entity\ClientePJ;
use Symfony\Component\Form\AbstractType;
use App\Validator\Cpf;
use App\Validator\Cnpj;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ClientePJType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // O que o cliente já tinha gravado: documento antigo e não mexido não trava a edição dos outros campos.
        $inicial = $builder->getData();
        $builder
            // Dados da empresa
            ->add('razaoSocial', TextType::class, [
                'label' => 'Razão Social',
            ])
            ->add('nomeFantasia', TextType::class, [
                'label' => 'Nome Fantasia',
                'required' => false,
            ])
            ->add('cnpj', TextType::class, [
                'label' => 'CNPJ',
                'attr' => ['maxlength' => 18, 'autocapitalize' => 'characters', 'spellcheck' => 'false', 'placeholder' => 'Números ou letras'],
                'constraints' => [new Cnpj(inicial: $inicial?->getCnpj(), message: 'CNPJ inválido. Confira os números.')],
            ])
            ->add('inscricaoEstadual', TextType::class, [
                'label' => 'Inscrição Estadual',
                'required' => false,
            ])
            ->add('inscricaoMunicipal', TextType::class, [
                'label' => 'Inscrição Municipal',
                'required' => false,
            ])

            // Endereço
            ->add('cep', TextType::class, [
                'label' => 'CEP',
            ])
            ->add('endereco', TextType::class, [
                'label' => 'Endereço',
            ])
            ->add('complemento', TextType::class, [
                'label' => 'Complemento',
                'required' => false,
            ])
            ->add('cidade', TextType::class, [
                'label' => 'Cidade',
            ])
            ->add('estado', TextType::class, [
                'label' => 'Estado (UF)',
            ])
            ->add('enderecSede', TextType::class, [
                'label' => 'Endereço da Sede',
            ])

            // Representante Legal
            ->add('representanteLegal', TextType::class, [
                'label' => 'Nome do Representante Legal',
            ])
            ->add('representanteCpf', TextType::class, [
                'label' => 'CPF do Representante',
                'constraints' => [new Cpf(inicial: $inicial?->getRepresentanteCpf())],
            ])
            ->add('representanteRg', TextType::class, [
                'label' => 'RG do Representante',
            ])
            ->add('representanteCargo', TextType::class, [
                'label' => 'Cargo do Representante',
            ])

            // Contato
            ->add('telefoneCelular', TelType::class, [
                'label' => 'Celular',
                'required' => false,
            ])
            ->add('telefoneFixo', TelType::class, [
                'label' => 'Telefone Fixo',
                'required' => false,
            ])
            ->add('email', EmailType::class, [
                'label' => 'E-mail',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ClientePJ::class,
        ]);
    }
}
