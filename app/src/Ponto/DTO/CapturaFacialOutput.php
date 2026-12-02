<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Service\AcessoAoCadastroFacial;

/**
 * O resultado da captura do cadastro facial (M19.1): gravou o template (`ok`) ou o motor recusou a prova de vida ou o
 * rosto (`motivo`, um de {@see ResultadoFacial::MOTIVOS_DO_SERVICO}), com as falhas seguidas depois desta. Nunca leva o
 * vetor, o template nem quadro.
 */
final class CapturaFacialOutput
{
    /** Os textos da tela por grupo de motivo: o título e o detalhe do desenho 16 ("Rosto não reconhecido") e os dois que ele não tem. */
    public const GRUPO_NAO_RECONHECIDO = 'nao_reconhecido';
    public const GRUPO_GIRO = 'giro';
    public const GRUPO_IMAGEM = 'imagem';

    private function __construct(
        public readonly bool $ok,
        public readonly ?string $motivo,
        public readonly int $falhasSeguidas,
        public readonly SituacaoFacialOutput $situacao,
    ) {
    }

    public static function gravado(int $falhasSeguidas, SituacaoFacialOutput $situacao): self
    {
        return new self(true, null, $falhasSeguidas, $situacao);
    }

    public static function recusado(string $motivo, int $falhasSeguidas, SituacaoFacialOutput $situacao): self
    {
        return new self(false, $motivo, $falhasSeguidas, $situacao);
    }

    /** O grupo do texto de um motivo de recusa: "giro" só para o desafio não cumprido, "imagem" para quadro ilegível. */
    public static function grupoDoMotivo(?string $motivo): string
    {
        return match ($motivo) {
            ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO => self::GRUPO_GIRO,
            ResultadoFacial::MOTIVO_QUADROS_INVALIDOS => self::GRUPO_IMAGEM,
            default => self::GRUPO_NAO_RECONHECIDO,
        };
    }

    /** "Registrar sem facial" aparece depois das falhas seguidas que {@see AcessoAoCadastroFacial} define. */
    public function podeRegistrarSemFacial(): bool
    {
        return AcessoAoCadastroFacial::podeRegistrarSemFacial($this->falhasSeguidas);
    }

    /** @return array{ok: bool, situacao: string, desde: ?string, falhasSeguidas: int} */
    public function paraJson(): array
    {
        return ['ok' => $this->ok] + $this->situacao->paraJson() + ['falhasSeguidas' => $this->falhasSeguidas];
    }
}
