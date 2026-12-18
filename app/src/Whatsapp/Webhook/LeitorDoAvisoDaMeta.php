<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;

/**
 * Lê o corpo do aviso da Meta (Cloud API, `object = whatsapp_business_account`, campo `messages`) e devolve só o que o
 * BlueJus usa: as mensagens recebidas e os carimbos das nossas. Roda no worker, depois de a assinatura conferir.
 *
 * Tudo vem de fora: cada campo é conferido pelo tipo e cortado no tamanho da coluna, e o que não tem a forma esperada é
 * ignorado sem derrubar o resto do corpo. Os outros campos do webhook (`account_update`, qualidade, modelos) são do
 * PR 4.1 e aqui são ignorados.
 */
final class LeitorDoAvisoDaMeta
{
    private const MAX_TEXTO = 4096;

    private const TIPOS_DE_MIDIA = [
        'image' => TipoDeMensagem::Imagem,
        'document' => TipoDeMensagem::Documento,
        'audio' => TipoDeMensagem::Audio,
        'video' => TipoDeMensagem::Video,
        'sticker' => TipoDeMensagem::Figurinha,
    ];

    /** @return list<EntradaDoAviso> */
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

        $entradas = [];
        foreach (self::lista($aviso['entry'] ?? null) as $entry) {
            $wabaId = self::texto($entry['id'] ?? null, 32);
            foreach (self::lista($entry['changes'] ?? null) as $change) {
                if ('messages' !== ($change['field'] ?? null) || !\is_array($change['value'] ?? null)) {
                    continue;
                }
                $entrada = $this->entrada($wabaId, $change['value']);
                if (null !== $entrada) {
                    $entradas[] = $entrada;
                }
            }
        }

        return $entradas;
    }

    /** @param array<mixed> $valor */
    private function entrada(?string $wabaId, array $valor): ?EntradaDoAviso
    {
        $metadata = \is_array($valor['metadata'] ?? null) ? $valor['metadata'] : [];
        $phoneNumberId = self::texto($metadata['phone_number_id'] ?? null, 32);
        if (null === $wabaId || null === $phoneNumberId) {
            return null;
        }

        $perfis = $this->perfis(self::lista($valor['contacts'] ?? null));
        $mensagens = [];
        foreach (self::lista($valor['messages'] ?? null) as $bruta) {
            $mensagem = $this->mensagem($bruta, $perfis);
            if (null !== $mensagem) {
                $mensagens[] = $mensagem;
            }
        }
        $status = [];
        foreach (self::lista($valor['statuses'] ?? null) as $bruto) {
            $carimbo = $this->status($bruto);
            if (null !== $carimbo) {
                $status[] = $carimbo;
            }
        }

        return [] === $mensagens && [] === $status ? null : new EntradaDoAviso($wabaId, $phoneNumberId, $mensagens, $status);
    }

    /**
     * O nome do perfil e o BSUID de cada remetente, por `wa_id` e por `user_id`.
     *
     * @param list<array<mixed>> $contatos
     *
     * @return array<string, array{nome: ?string, bsuid: ?string}>
     */
    private function perfis(array $contatos): array
    {
        $perfis = [];
        foreach ($contatos as $contato) {
            $perfil = \is_array($contato['profile'] ?? null) ? $contato['profile'] : [];
            $dados = ['nome' => self::texto($perfil['name'] ?? null, 120), 'bsuid' => self::texto($contato['user_id'] ?? null, 64)];
            foreach ([self::texto($contato['wa_id'] ?? null, 32), $dados['bsuid']] as $chave) {
                if (null !== $chave) {
                    $perfis[$chave] = $dados;
                }
            }
        }

        return $perfis;
    }

    /**
     * @param array<mixed>                                       $bruta
     * @param array<string, array{nome: ?string, bsuid: ?string}> $perfis
     */
    private function mensagem(array $bruta, array $perfis): ?MensagemRecebida
    {
        $wamid = self::texto($bruta['id'] ?? null, 128);
        $telefone = self::digitos($bruta['from'] ?? null);
        $bsuid = self::texto($bruta['from_user_id'] ?? null, 64);
        $momento = self::momento($bruta['timestamp'] ?? null);
        if (null === $wamid || null === $momento || (null === $telefone && null === $bsuid)) {
            return null;
        }
        $perfil = $perfis[$telefone ?? ''] ?? $perfis[$bsuid ?? ''] ?? ['nome' => null, 'bsuid' => null];
        $bsuid ??= $perfil['bsuid'];

        $tipoDaMeta = \is_string($bruta['type'] ?? null) ? $bruta['type'] : '';
        $corpo = \is_array($bruta[$tipoDaMeta] ?? null) ? $bruta[$tipoDaMeta] : [];
        $contexto = \is_array($bruta['context'] ?? null) ? $bruta['context'] : [];
        $midia = null;
        $contatos = null;
        $respondeA = self::texto($contexto['id'] ?? null, 128);

        if (isset(self::TIPOS_DE_MIDIA[$tipoDaMeta])) {
            $tipo = self::TIPOS_DE_MIDIA[$tipoDaMeta];
            $mediaId = self::texto($corpo['id'] ?? null, 64);
            if (null === $mediaId) {
                return null;
            }
            $midia = new MidiaRecebida(
                $mediaId,
                self::texto($corpo['mime_type'] ?? null, 100) ?? 'application/octet-stream',
                self::texto($corpo['filename'] ?? null, 255),
                self::texto($corpo['sha256'] ?? null, 100),
            );
            $texto = self::texto($corpo['caption'] ?? null, self::MAX_TEXTO);
        } else {
            [$tipo, $texto, $contatos, $alvo] = $this->semMidia($tipoDaMeta, $bruta, $corpo);
            $respondeA = $alvo ?? $respondeA;
        }

        return new MensagemRecebida(
            $wamid,
            $telefone,
            $bsuid,
            $perfil['nome'],
            $momento,
            $tipo,
            $texto,
            $midia,
            $respondeA,
            true === ($contexto['forwarded'] ?? false) || true === ($contexto['frequently_forwarded'] ?? false),
            $contatos,
        );
    }

    /**
     * Texto, contato, localização, reação, botão e o que o BlueJus ainda não mostra.
     *
     * @param array<mixed> $bruta
     * @param array<mixed> $corpo
     *
     * @return array{TipoDeMensagem, ?string, ?list<array{nome: string, telefones: list<string>}>, ?string}
     */
    private function semMidia(string $tipoDaMeta, array $bruta, array $corpo): array
    {
        return match ($tipoDaMeta) {
            'text' => [TipoDeMensagem::Texto, self::texto($corpo['body'] ?? null, self::MAX_TEXTO), null, null],
            'contacts' => [TipoDeMensagem::Contato, null, $this->contatos(self::lista($bruta['contacts'] ?? null)), null],
            'location' => [TipoDeMensagem::Localizacao, $this->localizacao($corpo), null, null],
            'reaction' => [TipoDeMensagem::Reacao, self::texto($corpo['emoji'] ?? null, 32), null, self::texto($corpo['message_id'] ?? null, 128)],
            'button' => [TipoDeMensagem::Texto, self::texto($corpo['text'] ?? null, self::MAX_TEXTO), null, null],
            'interactive' => [TipoDeMensagem::Texto, $this->respostaInterativa($corpo), null, null],
            default => [TipoDeMensagem::Sistema, null, null, null],
        };
    }

    /**
     * @param list<array<mixed>> $cartoes
     *
     * @return list<array{nome: string, telefones: list<string>}>
     */
    private function contatos(array $cartoes): array
    {
        $contatos = [];
        foreach ($cartoes as $cartao) {
            $nome = \is_array($cartao['name'] ?? null) ? self::texto($cartao['name']['formatted_name'] ?? null, 120) : null;
            $telefones = [];
            foreach (self::lista($cartao['phones'] ?? null) as $fone) {
                $numero = self::texto($fone['phone'] ?? null, 32) ?? self::texto($fone['wa_id'] ?? null, 32);
                if (null !== $numero) {
                    $telefones[] = $numero;
                }
            }
            if (null !== $nome || [] !== $telefones) {
                $contatos[] = ['nome' => $nome ?? '', 'telefones' => \array_slice($telefones, 0, 10)];
            }
        }

        return \array_slice($contatos, 0, 20);
    }

    /** @param array<mixed> $corpo */
    private function localizacao(array $corpo): ?string
    {
        $lat = $corpo['latitude'] ?? null;
        $lng = $corpo['longitude'] ?? null;
        $linhas = [self::texto($corpo['name'] ?? null, 200), self::texto($corpo['address'] ?? null, 300)];
        if ((\is_int($lat) || \is_float($lat)) && (\is_int($lng) || \is_float($lng))) {
            $linhas[] = \sprintf('%.6F,%.6F', $lat, $lng);
        }
        $texto = implode("\n", array_filter($linhas, static fn (?string $l): bool => null !== $l));

        return '' === $texto ? null : $texto;
    }

    /** @param array<mixed> $corpo */
    private function respostaInterativa(array $corpo): ?string
    {
        foreach (['button_reply', 'list_reply'] as $campo) {
            if (\is_array($corpo[$campo] ?? null)) {
                return self::texto($corpo[$campo]['title'] ?? null, self::MAX_TEXTO);
            }
        }

        return null;
    }

    /** @param array<mixed> $bruto */
    private function status(array $bruto): ?StatusRecebido
    {
        $wamid = self::texto($bruto['id'] ?? null, 128);
        $situacao = \is_string($bruto['status'] ?? null) ? SituacaoDaMensagem::daMeta($bruto['status']) : null;
        $momento = self::momento($bruto['timestamp'] ?? null);
        if (null === $wamid || null === $situacao || null === $momento) {
            return null;
        }
        $erro = self::lista($bruto['errors'] ?? null)[0] ?? [];
        $codigo = $erro['code'] ?? null;
        $detalhe = \is_array($erro['error_data'] ?? null) ? ($erro['error_data']['details'] ?? null) : null;

        return new StatusRecebido(
            $wamid,
            $situacao,
            $momento,
            \is_int($codigo) ? $codigo : null,
            self::texto($erro['title'] ?? $erro['message'] ?? $detalhe, 200),
        );
    }

    /**
     * Só os itens que são objetos JSON.
     *
     * @return list<array<mixed>>
     */
    private static function lista(mixed $valor): array
    {
        return \is_array($valor) ? array_values(array_filter($valor, 'is_array')) : [];
    }

    private static function texto(mixed $valor, int $maximo): ?string
    {
        if (!\is_string($valor) && !\is_int($valor)) {
            return null;
        }
        $texto = trim((string) $valor);

        return '' === $texto ? null : mb_substr($texto, 0, $maximo);
    }

    /** O `wa_id` vem só com dígitos; qualquer outra coisa é recusada (o normalizador confere o resto). */
    private static function digitos(mixed $valor): ?string
    {
        $texto = self::texto($valor, 32);

        return null !== $texto && 1 === preg_match('/^\d{8,15}$/', $texto) ? $texto : null;
    }

    /** O `timestamp` da Meta: segundos Unix, em texto. */
    private static function momento(mixed $valor): ?\DateTimeImmutable
    {
        $texto = self::texto($valor, 12);
        if (null === $texto || 1 !== preg_match('/^\d{9,11}$/', $texto)) {
            return null;
        }

        return (new \DateTimeImmutable('@' . $texto))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
