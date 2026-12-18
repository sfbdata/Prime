<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/**
 * Lê, do corpo do aviso da Meta, os campos da conta (spec whatsapp-api-oficial-1812, PR 4.1): limite de envio
 * (`phone_number_quality_update`, `business_capability_update`), trava e restrição da conta (`account_update`) e
 * modelos (`message_template_status_update`, `message_template_quality_update`, `template_category_update`). As
 * mensagens e os carimbos ficam com o {@see LeitorDoAvisoDaMeta}.
 *
 * O `entry.id` é o id da conta (WABA): nenhum destes avisos traz o `phone_number_id`. O que não tem a forma esperada é
 * ignorado sem derrubar o resto do corpo. A qualidade do NÚMERO (GREEN, YELLOW, RED) não vem por aviso: quem recebe a
 * mudança de limite lê o número na Meta.
 */
final class LeitorDosAvisosDaConta
{
    /** Os níveis da Meta em número de destinatários por 24 horas. */
    private const NIVEIS = [
        'TIER_50' => 50,
        'TIER_250' => 250,
        'TIER_1K' => 1000,
        'TIER_2K' => 2000,
        'TIER_10K' => 10000,
        'TIER_100K' => 100000,
        'TIER_UNLIMITED' => -1,
    ];

    /** @return list<MudancaDeLimite|MudancaNaConta|MudancaNoModelo> */
    public function ler(string $corpo): array
    {
        try {
            $aviso = json_decode($corpo, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!\is_array($aviso) || 'whatsapp_business_account' !== ($aviso['object'] ?? null)) {
            return [];
        }

        $mudancas = [];
        foreach (self::lista($aviso['entry'] ?? null) as $entry) {
            $wabaId = self::texto($entry['id'] ?? null, 32);
            foreach (self::lista($entry['changes'] ?? null) as $change) {
                $valor = $change['value'] ?? null;
                if (null === $wabaId || !\is_array($valor) || !\is_string($change['field'] ?? null)) {
                    continue;
                }
                $idDoAviso = hash('sha256', json_encode([$change['field'], $wabaId, $entry['time'] ?? null, $valor], \JSON_THROW_ON_ERROR));
                $mudanca = $this->mudanca($wabaId, $idDoAviso, $change['field'], $valor, self::hora($entry['time'] ?? null));
                if (null !== $mudanca) {
                    $mudancas[] = $mudanca;
                }
            }
        }

        return $mudancas;
    }

    /** @param array<mixed> $valor */
    private function mudanca(string $wabaId, string $idDoAviso, string $campo, array $valor, ?\DateTimeImmutable $hora): MudancaDeLimite|MudancaNaConta|MudancaNoModelo|null
    {
        return match ($campo) {
            'phone_number_quality_update', 'business_capability_update' => new MudancaDeLimite(
                $wabaId,
                $idDoAviso,
                $campo,
                self::texto($valor['event'] ?? null, 40),
                self::limite($valor),
            ),
            'account_update' => $this->conta($wabaId, $idDoAviso, $valor, $hora),
            MudancaNoModelo::SITUACAO => $this->modelo($wabaId, $idDoAviso, $campo, $valor, 'event', 'reason'),
            MudancaNoModelo::QUALIDADE => $this->modelo($wabaId, $idDoAviso, $campo, $valor, 'new_quality_score', 'previous_quality_score'),
            MudancaNoModelo::CATEGORIA => $this->modelo($wabaId, $idDoAviso, $campo, $valor, 'new_category', 'previous_category'),
            default => null,
        };
    }

    /** @param array<mixed> $valor */
    private function conta(string $wabaId, string $idDoAviso, array $valor, ?\DateTimeImmutable $hora): ?MudancaNaConta
    {
        $evento = self::texto($valor['event'] ?? null, 60);
        if (null === $evento) {
            return null;
        }
        $banimento = \is_array($valor['ban_info'] ?? null) ? self::estadoDoBanimento($valor['ban_info']['waba_ban_state'] ?? null) : null;
        $restricoes = [];
        foreach (self::lista($valor['restriction_info'] ?? null) as $restricao) {
            $tipo = self::texto($restricao['restriction_type'] ?? null, 80);
            if (null !== $tipo) {
                $restricoes[] = $tipo;
            }
        }
        $violacao = \is_array($valor['violation_info'] ?? null) ? self::texto($valor['violation_info']['violation_type'] ?? null, 80) : null;

        return new MudancaNaConta($wabaId, $idDoAviso, $evento, $banimento, $restricoes, $violacao, $hora);
    }

    /** @param array<mixed> $valor */
    private function modelo(string $wabaId, string $idDoAviso, string $campo, array $valor, string $chaveDoValor, string $chaveDoDetalhe): ?MudancaNoModelo
    {
        $novo = self::texto($valor[$chaveDoValor] ?? null, 40);
        if (null === $novo) {
            return null;
        }

        return new MudancaNoModelo(
            $wabaId,
            $idDoAviso,
            $campo,
            $novo,
            self::texto($valor['message_template_id'] ?? null, 32),
            self::texto($valor['message_template_name'] ?? null, 512),
            self::texto($valor['message_template_language'] ?? null, 15),
            self::texto($valor[$chaveDoDetalhe] ?? null, 40),
        );
    }

    /**
     * O limite novo: `max_daily_conversations_per_business` (o atual, inteiro ou nível) e, nos avisos antigos,
     * `current_limit` (nível) ou `max_daily_conversation_per_phone` (inteiro, -1 = sem teto).
     *
     * @param array<mixed> $valor
     */
    private static function limite(array $valor): ?int
    {
        foreach (['max_daily_conversations_per_business', 'current_limit', 'max_daily_conversation_per_phone'] as $campo) {
            $limite = self::nivel($valor[$campo] ?? null);
            if (null !== $limite) {
                return $limite;
            }
        }

        return null;
    }

    private static function nivel(mixed $valor): ?int
    {
        if (\is_int($valor)) {
            return ($valor > 0 && $valor <= 1_000_000_000) || -1 === $valor ? $valor : null;
        }
        if (\is_string($valor)) {
            return self::NIVEIS[strtoupper(trim($valor))] ?? null;
        }

        return null;
    }

    /** A referência traz texto (`"DISABLE"`); aceita também lista (`["DISABLE"]`), pegando o primeiro. */
    private static function estadoDoBanimento(mixed $valor): ?string
    {
        if (\is_array($valor)) {
            $valor = array_values(array_filter($valor, 'is_string'))[0] ?? null;
        }

        return self::texto($valor, 30);
    }

    /** @return list<array<mixed>> */
    private static function lista(mixed $valor): array
    {
        return \is_array($valor) ? array_values(array_filter($valor, 'is_array')) : [];
    }

    /** A hora do aviso (`entry.time`, segundos desde 1970), para descartar o aviso da conta que chega fora de ordem. */
    private static function hora(mixed $valor): ?\DateTimeImmutable
    {
        if (!\is_int($valor) && !(\is_string($valor) && ctype_digit($valor))) {
            return null;
        }

        return (new \DateTimeImmutable('@' . (int) $valor))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function texto(mixed $valor, int $maximo): ?string
    {
        if (!\is_string($valor) && !\is_int($valor)) {
            return null;
        }
        $texto = trim((string) $valor);

        return '' === $texto ? null : mb_substr($texto, 0, $maximo);
    }
}
