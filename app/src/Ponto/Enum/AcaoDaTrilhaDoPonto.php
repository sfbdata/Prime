<?php

declare(strict_types=1);

namespace App\Ponto\Enum;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Os eventos que entram na trilha de auditoria do Ponto (spec `ponto-desenho-0811.md`, E9). O código é o que a coluna
 * `acao` guarda (e o selo cobre), então um código gravado nunca muda; o rótulo é o texto da coluna "Ação" da aba
 * Auditoria e pode mudar à vontade.
 *
 * Fora da trilha, no `audit_log` como sempre: sede, feriado, limites, prazos, modo facial, foto e a chave Global do
 * Master. O cadastro facial da pessoa (M19.1) entra como "Facial autorizada", "Facial não autorizada", "Facial não conferida" e "Cadastro
 * facial excluído". A chave Escritório de uma função (E7) entra como "Configuração do escritório". Os ajustes de batida (E10)
 * entram como inclusão, ajuste, desconsideração e ajuste desfeito; a inclusão do esquecimento abonado continua como
 * "Batida do esquecimento abonado". A batida que só entrou pela precisão do GPS (spec ponto-cerca-gps-incerto) ganha,
 * além da "Batida registrada", a "Batida aceita pela margem do GPS". A batida sem GPS que entrou pela rede conhecida
 * de uma sede (spec ponto-sem-gps-rede-do-escritorio) ganha a "Batida aceita pela rede do escritório"; a conferência do
 * local dela, depois, "Local da batida conferido" ou "Local da batida divergente".
 */
enum AcaoDaTrilhaDoPonto: string
{
    case BatidaRegistrada      = 'batida_registrada';
    case BatidaDoEsquecimento  = 'batida_do_esquecimento';
    case JustificativaEnviada  = 'justificativa_enviada';
    case JustificativaEditada  = 'justificativa_editada';
    case JustificativaExcluida = 'justificativa_excluida';
    case JustificativaAbonada  = 'justificativa_abonada';
    case JustificativaRecusada = 'justificativa_recusada';
    case JustificativaReaberta = 'justificativa_reaberta';
    case AbonoEmLote           = 'abono_em_lote';
    case JustificativaLancada  = 'justificativa_lancada';
    case EscalaAlterada        = 'escala_alterada';
    case ConfiguracaoDoEscritorio = 'configuracao_do_escritorio';
    case Sincronizacao         = 'sincronizacao';
    case BatidaIncluida        = 'batida_incluida';
    case BatidaAjustada        = 'batida_ajustada';
    case BatidaDesconsiderada  = 'batida_desconsiderada';
    case AjusteDesfeito        = 'ajuste_desfeito';
    // Folha com código BJF e aceite mensal (E16, decisões 14 e 18; desenho 16 L727 e L809).
    case FolhaEmitida          = 'folha_emitida';
    case FolhaAssinada         = 'folha_assinada';
    case FolhaAssinadaComRessalva = 'folha_assinada_com_ressalva';
    // Cadastro facial da própria pessoa (M19.1, spec facial-sem-fornecedor-m19-1, seção 4; desenho 16 L812, L822 e
    // L823): o aceite, a recusa e a exclusão. Sem dado biométrico no detalhe.
    case FacialAutorizada      = 'facial_autorizada';
    case FacialNaoAutorizada   = 'facial_nao_autorizada';
    case CadastroFacialExcluido = 'cadastro_facial_excluido';
    // "Registrar sem facial" (M19.1, P2): depois de 3 falhas seguidas a pessoa bate pelo sistema e a trilha guarda que a
    // facial não foi conferida. Só o nome, como as outras.
    case FacialNaoConferida    = 'facial_nao_conferida';
    // A batida com o GPS incerto que entrou só pela precisão (spec ponto-cerca-gps-incerto §3): grava junto com a
    // batida, com a sede, a distância, o raio e a precisão, para medir o quanto a margem é usada.
    case BatidaAceitaPelaMargem = 'batida_aceita_pela_margem';
    // A hora da batida guardada sem internet divergiu da hora ancorada no servidor (spec ponto-gps-melhor-leitura,
    // §4.3): entra junto da batida gravada, na mesma transação. Só registra; nunca recusa.
    case HoraDaBatidaDivergente = 'hora_da_batida_divergente';
    // A batida sem GPS aceita porque o pedido veio de uma rede conhecida de uma sede (spec
    // ponto-sem-gps-rede-do-escritorio §4.2, R8): grava junto com a batida, com o id dela e o id e o nome da sede. Sem a
    // rede e sem o IP.
    case BatidaAceitaPelaRede = 'batida_aceita_pela_rede';
    // A conferência do local da batida aceita pela rede (spec ponto-sem-gps-rede-do-escritorio §5.2, V8): a leitura do
    // GPS que chegou depois caiu dentro de uma sede (conferido) ou com certeza fora (divergente). Grava junto com a
    // conferência, com o id da batida, o resultado, a sede e a distância. Sem o IP e sem a rede.
    case LocalDaBatidaConferido = 'local_da_batida_conferido';
    case LocalDaBatidaDivergente = 'local_da_batida_divergente';

    public function rotulo(): string
    {
        return match ($this) {
            self::BatidaRegistrada      => 'Batida registrada',
            self::BatidaDoEsquecimento  => 'Batida do esquecimento abonado',
            self::JustificativaEnviada  => 'Justificativa enviada',
            self::JustificativaEditada  => 'Justificativa editada',
            self::JustificativaExcluida => 'Justificativa excluída',
            self::JustificativaAbonada  => 'Justificativa abonada',
            self::JustificativaRecusada => 'Justificativa recusada',
            self::JustificativaReaberta => 'Justificativa voltou para análise',
            self::AbonoEmLote           => 'Abono em lote',
            self::JustificativaLancada  => 'Justificativa lançada já abonada',
            self::EscalaAlterada        => 'Escala alterada',
            self::ConfiguracaoDoEscritorio => 'Configuração do escritório',
            self::Sincronizacao         => 'Sincronização',
            self::BatidaIncluida        => 'Batida incluída',
            self::BatidaAjustada        => 'Batida ajustada',
            self::BatidaDesconsiderada  => 'Batida desconsiderada',
            self::AjusteDesfeito        => 'Ajuste desfeito',
            self::FolhaEmitida          => 'Folha emitida',
            self::FolhaAssinada         => 'Folha assinada',
            self::FolhaAssinadaComRessalva => 'Folha assinada com ressalva',
            self::FacialAutorizada      => 'Facial autorizada',
            self::FacialNaoAutorizada   => 'Facial não autorizada',
            self::CadastroFacialExcluido => 'Cadastro facial excluído',
            self::FacialNaoConferida    => 'Facial não conferida',
            self::BatidaAceitaPelaMargem => 'Batida aceita pela margem do GPS',
            self::HoraDaBatidaDivergente => 'Hora da batida divergente',
            self::BatidaAceitaPelaRede  => 'Batida aceita pela rede do escritório',
            self::LocalDaBatidaConferido => 'Local da batida conferido',
            self::LocalDaBatidaDivergente => 'Local da batida divergente',
        };
    }

    /** A chave do rótulo no catálogo `ponto_servidor`: a tela traduz por ela; `rotulo()` é o português de referência. */
    public function chaveDoRotulo(): string
    {
        return 'ponto_servidor.rotulo.trilha_acao.' . $this->value;
    }

    /** O rótulo traduzido de um código gravado; um código que esta versão não conhece aparece como está. */
    public static function rotuloTraduzidoDe(string $codigo, TranslatorInterface $tradutor): string
    {
        $acao = self::tryFrom($codigo);

        return $acao === null ? $codigo : $tradutor->trans($acao->chaveDoRotulo());
    }

    /** O rótulo de um código gravado; um código que esta versão não conhece aparece como está. */
    public static function rotuloDe(string $codigo): string
    {
        return self::tryFrom($codigo)?->rotulo() ?? $codigo;
    }
}
