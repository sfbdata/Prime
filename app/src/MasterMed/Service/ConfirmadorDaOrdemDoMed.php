<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreOPatrocinio;
use App\MasterMed\Repository\MedAvisoRepository;
use App\MasterMed\Repository\MedPatrocinioRepository;
use App\MasterMed\Repository\MedRecompensaConcedidaRepository;

/**
 * O ponto ÚNICO em que a confirmação do Med muda o que o BlueJus guarda do patrocínio e da recompensa (spec master-med 4
 * regras 12 e 17). Os dois caminhos que registram a resposta do Med a uma ordem chamam este ponto depois de gravar a
 * confirmação na ordem: a resposta da chamada na hora ({@see EnviadorDeOrdensAoMed}) e o fato `ordem.confirmada`
 * ({@see AplicadorDoFatoDeOrdem}).
 *
 * - `patrocinio.publicar` confirmada liga o patrocínio (`noAr`); `patrocinio.pausar` confirmada o desliga.
 * - `recompensa.conceder` confirmada marca a concessão como confirmada (`confirmadaEm`).
 * - `aviso.publicar` confirmada marca o aviso como publicado (`publicadoEm`, o instante da confirmação).
 * Em todos só vale quando a ordem é a ÚLTIMA pedida do registro: a resposta atrasada de uma ordem antiga (já
 * substituída por outro pedido) não muda o estado atual.
 *
 * Não grava (sem flush): quem chama já está dentro da gravação da resposta e faz o flush dela.
 */
final class ConfirmadorDaOrdemDoMed
{
    public const TIPO_DA_RECOMPENSA = 'recompensa.conceder';
    public const TIPO_DO_AVISO = 'aviso.publicar';

    public function __construct(
        private readonly MedPatrocinioRepository $patrocinios,
        private readonly MedRecompensaConcedidaRepository $recompensas,
        private readonly MedAvisoRepository $avisos,
    ) {
    }

    /** A ordem acabou de ser registrada como CONFIRMADA pelo Med, em `$quando`. */
    public function confirmada(MedOrdem $ordem, \DateTimeImmutable $quando): void
    {
        $acao = AcaoSobreOPatrocinio::doTipoDaOrdem($ordem->getTipo());
        if ($acao !== null) {
            $this->patrocinios->daUltimaOrdem($ordem)?->confirmarNoAr($ordem, $acao === AcaoSobreOPatrocinio::Publicar, $quando);

            return;
        }
        if ($ordem->getTipo() === self::TIPO_DA_RECOMPENSA) {
            $this->recompensas->daUltimaOrdem($ordem)?->confirmar($ordem, $quando);

            return;
        }
        if ($ordem->getTipo() === self::TIPO_DO_AVISO) {
            $this->avisos->daUltimaOrdem($ordem)?->confirmarPublicado($ordem, $quando);
        }
    }
}
