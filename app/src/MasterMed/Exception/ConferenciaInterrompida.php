<?php

declare(strict_types=1);

namespace App\MasterMed\Exception;

/**
 * A conferência diária com o Med parou antes de aplicar qualquer coisa no espelho (spec master-med 7.2(a)).
 *
 * - abandonada: o Med respondeu fora do contrato (campo proibido ou desconhecido, formato, seção trocada, cursor
 *   repetido, teto, remoções demais). Vai ao registro de segurança.
 * - falhou: o Med não respondeu (transporte, tempo), respondeu com status diferente de 200 ou a leitura inteira passou
 *   do prazo.
 *
 * O motivo é um código curto (até 60), com no máximo o NOME de um campo, nunca o valor.
 */
final class ConferenciaInterrompida extends \RuntimeException
{
    public const FORMATO_INVALIDO = 'formato_invalido';
    public const SECAO_TROCADA = 'secao_trocada';
    public const TIPO_INVALIDO = 'tipo_invalido';
    public const INSCRICAO_COM_ITEM = 'inscricao_com_item';
    public const ITEM_REPETIDO = 'item_repetido';
    public const CURSOR_REPETIDO = 'cursor_repetido';
    public const RETRATO_GRANDE_DEMAIS = 'retrato_grande_demais';
    public const RESPOSTA_GRANDE_DEMAIS = 'resposta_grande_demais';
    public const REMOCOES_DEMAIS = 'remocoes_demais';
    public const SEM_RESPOSTA = 'sem_resposta';
    public const PRAZO_ESGOTADO = 'prazo_esgotado';

    /** @param array<string, int> $numeros só contagens, para o registro de segurança (nunca id nem nome) */
    private function __construct(
        public readonly bool $abandonada,
        public readonly string $motivo,
        public readonly ?int $status = null,
        public readonly array $numeros = [],
    ) {
        parent::__construct('Conferência do Med interrompida: ' . $motivo);
    }

    /** O Med respondeu fora do contrato: nada é aplicado e fica o registro de segurança. */
    public static function abandonada(string $motivo): self
    {
        return new self(true, mb_substr($motivo, 0, 60));
    }

    /**
     * A trava de segurança das remoções: o retrato tiraria do espelho contas ou usuários demais (um retrato vazio por
     * defeito do Med nunca esvazia o espelho). Leva só as contagens.
     */
    public static function remocoesDemais(
        int $contasARemover,
        int $contasNoEspelho,
        int $usuariosARemover,
        int $usuariosNoEspelho,
        int $chamadosARemover,
        int $chamadosNoEspelho,
        int $indicacoesARemover,
        int $indicacoesNoEspelho,
        int $artigosARemover,
        int $artigosNoEspelho,
    ): self {
        return new self(true, self::REMOCOES_DEMAIS, null, [
            'contasARemover' => $contasARemover,
            'contasNoEspelho' => $contasNoEspelho,
            'usuariosARemover' => $usuariosARemover,
            'usuariosNoEspelho' => $usuariosNoEspelho,
            'chamadosARemover' => $chamadosARemover,
            'chamadosNoEspelho' => $chamadosNoEspelho,
            'indicacoesARemover' => $indicacoesARemover,
            'indicacoesNoEspelho' => $indicacoesNoEspelho,
            'artigosARemover' => $artigosARemover,
            'artigosNoEspelho' => $artigosNoEspelho,
        ]);
    }

    /** Status diferente de 200 (`http_<status>`). */
    public static function status(int $status): self
    {
        return new self(false, 'http_' . $status, $status);
    }

    /** Falha de transporte ou tempo esgotado. */
    public static function semResposta(): self
    {
        return new self(false, self::SEM_RESPOSTA);
    }

    /** A leitura do retrato inteiro passou do prazo: o Med lento demais não segura o worker do agendador. */
    public static function prazoEsgotado(): self
    {
        return new self(false, self::PRAZO_ESGOTADO);
    }
}
