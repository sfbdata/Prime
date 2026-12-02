<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\AssinaturaEletronica\Service\CofreDaSelfie;
use App\Ponto\Armazenamento\ChavesDePonto;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use Psr\Log\LoggerInterface;

/**
 * A foto da batida com o rosto conferido (M19.1, spec facial-sem-fornecedor-m19-1, PR 4, item 6): o primeiro quadro da
 * conferência, cifrado pelo {@see CofreDaSelfie} com um contexto próprio (escritório e batida), em
 * `uploads/pastas/ponto-facial/<escritório>/AAAA-MM-r<batida>.cifrado` ({@see ChavesDePonto::fotoFacial()}).
 *
 * Roda DEPOIS do COMMIT da batida e só com a opção "Guardar foto de cada batida facial" do escritório ligada e o cofre
 * configurado. Qualquer falha (cofre, disco) vai só para o log: a batida já entrou e fica. A foto não vai ao R2
 * (`PoliticaDeEspelhamento::NUNCA_ESPELHADAS`) e sai pela purga dos meses vencidos ({@see \App\Ponto\UseCase\PurgarFotosFaciaisVencidasUseCase}).
 */
final readonly class FotoDaBatidaFacial
{
    public function __construct(
        private ConfiguracaoDoPontoRepository $configuracoes,
        private CofreDaSelfie $cofre,
        private ArmazenamentoDeArquivos $armazenamento,
        private LoggerInterface $logger,
    ) {
    }

    /** O contexto da cifra: o mesmo na gravação e em qualquer leitura futura, montado só do escritório e da batida. */
    public static function contexto(int $escritorioId, int $batidaId): string
    {
        return sprintf('|ponto-foto-facial|escritorio:%d|registro:%d', $escritorioId, $batidaId);
    }

    /** Devolve se a foto foi guardada. Nunca lança: a batida já está gravada. */
    public function guardar(FacialDaBatida $facial, RegistroPonto $batida): bool
    {
        $escritorio = $batida->getTenant();
        if (!$facial->conferida || $facial->primeiroQuadro === null || $escritorio === null) {
            return false;
        }
        if (!($this->configuracoes->doTenant($escritorio)?->guardaFotoFacial() ?? false) || !$this->cofre->configurado()) {
            return false;
        }
        try {
            $chave = ChavesDePonto::fotoFacial($batida);
            $cifrado = $this->cofre->cifrarComContexto($facial->primeiroQuadro, self::contexto((int) $escritorio->getId(), (int) $batida->getId()));
            $this->armazenamento->gravar($chave, FonteDeConteudo::deTexto($cifrado));

            return true;
        } catch (\Throwable $falha) {
            $this->logger->error('Facial do Ponto: a foto da batida não foi guardada; a batida fica.', [
                'escritorio' => $escritorio->getId(),
                'registro' => $batida->getId(),
                'erro' => $falha::class,
            ]);

            return false;
        }
    }
}
