<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use App\EventListener\TenantContextValidatorListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Sem escritório na sessão o filtro de tenant fica desligado e cada ação cuida do isolamento sozinha.
 * Por isso o conjunto de controllers cujas rotas passam sem escritório (`_sem_escritorio`) e o conjunto de
 * rotas ignoradas pelo validador são uma lista aceita aqui: incluir um controller novo nessas listas exige
 * decidir de propósito (e conferir o filtro por escritório dentro da ação) e atualizar este teste.
 */
#[CoversClass(TenantContextValidatorListener::class)]
final class RotasSemEscritorioListadasArquiteturaTest extends KernelTestCase
{
    /** Controllers com rotas `_sem_escritorio` aceitos hoje. */
    private const CONTROLLERS_SEM_ESCRITORIO_ACEITOS = [
        'App\TrabalhoExterno\Controller\CampanhaController',
        'App\TrabalhoExterno\Controller\CandidaturasController',
        'App\TrabalhoExterno\Controller\ConvitesDaDemandaController',
        'App\TrabalhoExterno\Controller\CurriculosController',
        'App\TrabalhoExterno\Controller\DemandaExternaController',
        'App\TrabalhoExterno\Controller\EngajamentoController',
        'App\TrabalhoExterno\Controller\TermosController',
        'App\TrabalhoExterno\Controller\TrabalhoExternoController',
        'App\TrabalhoExterno\Controller\VagasController',
        'App\TrabalhoExterno\Controller\WhatsappDaDemandaController',
    ];

    #[TestDox('Os controllers com rotas liberadas sem escritório são os da lista aceita')]
    public function testControllersSemEscritorioSaoOsDaListaAceita(): void
    {
        $encontrados = [];
        foreach (self::rotas() as $rota) {
            if ($rota->getDefault(TenantContextValidatorListener::ATRIBUTO_SEM_ESCRITORIO) !== true) {
                continue;
            }
            $encontrados[explode('::', (string) $rota->getDefault('_controller'))[0]] = true;
        }
        $encontrados = array_keys($encontrados);
        sort($encontrados);

        $aceitos = self::CONTROLLERS_SEM_ESCRITORIO_ACEITOS;
        sort($aceitos);

        self::assertSame(
            $aceitos,
            $encontrados,
            'Controller novo (ou removido) com rotas _sem_escritorio: confira o filtro por escritório em cada ação e atualize a lista',
        );
    }

    #[TestDox('As rotas ignoradas pelo validador de escritório são as da lista aceita')]
    public function testRotasIgnoradasSaoAsDaListaAceita(): void
    {
        $valor = (new \ReflectionClassConstant(TenantContextValidatorListener::class, 'ROTAS_IGNORADAS'))->getValue();
        $ignoradas = is_array($valor) ? array_values(array_map('strval', $valor)) : [];
        sort($ignoradas);

        $aceitas = self::ROTAS_IGNORADAS_ACEITAS;
        sort($aceitas);

        self::assertSame(
            $aceitas,
            $ignoradas,
            'Rota nova em ROTAS_IGNORADAS: confira que a ação filtra por token ou por id já autorizado e atualize a lista',
        );
    }

    /** Rotas ignoradas aceitas hoje (a mesma lista do validador, com o motivo escrito lá). */
    private const ROTAS_IGNORADAS_ACEITAS = [
        'app_login',
        'app_login_google',
        'app_login_google_volta',
        'app_login_facebook',
        'app_login_facebook_volta',
        'auth_cadastro_cupom_conferir',
        'app_logout',
        'tenant_selecionar',
        'escritorio_criar',
        'admin_platform_dashboard',
        'termo_aceite',
        'termo_aceite_registrar',
        'legal_politica_privacidade',
        'legal_politica_privacidade_pdf',
        'trabalho_externo_convite',
        'trabalho_externo_convite_criar_conta',
        'trabalho_externo_convite_aceitar',
        'email_descadastro',
        'comercial_confirmar_endereco',
        'comercial_confirmar_endereco_gravar',
        'comercial_rastreio_abertura',
        'comercial_rastreio_clique',
        'push_compartilhado',
        'push_compartilhado_codigo',
        'push_compartilhado_renovacao',
        'assinatura_eletronica_publica',
        'assinatura_eletronica_publica_codigo',
        'assinatura_eletronica_publica_assinar',
        'assinatura_eletronica_publica_recusa',
        'assinatura_eletronica_publica_arquivo',
        'assinatura_eletronica_publica_logo',
        'assinatura_eletronica_publica_rubrica',
        'assinatura_eletronica_publica_pdf',
        'assinatura_eletronica_publica_invalido',
        'assinatura_eletronica_publica_validar',
        'assinatura_eletronica_publica_validar_codigo',
        'assinatura_eletronica_publica_validar_consulta',
        'voto_assembleia_portal',
        'voto_assembleia_portal_localizar',
        'voto_assembleia_portal_solicitar',
        'voto_assembleia_portal_confirmar',
        'voto_assembleia_portal_reiniciar',
        'voto_assembleia_portal_sair_terminal',
        'voto_assembleia_cedula',
        'voto_assembleia_cedula_votar',
        'voto_assembleia_cedula_comprovante_email',
        'voto_assembleia_cedula_comprovante_pdf',
        'voto_assembleia_cedula_foto',
        'voto_assembleia_cedula_participacao',
        'voto_assembleia_cedula_presenca',
        'trabalho_externo_vagas_publicas',
        'trabalho_externo_vagas_link',
        'trabalho_externo_vagas_alertas',
        'trabalho_externo_vagas_atalho',
        'vagas_publicas_cta',
        'indicacao_janela',
        'indicacao_email',
        'indicacao_canal',
        'validacao_comprovante_ponto',
        'validacao_comprovante_ponto_codigo',
        'validacao_lista_de_presenca',
        'validacao_lista_de_presenca_codigo',
        'publico_whatsapp_validar',
        'publico_whatsapp_validar_consulta',
        'publico_whatsapp_validar_token',
        'publico_whatsapp_pacote',
        'conector_oauth_autorizar',
        'conector_oauth_token',
        'conector_oauth_metadado',
        'conector_mcp',
        'conector_metadado_do_recurso',
        'conector_metadado_do_recurso_raiz',
    ];

    /** @return array<string, \Symfony\Component\Routing\Route> */
    private static function rotas(): array
    {
        /** @var RouterInterface $router */
        $router = static::getContainer()->get('router');

        return $router->getRouteCollection()->all();
    }
}
