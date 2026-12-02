<?php

declare(strict_types=1);

namespace App\Contribua\DTO;

use App\Contribua\Enum\FaixaDoEspaco;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Enum\OrigemDoLimite;

/**
 * O espaço de um escritório num instante: o que a tela, o aviso e o bloqueio leem.
 *
 * `bytesLimite`, `percentual` e `limiteUsuarios` são nulos quando o escritório está sem limite. O percentual é
 * arredondado como no desenho (`Math.round(uso / lim * 100)`) e pode passar de 100.
 */
final readonly class RetratoDoEspaco
{
    public const BYTES_POR_GB = 1024 ** 3;

    public function __construct(
        public int $tenantId,
        public int $bytesUsados,
        public ?int $bytesLimite,
        public ?int $percentual,
        public FaixaDoEspaco $faixa,
        public OrigemDoLimite $origemDoLimite,
        public string $planoCodigo,
        public string $planoNome,
        public ?int $limiteUsuarios,
        public OrigemDoLimite $origemDoLimiteDeUsuarios,
        public bool $bloqueioAtivo,
        /** Onde o envio para: a faixa Bloqueio do Master aplicada ao limite (100% = o próprio limite). */
        public ?int $bytesBloqueio = null,
        /** Bônus vigente já somado ao `bytesLimite` (zero sem bônus, e sempre zero sem limite). */
        public int $bytesBonus = 0,
        /** Até quando vale o bônus (o que vence por último); nulo sem bônus vigente. */
        public ?\DateTimeImmutable $bonusAte = null,
        public ?string $bonusOrigem = null,
        /** Quantas vezes o pacote foi dobrado (desenho 08 VS 03.11.26): o preço do plano vezes ele é o valor mensal. */
        public int $multiplicador = 1,
        /** As opções de espaço extra estão liberadas: pedido aprovado OU uso em 97% ou mais, dentro do prazo de exibição. */
        public bool $opcoesLiberadas = false,
        /** Por quem: `Master` (pedido aprovado, à mão ou automático) ou `Auto` (uso em 97%); nulo se não liberadas. */
        public ?OrigemDaLiberacao $liberadaPor = null,
        /** Até quando as opções ficam visíveis (versão 136: liberação + horas de exibição); nulo se não liberadas. */
        public ?\DateTimeImmutable $liberadaAte = null,
    ) {
    }

    /**
     * Cabe mais `$bytes` contando `$folga` a mais no teto? É a ampliação automática: o envio que passaria do limite
     * entra quando a dobra seguinte daria `$folga` bytes; a dobra roda depois do commit.
     */
    public function cabeComFolga(int $bytes, int $folga): bool
    {
        $teto = $this->bytesBloqueio ?? $this->bytesLimite;
        if (!$this->bloqueioAtivo || $teto === null) {
            return true;
        }

        return $this->bytesUsados + $bytes <= $teto + $folga;
    }

    /** Cabe mais `$bytes`? Sem limite, ou com o bloqueio desligado, sempre cabe. */
    public function cabe(int $bytes): bool
    {
        $teto = $this->bytesBloqueio ?? $this->bytesLimite;
        if (!$this->bloqueioAtivo || $teto === null) {
            return true;
        }

        return $this->bytesUsados + $bytes <= $teto;
    }

    /**
     * Cabe mais uma pessoa no escritório? A mesma chave do espaço governa os usuários: com o bloqueio
     * desligado, ou sem limite de usuários, sempre cabe (ninguém é travado no deploy). Quem aplica no
     * convite é o domínio Perfis.
     */
    public function aceitaMaisUmUsuario(int $usuariosAtuais): bool
    {
        if (!$this->bloqueioAtivo || $this->limiteUsuarios === null) {
            return true;
        }

        return $usuariosAtuais + 1 <= $this->limiteUsuarios;
    }

    public function semLimite(): bool
    {
        return $this->bytesLimite === null;
    }

    /** "9,3 GB", como no desenho (`fmt`: uma casa, vírgula, sem ",0"). */
    public static function formatarGb(int $bytes): string
    {
        $gb = round($bytes / self::BYTES_POR_GB, 1);

        $texto = fmod($gb, 1.0) === 0.0 ? (string) (int) $gb : (string) $gb;

        return str_replace('.', ',', $texto) . ' GB';
    }
}
