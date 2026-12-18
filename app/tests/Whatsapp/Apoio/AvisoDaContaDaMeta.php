<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

/**
 * Os corpos de exemplo da documentação da Meta (Cloud API, referência dos webhooks `account_update`,
 * `phone_number_quality_update`, `business_capability_update`, `message_template_status_update`,
 * `message_template_quality_update` e `template_category_update`), com o id da conta trocado pelo do teste.
 */
final class AvisoDaContaDaMeta
{
    /** O `entry.time` padrão dos avisos de exemplo (segundos desde 1970). */
    public const HORA = 1748454394;

    /** @param array<string, mixed> $valor */
    public static function corpo(string $wabaId, string $campo, array $valor, int $hora = self::HORA): string
    {
        return json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => $wabaId, 'time' => $hora, 'changes' => [['value' => $valor, 'field' => $campo]]]],
        ], \JSON_THROW_ON_ERROR);
    }

    public static function limiteDoNumero(string $wabaId, string $nivel = 'TIER_UNLIMITED'): string
    {
        return self::corpo($wabaId, 'phone_number_quality_update', [
            'display_phone_number' => '15550783881',
            'event' => 'THROUGHPUT_UPGRADE',
            'current_limit' => $nivel,
        ]);
    }

    public static function limiteDoPortfolio(string $wabaId, int|string $limite = 2000): string
    {
        return self::corpo($wabaId, 'business_capability_update', [
            'max_daily_conversations_per_business' => $limite,
            'max_phone_numbers_per_waba' => 25,
        ]);
    }

    public static function contaTravada(string $wabaId, string $estado = 'DISABLE', int $hora = self::HORA): string
    {
        return self::corpo($wabaId, 'account_update', [
            'event' => 'DISABLED_UPDATE',
            'ban_info' => ['waba_ban_state' => $estado, 'waba_ban_date' => 'April 17, 2025'],
        ], $hora);
    }

    public static function contaApagada(string $wabaId, int $hora = self::HORA): string
    {
        return self::corpo($wabaId, 'account_update', ['event' => 'ACCOUNT_DELETED'], $hora);
    }

    public static function contaRestringida(string $wabaId): string
    {
        return self::corpo($wabaId, 'account_update', [
            'event' => 'ACCOUNT_RESTRICTION',
            'restriction_info' => [
                ['restriction_type' => 'RESTRICTED_BIZ_INITIATED_MESSAGING', 'expiration' => 1641330498],
                ['restriction_type' => 'RESTRICTED_ADD_PHONE_NUMBER_ACTION', 'expiration' => 1641330498],
            ],
        ]);
    }

    public static function violacao(string $wabaId): string
    {
        return self::corpo($wabaId, 'account_update', ['event' => 'ACCOUNT_VIOLATION', 'violation_info' => ['violation_type' => 'ADULT']]);
    }

    public static function paisDaConta(string $wabaId): string
    {
        return self::corpo($wabaId, 'account_update', ['country' => 'IN', 'event' => 'BUSINESS_PRIMARY_LOCATION_COUNTRY_UPDATE']);
    }

    public static function modeloRecusado(string $wabaId): string
    {
        return self::corpo($wabaId, 'message_template_status_update', [
            'event' => 'REJECTED',
            'message_template_id' => 1689556908129835,
            'message_template_name' => 'abandoned_cart',
            'message_template_language' => 'en',
            'reason' => 'INVALID_FORMAT',
            'message_template_category' => 'MARKETING',
            'rejection_info' => ['reason' => 'Your template has parameters placed next to each other.', 'recommendation' => 'Separate parameters.'],
        ]);
    }

    public static function qualidadeDoModelo(string $wabaId): string
    {
        return self::corpo($wabaId, 'message_template_quality_update', [
            'previous_quality_score' => 'GREEN',
            'new_quality_score' => 'YELLOW',
            'message_template_id' => 806312974732579,
            'message_template_name' => 'welcome_template',
            'message_template_language' => 'en-US',
        ]);
    }

    public static function categoriaDoModelo(string $wabaId): string
    {
        return self::corpo($wabaId, 'template_category_update', [
            'message_template_id' => 278077987957091,
            'message_template_name' => 'welcome_template',
            'message_template_language' => 'en-US',
            'previous_category' => 'UTILITY',
            'new_category' => 'MARKETING',
        ]);
    }
}
