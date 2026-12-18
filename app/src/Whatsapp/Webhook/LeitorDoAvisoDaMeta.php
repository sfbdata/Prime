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
 * ignorado sem derrubar o resto do corpo. A situação dos modelos (`message_template_status_update`, PR 2.5) sai por
 * {@see self::lerSituacoesDeModelo()}, que atualiza o modelo guardado; os campos da conta (`account_update`, limite e os
 * mesmos avisos de modelo, para a trilha) são lidos pelo {@see LeitorDosAvisosDaConta} (PR 4.1).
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

    /**
     * Os avisos de situação de modelo (`field = message_template_status_update`, B8) do mesmo corpo. Vêm por conta
     * (`entry.id` é o `waba_id`), sem número: quem grava acha o escritório pela conta e pelo id do modelo.
     *
     * @return list<SituacaoDeModeloRecebida>
     */
    public function lerSituacoesDeModelo(string $corpo): array
    {
        try {
            $aviso = json_decode($corpo, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!\is_array($aviso) || 'whatsapp_business_account' !== ($aviso['object'] ?? null)) {
            return [];
        }
        $situacoes = [];
        foreach (self::lista($aviso['entry'] ?? null) as $entry) {
            $wabaId = self::texto($entry['id'] ?? null, 32);
            $momento = self::momento($entry['time'] ?? null);
            foreach (self::lista($entry['changes'] ?? null) as $change) {
                $valor = $change['value'] ?? null;
                if (null === $wabaId || 'message_template_status_update' !== ($change['field'] ?? null) || !\is_array($valor)) {
                    continue;
                }
                $metaId = self::texto($valor['message_template_id'] ?? null, 32);
                $evento = self::texto($valor['event'] ?? null, 32);
                if (null !== $metaId && null !== $evento) {
                    $situacoes[] = new SituacaoDeModeloRecebida($wabaId, $metaId, strtoupper($evento), self::texto($valor['reason'] ?? null, 255), $momento);
                }
            }
        }

        return $situacoes;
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

        $tipoDaMeta = \is_string($bruta['type'] ?? null) ? $bruta['type'] : '';
        $corpo = \is_array($bruta[$tipoDaMeta] ?? null) ? $bruta[$tipoDaMeta] : [];
        $contexto = \is_array($bruta['context'] ?? null) ? $bruta['context'] : [];
        $conteudo = isset(self::TIPOS_DE_MIDIA[$tipoDaMeta])
            ? $this->comMidia(self::TIPOS_DE_MIDIA[$tipoDaMeta], $corpo)
            : $this->semMidia($tipoDaMeta, $bruta, $corpo);
        if (null === $conteudo) {
            return null;
        }

        return new MensagemRecebida(
            $wamid,
            $telefone,
            $bsuid ?? $perfil['bsuid'],
            $perfil['nome'],
            $momento,
            $conteudo,
            self::texto($contexto['id'] ?? null, 128),
            true === ($contexto['forwarded'] ?? false) || true === ($contexto['frequently_forwarded'] ?? false),
        );
    }

    /**
     * Foto, documento, áudio, vídeo e figurinha: só a referência da Meta (o arquivo é baixado depois). Sem o id da
     * mídia não há o que baixar, e a mensagem é descartada.
     *
     * @param array<mixed> $corpo
     */
    private function comMidia(TipoDeMensagem $tipo, array $corpo): ?ConteudoDaMensagem
    {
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

        return new ConteudoDaMensagem($tipo, self::texto($corpo['caption'] ?? null, self::MAX_TEXTO), $midia);
    }

    /**
     * Texto, contato, localização, reação, botão e o que o BlueJus ainda não mostra.
     *
     * A reação guarda o emoji no texto e o wamid da mensagem a que se refere (B10); emoji vazio é a pessoa tirando a
     * reação, e fica guardado assim (texto nulo).
     *
     * @param array<mixed> $bruta
     * @param array<mixed> $corpo
     */
    private function semMidia(string $tipoDaMeta, array $bruta, array $corpo): ConteudoDaMensagem
    {
        return match ($tipoDaMeta) {
            'text' => new ConteudoDaMensagem(TipoDeMensagem::Texto, self::texto($corpo['body'] ?? null, self::MAX_TEXTO)),
            'contacts' => new ConteudoDaMensagem(TipoDeMensagem::Contato, contatos: $this->contatos(self::lista($bruta['contacts'] ?? null))),
            'location' => $this->localizacao($corpo),
            'reaction' => new ConteudoDaMensagem(
                TipoDeMensagem::Reacao,
                self::texto($corpo['emoji'] ?? null, 32),
                reageAWamid: self::texto($corpo['message_id'] ?? null, 128),
            ),
            'button' => new ConteudoDaMensagem(TipoDeMensagem::Texto, self::texto($corpo['text'] ?? null, self::MAX_TEXTO)),
            'interactive' => new ConteudoDaMensagem(TipoDeMensagem::Texto, $this->respostaInterativa($corpo)),
            default => new ConteudoDaMensagem(TipoDeMensagem::Sistema),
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

    /**
     * O lugar que o cliente mandou (B10): latitude e longitude, nome e endereço, guardados à parte para o cartão com
     * "Abrir no mapa". Coordenada fora da faixa ou ausente não vira lugar; o nome e o endereço vão também para o texto,
     * onde a busca da central os acha.
     *
     * @param array<mixed> $corpo
     */
    private function localizacao(array $corpo): ConteudoDaMensagem
    {
        $nome = self::texto($corpo['name'] ?? null, 200);
        $endereco = self::texto($corpo['address'] ?? null, 300);
        $lat = self::numero($corpo['latitude'] ?? null);
        $lng = self::numero($corpo['longitude'] ?? null);
        $lugar = null;
        if (null !== $lat && null !== $lng && abs($lat) <= 90.0 && abs($lng) <= 180.0) {
            $lugar = ['latitude' => $lat, 'longitude' => $lng, 'nome' => $nome, 'endereco' => $endereco];
        }
        $texto = implode("\n", array_filter([$nome, $endereco], static fn (?string $l): bool => null !== $l));

        return new ConteudoDaMensagem(TipoDeMensagem::Localizacao, '' === $texto ? null : $texto, localizacao: $lugar);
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

    private static function numero(mixed $valor): ?float
    {
        if (\is_int($valor) || \is_float($valor)) {
            return is_finite((float) $valor) ? (float) $valor : null;
        }

        return \is_string($valor) && is_numeric($valor) ? (float) $valor : null;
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
