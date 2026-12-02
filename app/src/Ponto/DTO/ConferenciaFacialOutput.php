<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Service\AcessoAoCadastroFacial;

/**
 * O resultado da conferência do rosto na batida (M19.1, spec facial-sem-fornecedor-m19-1, seção 6):
 *
 * - `conferido`: o rosto é o do template; a batida grava com o método facial (o acerto entra no COMMIT dela);
 * - `indisponivel`: o motor fora do ar ou o template ilegível; a batida segue pelo sistema e não conta falha (P2);
 * - `recusado`: nada grava. O `status` HTTP, o `motivo`, as chaves do título e do detalhe no catálogo, as falhas seguidas
 *   da pessoa e se a tela oferece a batida pelo sistema (`batidaNormal`). A falha do rosto ou da prova de vida já foi
 *   contada no cadastro (COMMIT próprio, sem a batida).
 *
 * Nunca leva vetor, template nem quadro.
 */
final readonly class ConferenciaFacialOutput
{
    public const CONFERIDO = 'conferido';
    public const INDISPONIVEL = 'indisponivel';
    public const RECUSADO = 'recusado';

    /** O motivo da recusa que não é do rosto: o desafio vencido, de outro id ou já usado. */
    public const MOTIVO_DESAFIO = 'desafio';
    /** O limite de tentativas (429). */
    public const MOTIVO_LIMITE = 'limite';
    /** A facial não se aplica a esta batida (desligada, motor ou cofre sem configuração, sem template autorizado). */
    public const MOTIVO_SEM_CADASTRO = 'sem_cadastro';
    /** A facial é obrigatória para a pessoa e a batida veio sem ela (nem o "Registrar sem facial"). */
    public const MOTIVO_OBRIGATORIA = 'obrigatoria';

    private function __construct(
        public string $resultado,
        public ?string $motivo = null,
        public int $falhasSeguidas = 0,
        public bool $batidaNormal = false,
        public int $status = 200,
        public string $chaveDoTitulo = '',
        public ?string $chaveDoDetalhe = null,
        // O primeiro quadro JPEG da conferência, só no acerto: a foto da batida facial, guardada cifrada depois do COMMIT
        // quando o escritório pediu (PR 4, item 6). Nunca vai para log nem para a resposta.
        public ?string $primeiroQuadro = null,
    ) {
    }

    public static function conferido(?string $primeiroQuadro = null): self
    {
        return new self(self::CONFERIDO, primeiroQuadro: $primeiroQuadro);
    }

    public static function indisponivel(): self
    {
        return new self(self::INDISPONIVEL, ResultadoFacial::MOTIVO_INDISPONIVEL);
    }

    /** O rosto ou a prova de vida recusados (já contados): os textos do grupo do motivo. */
    public static function falha(string $motivo, int $falhasSeguidas): self
    {
        $grupo = 'ponto_servidor.facial.erro.' . CapturaFacialOutput::grupoDoMotivo($motivo);

        return new self(self::RECUSADO, $motivo, $falhasSeguidas, false, 422, $grupo . '.titulo', $grupo . '.detalhe');
    }

    public static function desafioVencido(int $falhasSeguidas): self
    {
        return new self(self::RECUSADO, self::MOTIVO_DESAFIO, $falhasSeguidas, false, 422, 'ponto_servidor.facial.erro.desafio_vencido');
    }

    public static function limite(int $falhasSeguidas): self
    {
        return new self(self::RECUSADO, self::MOTIVO_LIMITE, $falhasSeguidas, true, 429, 'ponto_servidor.facial.erro.limite');
    }

    /** A facial veio no pedido, mas não vale para a pessoa: nada grava e a tela volta à batida de sempre. */
    public static function naoSeAplica(string $motivo, string $chaveDoTitulo): self
    {
        return new self(self::RECUSADO, $motivo, 0, true, 422, $chaveDoTitulo);
    }

    /** "Registrar sem facial" (P2) sem as falhas seguidas que ele pede: nada grava. */
    public static function semFalhas(int $falhasSeguidas): self
    {
        return new self(self::RECUSADO, CadastroFacialRecusadoException::SEM_FALHAS, $falhasSeguidas, false, 422, CadastroFacialRecusadoException::CHAVE_DA_RECUSA[CadastroFacialRecusadoException::RECUSA_SEM_FALHAS]);
    }

    public static function obrigatoria(): self
    {
        return new self(self::RECUSADO, self::MOTIVO_OBRIGATORIA, 0, false, 422, 'ponto_servidor.facial.erro.obrigatoria');
    }

    public function conferiu(): bool
    {
        return $this->resultado === self::CONFERIDO;
    }

    public function estaIndisponivel(): bool
    {
        return $this->resultado === self::INDISPONIVEL;
    }

    public function recusou(): bool
    {
        return $this->resultado === self::RECUSADO;
    }

    /** "Registrar sem facial" aparece depois das falhas seguidas que {@see AcessoAoCadastroFacial} define. */
    public function semFacial(): bool
    {
        return AcessoAoCadastroFacial::podeRegistrarSemFacial($this->falhasSeguidas);
    }
}
