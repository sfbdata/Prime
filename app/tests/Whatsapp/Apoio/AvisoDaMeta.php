<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

/**
 * Monta corpos de aviso no formato da Cloud API, para os testes do webhook e do recebimento.
 */
final class AvisoDaMeta
{
    /**
     * @param list<array<string, mixed>> $mensagens
     * @param list<array<string, mixed>> $status
     * @param list<array<string, mixed>> $contatos
     *
     * @return array<string, mixed>
     */
    public static function entrada(string $wabaId, string $phoneNumberId, array $mensagens = [], array $status = [], array $contatos = []): array
    {
        $valor = ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '556130000000', 'phone_number_id' => $phoneNumberId]];
        if ([] !== $contatos) {
            $valor['contacts'] = $contatos;
        }
        if ([] !== $mensagens) {
            $valor['messages'] = $mensagens;
        }
        if ([] !== $status) {
            $valor['statuses'] = $status;
        }

        return ['id' => $wabaId, 'changes' => [['field' => 'messages', 'value' => $valor]]];
    }

    /** @param list<array<string, mixed>> $entradas */
    public static function corpo(array $entradas): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => $entradas], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    public static function texto(string $wamid, string $de, string $texto, int $timestamp = 1766059200): array
    {
        return ['from' => $de, 'id' => $wamid, 'timestamp' => (string) $timestamp, 'type' => 'text', 'text' => ['body' => $texto]];
    }

    /** @return array<string, mixed> */
    public static function imagem(string $wamid, string $de, string $mediaId, ?string $legenda = null): array
    {
        $imagem = ['id' => $mediaId, 'mime_type' => 'image/jpeg', 'sha256' => 'abc'];
        if (null !== $legenda) {
            $imagem['caption'] = $legenda;
        }

        return ['from' => $de, 'id' => $wamid, 'timestamp' => '1766059200', 'type' => 'image', 'image' => $imagem];
    }

    /** @return array<string, mixed> */
    public static function contato(string $waId, string $nome, ?string $bsuid = null): array
    {
        $contato = ['profile' => ['name' => $nome], 'wa_id' => $waId];
        if (null !== $bsuid) {
            $contato['user_id'] = $bsuid;
        }

        return $contato;
    }

    /** @return array<string, mixed> */
    public static function status(string $wamid, string $status, ?int $codigoDeErro = null): array
    {
        $carimbo = ['id' => $wamid, 'status' => $status, 'timestamp' => '1766059260', 'recipient_id' => '5561999998888'];
        if (null !== $codigoDeErro) {
            $carimbo['errors'] = [['code' => $codigoDeErro, 'title' => 'Fora da janela de 24 horas']];
        }

        return $carimbo;
    }
}
