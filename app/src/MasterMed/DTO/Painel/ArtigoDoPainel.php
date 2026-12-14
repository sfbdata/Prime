<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da aba Artigos e conteúdo (spec master-med 4 regra 15; desenho 21, V.blog). Só metadados: o título e o autor são
 * os únicos textos do artigo que chegam do Med (nunca o texto do artigo). Nunca vão para log nem para a trilha.
 */
final readonly class ArtigoDoPainel
{
    /**
     * @param list<string> $acoes `liberar` e `bloquear`, só as que cabem na situação do artigo
     */
    public function __construct(
        public int $idNoMed,
        public string $titulo,
        public string $autor,
        public ?string $nomeDoMedico,
        public \DateTimeImmutable $data,
        /** Valor de `SituacaoDoArtigo` (nunca `rascunho`: o rascunho não aparece na tela). */
        public string $situacao,
        /** O fim da chave de tradução da análise (`master.med.blog.analise.<chave>`): texto do motivo, resultado ou neutro. */
        public string $analise,
        /** Liberar este artigo vai contra a análise automática (a revisar ou não conforme): a janela avisa antes. */
        public bool $avisoAoLiberar,
        public array $acoes,
        /** O estado do último pedido do Master sobre este artigo (sem nunca decifrar a ordem). */
        public PedidoDaContaDoPainel $pedido,
        /** Título, autor e médico em minúsculas. */
        public string $busca,
    ) {
    }

    /** Há o que o Master possa pedir neste artigo (sem pedido aberto e com ação que caiba). */
    public function temAcao(): bool
    {
        return $this->acoes !== [];
    }
}
