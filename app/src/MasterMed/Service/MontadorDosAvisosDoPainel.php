<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\AvisoDoPainel;
use App\MasterMed\DTO\Painel\PedidoDaContaDoPainel;
use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Repository\MedAvisoRepository;

/**
 * Monta, só para leitura, a aba Central de Notificações (spec master-med 4 regra 13; desenho 21, V.notif). Uma consulta,
 * sem N+1: o aviso já traz o pedido do Master. Do mais novo para o mais antigo.
 *
 * "Enviada" é o que o Med confirmou (`publicadoEm`). Enquanto o pedido está aberto o aviso fica "Programada" e a linha diz
 * que aguarda o Med; recusado e sem resposta (a ordem expirou) aparecem na linha com o motivo. Aviso publicado não volta
 * atrás: depois de "Enviada" a linha não mostra mais nada do pedido.
 */
final class MontadorDosAvisosDoPainel
{
    public function __construct(
        private readonly MedAvisoRepository $avisos,
        private readonly TradutorDosMotivosDaOrdem $motivosDaOrdem,
    ) {
    }

    /** @return list<AvisoDoPainel> */
    public function avisos(\DateTimeImmutable $agora): array
    {
        $agora = InstanteDoMed::noFusoDoSistema($agora);

        return array_map(fn (MedAviso $aviso): AvisoDoPainel => new AvisoDoPainel(
            id: (int) $aviso->getId(),
            titulo: $aviso->getTitulo(),
            texto: $aviso->getTexto(),
            criadoEm: $aviso->getCriadoEm(),
            enviado: $aviso->foiPublicado(),
            pedido: $this->pedido($aviso, $agora),
        ), $this->avisos->todos());
    }

    private function pedido(MedAviso $aviso, \DateTimeImmutable $agora): PedidoDaContaDoPainel
    {
        $ordem = $aviso->getUltimaOrdem();
        if ($ordem === null || $aviso->foiPublicado()) {
            return new PedidoDaContaDoPainel();
        }
        if ($ordem->estaAberta() && $ordem->getExpiraEm() > $agora) {
            return new PedidoDaContaDoPainel(PedidoDaContaDoPainel::AGUARDANDO);
        }

        return match ($ordem->getEstado()) {
            EstadoDaOrdem::Recusada => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::RECUSADO, $this->motivosDaOrdem->traduzir($ordem->getMotivoDaRecusa())),
            EstadoDaOrdem::Confirmada => new PedidoDaContaDoPainel(),
            default => new PedidoDaContaDoPainel(PedidoDaContaDoPainel::SEM_RESPOSTA),
        };
    }
}
