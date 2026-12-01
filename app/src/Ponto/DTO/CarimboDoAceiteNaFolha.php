<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\AssinaturaEletronica\DTO\LocalizacaoDoSignatario;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Enum\SituacaoDoAceiteDaFolha;

/**
 * O carimbo do aceite acima da linha "Assinatura do Empregado" (desenho 16 L697): "Aceite eletrônico em dd/mm/aaaa,
 * hh:mm:ss" em verde ou "Aceite com ressalva em ..." em vermelho, e "Ressalva: <texto>" em vermelho. Só vai para a
 * folha o aceite que vale (o último) e quando a folha não mudou depois dele (spec ponto-desenho-0811, E16, decisões 1
 * e 3).
 *
 * Assinado com selfie e localização (M16.1; desenho de 01/12, L726 e L727): o carimbo ganha " · selfie e local lat, lng"
 * (5 casas) e a selfie vai em miniatura entre as duas linhas de assinatura.
 */
final readonly class CarimboDoAceiteNaFolha
{
    public function __construct(
        public SituacaoDoAceiteDaFolha $situacao,
        public \DateTimeImmutable $aceitoEm,
        public ?string $ressalva,
        public ?string $localizacao = null,
        public ?string $selfieJpeg = null,
    ) {
    }

    /** @param ?string $selfieJpeg a selfie aberta pelo cofre, ou null (sem selfie, ou não abriu: a folha sai sem a miniatura) */
    public static function doAceite(AceiteDaFolhaDoPonto $aceite, ?string $selfieJpeg = null): self
    {
        [$latitude, $longitude] = [$aceite->getLatitude(), $aceite->getLongitude()];
        $localizacao = $aceite->temSelfie() && $latitude !== null && $longitude !== null ? LocalizacaoDoSignatario::textoDe($latitude, $longitude) : null;

        return new self($aceite->getSituacao(), $aceite->getAceitoEm(), $aceite->getRessalva(), $localizacao, $localizacao === null ? null : $selfieJpeg);
    }

    /** O aceite foi assinado com selfie e localização: o carimbo ganha o complemento e encolhe (8,6 em vez de 10,5). */
    public function comSelfie(): bool
    {
        return $this->localizacao !== null;
    }

    public function concordou(): bool
    {
        return $this->situacao === SituacaoDoAceiteDaFolha::Concordo;
    }

    public function texto(): string
    {
        $quando = $this->aceitoEm->format('d/m/Y, H:i:s');

        $complemento = $this->comSelfie() ? ' · selfie e local ' . $this->localizacao : '';

        return ($this->concordou() ? 'Aceite eletrônico em ' : 'Aceite com ressalva em ') . $quando . $complemento;
    }

    /** "Ressalva: <texto>", ou null no concordo. O PDF corta numa linha (decisão 19). */
    public function textoDaRessalva(): ?string
    {
        return $this->ressalva === null ? null : 'Ressalva: ' . $this->ressalva;
    }
}
