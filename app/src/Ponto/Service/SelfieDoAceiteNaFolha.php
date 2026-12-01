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
 * L727): o arquivo cifrado lido do armazenamento e aberto pelo {@see CofreDaSelfie} com o contexto do aceite. Depois de
 * aberto, o sha256 do JPEG tem de ser o `selfie_sha256` do selo do aceite ({@see DadosDoAceiteDaFolha}): a miniatura
 * mostra a foto que a pessoa assinou, não outra que tenha ido parar no lugar dela.
 *
 * Nunca quebra a emissão: arquivo que sumiu, pane do armazenamento, cofre sem chave, arquivo que não abre (outro dono,
 * byte trocado) ou foto que não confere com o selo deixam a folha sem a miniatura e vão para o log como erro (só o
 * motivo e os ids, sem dado pessoal). O carimbo com a localização sai do mesmo jeito: ele vem das colunas do aceite.
 */
final class SelfieDoAceiteNaFolha
{
    public function __construct(
        private readonly ArmazenamentoDeArquivos $armazenamento,
        private readonly CofreDaSelfie $cofre,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** O JPEG da selfie, ou null sem selfie, quando ela não abre ou quando não confere com o selo. */
    public function jpeg(AceiteDaFolhaDoPonto $aceite): ?string
    {
        $chave = ChavesDePonto::selfieDoAceite($aceite);
        if ($chave === null) {
            return null;
        }
        try {
            $jpeg = $this->cofre->decifrarComContexto($this->armazenamento->ler($chave), DadosDoAceiteDaFolha::contextoDaSelfieDo($aceite));
            $doSelo = DadosDoAceiteDaFolha::deCanonico($aceite->getDadosAssinados())->selfieSha256;
        } catch (\Exception $falha) {
            $this->registrarFalha($aceite, 'Ponto: a selfie do aceite não abriu; a folha sai sem a miniatura.', $falha::class);

            return null;
        }
        if ($doSelo === null || !hash_equals($doSelo, hash('sha256', $jpeg))) {
            $this->registrarFalha($aceite, 'Ponto: a selfie do aceite não confere com o selo; a folha sai sem a miniatura.', 'sha256_diferente');

            return null;
        }

        return $jpeg;
    }

    private function registrarFalha(AceiteDaFolhaDoPonto $aceite, string $mensagem, string $motivo): void
    {
        $this->logger->error($mensagem, [
            'aceite_id' => $aceite->getId(),
            'escritorio_id' => $aceite->getTenant()?->getId(),
            'erro' => $motivo,
        ]);
    }
}
