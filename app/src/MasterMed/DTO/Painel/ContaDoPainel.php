<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Uma linha da aba Contas e consultórios, mais os campos da janela "Ver detalhes". Nada clínico, nunca e-mail. */
final readonly class ContaDoPainel
{
    /**
     * @param list<string> $motivosDoSite motivos já traduzidos (nunca o código cru)
     */
    public function __construct(
        public int $idNoMed,
        public ?string $nome,
        public string $iniciais,
        /** "CRM/UF número" da inscrição principal, ou `null` quando o Med ainda não mandou. */
        public ?string $crm,
        public ?string $rqe,
        public ?string $especialidade,
        public ?string $cidade,
        /** Valor de `ModalidadeDoAtendimento` ou `null`. */
        public ?string $modalidade,
        /** Valor de `SituacaoDaAgenda` ou `null`. */
        public ?string $agenda,
        public ?string $enderecoDoSite,
        /** O que a coluna Site mostra: só o subdomínio do BlueJus, ou o domínio próprio inteiro ({@see \App\MasterMed\Service\DominioDosSites::nomeCurto()}). */
        public ?string $nomeCurtoDoSite,
        /** Valor de `SituacaoDaConta`: `ativa`, `em_teste` ou `suspensa`. */
        public string $situacao,
        /** Site retido e conta não suspensa (entra no filtro "Sites retidos" e na fila de publicação). */
        public bool $siteRetido,
        public array $motivosDoSite,
        public ?int $questionario,
        public int $atendimentos,
        public int $documentos,
        public \DateTimeImmutable $criadaEm,
        public ?\DateTimeImmutable $ultimoAcessoEm,
        /** Texto da busca no cliente: nome, especialidade, cidade, endereço do site e CRM, em minúsculas. */
        public string $busca,
        /** O último pedido de suspender, reativar ou excluir (P5b). */
        public PedidoDaContaDoPainel $pedido = new PedidoDaContaDoPainel(),
    ) {
    }
}
