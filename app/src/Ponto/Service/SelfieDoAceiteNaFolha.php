<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\AssinaturaEletronica\Service\CofreDaSelfie;
use App\Ponto\Armazenamento\ChavesDePonto;
use App\Ponto\DTO\DadosDoAceiteDaFolha;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use Psr\Log\LoggerInterface;

/**
 * A selfie do aceite para a miniatura da folha em PDF (spec ponto-folha-code128-e-selfie, M16.1, §5; desenho de 01/12,
 * L727): o arquivo cifrado lido do armazenamento e aberto pelo {@see CofreDaSelfie} com o contexto do aceite.
 *
 * Nunca quebra a emissão: arquivo que sumiu, pane do armazenamento, cofre sem chave ou arquivo que não abre (outro dono,
 * byte trocado) deixam a folha sem a miniatura e vão para o log como erro. O carimbo com a localização sai do mesmo
 * jeito: ele vem das colunas do aceite.
 */
final class SelfieDoAceiteNaFolha
{
    public function __construct(
        private readonly ArmazenamentoDeArquivos $armazenamento,
        private readonly CofreDaSelfie $cofre,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** O JPEG da selfie, ou null sem selfie ou quando ela não abre. */
    public function jpeg(AceiteDaFolhaDoPonto $aceite): ?string
    {
        $chave = ChavesDePonto::selfieDoAceite($aceite);
        if ($chave === null) {
            return null;
        }
        try {
            return $this->cofre->decifrarComContexto($this->armazenamento->ler($chave), DadosDoAceiteDaFolha::contextoDaSelfieDo($aceite));
        } catch (\Exception $falha) {
            $this->logger->error('Ponto: a selfie do aceite não abriu; a folha sai sem a miniatura.', [
                'aceite_id' => $aceite->getId(),
                'escritorio_id' => $aceite->getTenant()?->getId(),
                'erro' => $falha::class,
            ]);

            return null;
        }
    }
}
