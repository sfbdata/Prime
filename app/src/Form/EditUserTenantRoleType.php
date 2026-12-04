<?php

namespace App\Form;

use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Cargo;
use App\Entity\Tenant\Lotacao;
use App\Entity\Tenant\TenantRole;
use App\Profile\Enum\VinculoColaborador;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class EditUserTenantRoleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('codigoFuncionario', TextType::class, [
                'label'    => 'Código do colaborador',
                'required' => false,
                'attr'     => ['maxlength' => 20, 'class' => 'form-control'],
            ])
            ->add('tenantRole', EntityType::class, [
                'class'        => TenantRole::class,
                'label'        => 'Perfil',
                'choices'      => $options['tenant_roles'],
                'choice_label' => 'nomeExibido',
                'placeholder'  => 'Selecione um perfil',
                'required'     => true,
                'attr'         => ['class' => 'form-select'],
            ])
            ->add('cargo', EntityType::class, [
                'class'        => Cargo::class,
                'label'        => 'Cargo',
                'choices'      => $options['tenant_cargos'],
                'choice_label' => 'nome',
                'placeholder'  => 'Nenhum',
                'required'     => false,
                'attr'         => ['class' => 'form-select'],
            ])
            ->add('lotacao', EntityType::class, [
                'class'        => Lotacao::class,
                'label'        => 'Lotação',
                'choices'      => $options['tenant_lotacoes'],
                'choice_label' => 'nome',
                'placeholder'  => 'Nenhuma',
                'required'     => false,
                'attr'         => ['class' => 'form-select'],
            ])
            ->add('dataAdmissao', DateType::class, [
                'label'    => 'Data de admissão',
                'required' => false,
                'mapped'   => false,
                'widget'   => 'single_text',
                'html5'    => true,
                'input'    => 'datetime_immutable',
                'data'     => $options['data_admissao'],
                'attr'     => ['class' => 'form-control'],
            ])
            ->add('newPassword', RepeatedType::class, [
                'type'            => PasswordType::class,
                'mapped'          => false,
                'required'        => false,
                'invalid_message' => 'As senhas não coincidem.',
                'first_options'   => ['label' => 'Nova senha'],
                'second_options'  => ['label' => 'Confirmar nova senha'],
            ]);

        $this->adicionarContrato($builder, $options);
        $this->adicionarOpcionais($builder, $options);
    }

    /**
     * Tipo de vínculo, início do contrato e CNPJ ao lado da admissão (decisão do dono, 04/12/2026: quem altera é o RH e
     * os administradores, pela ficha). A tela só mostra e só envia o que cabe ao tipo escolhido; o resto não é gravado.
     *
     * @param array<string, mixed> $options
     */
    private function adicionarContrato(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('tipoVinculo', EnumType::class, [
                'class'        => VinculoColaborador::class,
                'label'        => 'Tipo de vínculo',
                'choice_label' => static fn (VinculoColaborador $tipo): string => $tipo->rotulo(),
                'placeholder'  => false,
                'required'     => false,
                'mapped'       => false,
                'data'         => $options['tipo_vinculo'],
                'attr'         => ['class' => 'form-select'],
            ])
            ->add('contratoInicio', DateType::class, [
                'label'    => 'Início do contrato',
                'required' => false,
                'mapped'   => false,
                'widget'   => 'single_text',
                'html5'    => true,
                'input'    => 'datetime_immutable',
                'data'     => $options['contrato_inicio'],
                'attr'     => ['class' => 'form-control'],
            ])
            ->add('cnpj', TextType::class, [
                'label'    => 'CNPJ',
                'required' => false,
                'mapped'   => false,
                'data'     => $options['cnpj'],
                'attr'     => ['maxlength' => 18, 'class' => 'form-control', 'placeholder' => 'Números ou letras'],
            ]);
    }

    /** @param array<string, mixed> $options */
    private function adicionarOpcionais(FormBuilderInterface $builder, array $options): void
    {
        if ($options['pede_senha_atual'] === true) {
            $this->adicionarSenhaAtual($builder);
        }

        if ($options['pode_marcar_controladoria'] === true) {
            $this->adicionarControladoria($builder);
        }
    }

    /** Na própria ficha: a própria senha só troca com a atual (TrocarSenhaPelaFichaUseCase). */
    private function adicionarSenhaAtual(FormBuilderInterface $builder): void
    {
        $builder->add('senhaAtual', PasswordType::class, [
            'label'    => 'Senha atual',
            'mapped'   => false,
            'required' => false,
            'attr'     => ['autocomplete' => 'current-password'],
        ]);
    }

    /**
     * Spec relatorio-processos-controladoria, D1 e revisão de permissão: só o Master ou um primário
     * marca quem é Controladoria. Para os demais o campo nem existe no form (o POST forjado é ignorado).
     */
    private function adicionarControladoria(FormBuilderInterface $builder): void
    {
        $builder->add('controladoria', CheckboxType::class, [
            'label'    => 'Controladoria',
            'required' => false,
            'help'     => 'Recebe o relatório mensal de pastas sem processo e a cópia dos avisos à Controladoria. Para abrir o relatório, a pessoa precisa do módulo Expediente.',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'      => UserTenant::class,
            'tenant_roles'    => [],
            'tenant_cargos'   => [],
            'tenant_lotacoes' => [],
            'data_admissao'   => null,
            'tipo_vinculo'    => VinculoColaborador::Clt,
            'contrato_inicio' => null,
            'cnpj'            => null,
            'pode_marcar_controladoria' => false,
            'pede_senha_atual' => false, // só na própria ficha: trocar a própria senha exige a atual
        ]);

        $resolver->setAllowedTypes('tenant_roles',    ['array']);
        $resolver->setAllowedTypes('tenant_cargos',   ['array']);
        $resolver->setAllowedTypes('tenant_lotacoes', ['array']);
        $resolver->setAllowedTypes('data_admissao',   ['null', \DateTimeInterface::class]);
        $resolver->setAllowedTypes('tipo_vinculo', VinculoColaborador::class);
        $resolver->setAllowedTypes('contrato_inicio', ['null', \DateTimeInterface::class]);
        $resolver->setAllowedTypes('cnpj', ['null', 'string']);
        $resolver->setAllowedTypes('pode_marcar_controladoria', 'bool');
        $resolver->setAllowedTypes('pede_senha_atual', 'bool');
    }
}
