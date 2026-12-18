<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * As ações de um clique do botão direito da conversa (PR 2.3; desenho, menu da conversa): o valor é o pedaço da rota
 * `POST /whatsapp/conversas/{id}/{acao}`. Transferir e etiquetar têm rota própria, porque levam um dado a mais.
 */
enum AcaoNaConversa: string
{
    case Fixar = 'fixar';
    case Desafixar = 'desafixar';
    case Lida = 'lida';
    case NaoLida = 'nao-lida';
    case Assumir = 'assumir';
    case Liberar = 'liberar';
    case Finalizar = 'finalizar';
    case Reabrir = 'reabrir';
    case Arquivar = 'arquivar';
    case Desarquivar = 'desarquivar';

    /** O requisito da rota: só os valores do enum. */
    public const ROTA = 'fixar|desafixar|lida|nao-lida|assumir|liberar|finalizar|reabrir|arquivar|desarquivar';

    /**
     * A categoria da trilha (C29). Geral para todas, inclusive assumir e liberar: a categoria resp é "Mensagens
     * respondidas", e a troca de responsável vai para geral, como no 2.2. Finalizar e reabrir também vão para geral (o
     * desenho não tem categoria de encerramento e põe "Atendimento finalizado" em geral). Lida e não lida não vão para
     * a trilha.
     */
    public function categoriaNaTrilha(): ?CategoriaDaTrilha
    {
        return match ($this) {
            self::Lida, self::NaoLida => null,
            default => CategoriaDaTrilha::Geral,
        };
    }

    /**
     * A ação mexe no atendimento (aviso V4): na conversa aberta de outra pessoa, só o primário assume, deixa sem
     * responsável, finaliza ou arquiva. Lida e não lida, fixar e etiquetas continuam livres; reabrir só cabe em
     * conversa finalizada, que não tem dono.
     */
    public function mexeNoAtendimento(): bool
    {
        return match ($this) {
            self::Assumir, self::Liberar, self::Finalizar, self::Arquivar => true,
            default => false,
        };
    }

    /** O código da ação na trilha; o texto da tela sai da tradução. */
    public function codigoNaTrilha(): string
    {
        return match ($this) {
            self::Fixar => 'conversa_fixada',
            self::Desafixar => 'conversa_desafixada',
            self::Lida => 'conversa_lida',
            self::NaoLida => 'conversa_nao_lida',
            self::Assumir => 'conversa_assumida',
            self::Liberar => 'conversa_liberada',
            self::Finalizar => 'atendimento_finalizado',
            self::Reabrir => 'atendimento_reaberto',
            self::Arquivar => 'conversa_arquivada',
            self::Desarquivar => 'conversa_desarquivada',
        };
    }
}
