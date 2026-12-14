<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da aba Patrocínio e publicidade (spec master-med 4 regra 17; desenho 21, V.pub): patrocinador e segmento, peça,
 * período, contas, valor mensal e situação. Tudo o que o Master digitou (escape normal do Twig); nada vem do Med.
 */
final readonly class PatrocinioDoPainel
{
    /**
     * @param list<string>|null $ufs nulo = todas as contas
     */
    public function __construct(
        public int $id,
        public string $patrocinador,
        public string $segmento,
        public string $peca,
        public \DateTimeImmutable $inicio,
        public ?\DateTimeImmutable $fim,
        public ?array $ufs,
        public int $valorMensalEmCentavos,
        /** Valor de `SeloDoPatrocinio`: no_ar, programado ou encerrado. */
        public string $selo,
        /** A classe do selo do desenho: ok, az ou ci. */
        public string $classeDoSelo,
        /** O Med confirmou que está no ar: o botão desliga; senão liga. */
        public bool $noAr,
        /** Ligar ou desligar cabe agora (ligar o encerrado, por exemplo, não cabe). */
        public bool $acaoCabe,
        /** O estado do último pedido do Master sobre este patrocínio (sem nunca decifrar a ordem). */
        public PedidoDaContaDoPainel $pedido,
        /** Patrocinador, segmento e peça em minúsculas. */
        public string $busca,
    ) {
    }

    /** "pausar" quando está no ar, "publicar" quando não está: o que o botão de ligar e desligar pede. */
    public function acao(): string
    {
        return $this->noAr ? 'pausar' : 'publicar';
    }
}
