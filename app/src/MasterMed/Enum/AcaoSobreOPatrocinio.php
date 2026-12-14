<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

use App\MasterMed\Entity\MedPatrocinio;

/**
 * O que o Master pede ao Med sobre um patrocínio pela tela (spec master-med 7.3): ligar (`patrocinio.publicar`) ou
 * desligar (`patrocinio.pausar`). O espelho só muda quando o Med confirma.
 */
enum AcaoSobreOPatrocinio: string
{
    case Publicar = 'publicar';
    case Pausar = 'pausar';

    /** Todos os tipos de ordem que esta tela manda. */
    public const TIPOS_DE_ORDEM = ['patrocinio.publicar', 'patrocinio.pausar'];

    public function tipoDaOrdem(): string
    {
        return 'patrocinio.' . $this->value;
    }

    /**
     * A ação cabe no patrocínio hoje? Ligar: desligado e ainda não encerrado. Desligar: ligado (mesmo já encerrado, para
     * tirar do ar o que acabou).
     */
    public function cabeEm(MedPatrocinio $patrocinio, \DateTimeImmutable $hoje): bool
    {
        return match ($this) {
            self::Publicar => !$patrocinio->isNoAr() && !$patrocinio->encerradoEm($hoje),
            self::Pausar => $patrocinio->isNoAr(),
        };
    }

    public static function doTipoDaOrdem(string $tipo): ?self
    {
        return str_starts_with($tipo, 'patrocinio.') ? self::tryFrom(substr($tipo, \strlen('patrocinio.'))) : null;
    }
}
