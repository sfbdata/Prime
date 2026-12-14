<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Uma linha da trilha da aba Segurança e auditoria. Textos já traduzidos; nada clínico, nunca e-mail nem código cru. */
final readonly class LinhaDeAuditoriaDoPainel
{
    public function __construct(
        public \DateTimeImmutable $quando,
        /** `true` quando a fonte só tem o dia (conta criada): a tela mostra a data sem hora. */
        public bool $somenteData,
        public string $responsavel,
        public string $acao,
        public string $conta,
        /** Texto do detalhe, ou `null` quando não há (a tela mostra "-"). */
        public ?string $detalhe,
        /** Texto da busca no cliente: ação, conta, detalhe e responsável, em minúsculas. */
        public string $busca,
    ) {
    }
}
