<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RecursosDoSistema;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Service\PermissionChecker;

/**
 * As funções do Ponto que se ligam e desligam em duas camadas (spec docs/specs/ponto-desenho-0811.md, P95 e seção 7):
 * "Global" (o Master, para todos os escritórios, em `recurso_estado`) e "Escritório" (o administrador do ponto, só
 * no seu escritório, em `ponto_config_escritorio`). A função vale quando as duas estão ligadas; o Global desligado
 * trava a do escritório. Chave sem registro em qualquer das camadas vale ligada (P96), menos a assinatura com selfie
 * (M16.1), que nasce desligada no escritório.
 *
 * A geolocalização (E7), a tela cheia, os sons e o lembrete de saída (E8), o comprovante em imagem (E15), os alertas
 * de intervalo (E11), o aceite mensal da folha (E16) e o reconhecimento facial (M19.1) têm a camada Escritório: as
 * outras chaves entram nas etapas das suas funções (E18), para ninguém ligar função que ainda não existe.
 */
final class FuncoesDoPonto
{
    public const GEO = 'ponto-geo';
    public const COMPROVANTE = 'ponto-comprovante';
    public const ACEITE = 'ponto-aceite';

    /** Alertas de intervalo (E11, P21): a janela "Antes de registrar" e o aviso do intervalo no cartão. */
    public const ALERTAS = 'ponto-alertas';
    /** A validação em tela cheia (P79). Desligada, o resultado da batida vira aviso flutuante (P80). */
    public const ANIMACAO = 'ponto-animacao';
    /** Os sons de confirmação e de erro (P81). Desligada, some o botão de som e nada toca. */
    public const SONS = 'ponto-sons';
    /** O lembrete de saída (P83). Desligada, some "Saída prevista" e não há aviso, som nem notificação do lembrete. */
    public const LEMBRETE = 'ponto-lembrete';
    /**
     * O reconhecimento facial na batida (M19.1, spec facial-sem-fornecedor-m19-1). A camada Global nasce desligada
     * (`recurso_estado`, migration Version20261201200000) até a medição; as opções do escritório ("Uso da facial",
     * "Guardar foto", "Guardar fotos por") moram no mapa do {@see ConfiguracaoDoPonto}.
     */
    public const FACIAL = 'ponto-facial';
    /**
     * Assinatura da folha com selfie e localização (spec ponto-folha-code128-e-selfie, M16.1, §3; desenho de 01/12, L438).
     * Nasce DESLIGADA no escritório (L445), ao contrário das outras ({@see ConfiguracaoDoPonto::NASCEM_DESLIGADAS}); quem
     * decide se a assinatura pede selfie é {@see AssinaturaComSelfie}.
     */
    public const ASSINATURA_COM_SELFIE = 'ponto-assinatura-selfie';

    /** Quem decide a camada Escritório: a permissão de gerir o ponto, além do primário e do Master (P67; P58 não). */
    public const PERMISSAO_DE_CONFIGURAR = 'admin.ponto.manage';

    /**
     * As funções com a chave "Escritório", na ordem da aba Configurações. Título, ícone e ajuda da aba vêm do desenho
     * (`FEATS`, L414 a L423); o rótulo do Master ("Ponto: geolocalização") mora no CatalogoDeRecursos.
     *
     * @var array<string, array{titulo: string, icone: string, ajuda: string}>
     */
    public const COM_CAMADA_ESCRITORIO = [
        self::ANIMACAO => [
            'titulo' => 'Validação em tela cheia',
            'icone'  => 'bi-clock-history',
            'ajuda'  => 'Relógio completando a volta e confirmação ocupando toda a tela.',
        ],
        self::SONS => [
            'titulo' => 'Sons de confirmação e erro',
            'icone'  => 'bi-volume-up',
            'ajuda'  => 'Plim no registro e alerta diferente quando o ponto falha.',
        ],
        self::COMPROVANTE => [
            'titulo' => 'Comprovante em imagem',
            'icone'  => 'bi-receipt',
            'ajuda'  => "Imagem em alta definição com código de validação, QR Code, marca d'água e padrões de segurança.",
        ],
        self::GEO => [
            'titulo' => 'Geolocalização',
            'icone'  => 'bi-geo-alt',
            'ajuda'  => 'Exige que o registro seja feito dentro do raio de uma sede.',
        ],
        self::FACIAL => [
            'titulo' => 'Reconhecimento facial',
            'icone'  => 'bi-person-bounding-box',
            'ajuda'  => 'Confirma a identidade pela câmera, com cadastro e autorização prévios.',
        ],
        self::LEMBRETE => [
            'titulo' => 'Lembrete de saída',
            'icone'  => 'bi-bell',
            'ajuda'  => 'Avisa quando passar do horário previsto e a saída não foi registrada.',
        ],
        self::ALERTAS => [
            'titulo' => 'Alertas de intervalo',
            'icone'  => 'bi-exclamation-triangle',
            'ajuda'  => 'Avisa antes da batida sobre intervalo, interjornada e descanso semanal.',
        ],
        self::ACEITE => [
            'titulo' => 'Aceite mensal da folha',
            'icone'  => 'bi-pen',
            'ajuda'  => 'O colaborador confirma ou registra ressalva na folha fechada.',
        ],
        self::ASSINATURA_COM_SELFIE => [
            'titulo' => 'Assinatura da folha com selfie e localização',
            'icone'  => 'bi-camera',
            'ajuda'  => 'Para assinar a folha, o colaborador tira uma selfie e registra a localização. Vale como padrão do escritório; em Colaboradores dá para ligar ou desligar por pessoa.',
        ],
    ];

    /** A chave do título da função no catálogo `ponto_servidor`; função fora de {@see self::COM_CAMADA_ESCRITORIO} é erro de programação. */
    public static function chaveDoTitulo(string $funcao): string
    {
        return self::chaveBase($funcao) . '.titulo';
    }

    /** A chave da ajuda da função no catálogo `ponto_servidor`. */
    public static function chaveDaAjuda(string $funcao): string
    {
        return self::chaveBase($funcao) . '.ajuda';
    }

    private static function chaveBase(string $funcao): string
    {
        if (!isset(self::COM_CAMADA_ESCRITORIO[$funcao])) {
            throw new \LogicException(sprintf('Função do Ponto sem texto no catálogo: "%s".', $funcao));
        }

        return 'ponto_servidor.rotulo.funcao.' . substr($funcao, \strlen('ponto-'));
    }

    public function __construct(
        private readonly RecursosDoSistema $recursos,
        private readonly ConfiguracaoDoPontoRepository $configuracoes,
        private readonly PermissionChecker $permissoes,
    ) {
    }

    /** O valor efetivo da função no escritório: Global E Escritório. */
    public function vale(string $chave, Tenant $tenant): bool
    {
        return $this->liberadaPeloMaster($chave) && $this->ligadaNoEscritorio($chave, $tenant);
    }

    /** A camada Global: o Master liberou a função para todos os escritórios. */
    public function liberadaPeloMaster(string $chave): bool
    {
        return $this->recursos->estaAtivo($chave);
    }

    /**
     * A camada Escritório, sem olhar o Global. Sem linha ou sem a chave no mapa, o padrão da chave: ligada, menos as
     * de {@see ConfiguracaoDoPonto::NASCEM_DESLIGADAS}.
     */
    public function ligadaNoEscritorio(string $chave, Tenant $tenant): bool
    {
        return $this->configuracoes->doTenant($tenant)?->estaLigada($chave) ?? ConfiguracaoDoPonto::padraoDa($chave);
    }

    public function temCamadaEscritorio(string $chave): bool
    {
        return array_key_exists($chave, self::COM_CAMADA_ESCRITORIO);
    }

    /** Pode mexer na camada Escritório deste escritório (e ver a aba Configurações)? */
    public function podeConfigurar(User $quem, Tenant $tenant): bool
    {
        return $this->permissoes->canAdminister($quem, $tenant, self::PERMISSAO_DE_CONFIGURAR);
    }
}
