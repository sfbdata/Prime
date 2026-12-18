<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;

/**
 * A busca da central (desenho 22, L1315 a L1346): só nas conversas que a pessoa vê, em quatro grupos de até 14 itens.
 * Conversa: o nome tem o termo, ou o telefone tem os dígitos do termo quando ele traz 4 dígitos ou mais. Mensagem: o
 * texto tem o termo. Documento e foto: o nome do arquivo tem o termo.
 */
final readonly class BuscaDaCentral
{
    public const POR_GRUPO = 14;

    public function __construct(private MensagemDoWhatsappRepository $mensagens)
    {
    }

    /**
     * @param list<array<string, mixed>> $itens as conversas visíveis, já no formato da lista
     *
     * @return array<string, array{total: int, itens: list<array<string, mixed>>}>
     */
    public function buscar(Tenant $tenant, array $itens, string $termo): array
    {
        $porId = [];
        foreach ($itens as $item) {
            $porId[(int) $item['id']] = $item;
        }
        $mensagens = $this->mensagens->comOTexto($tenant, array_keys($porId), $termo, self::POR_GRUPO);
        [$documentos, $fotos] = $this->anexos($tenant, $porId, $termo);

        return [
            'conversas' => self::grupo($this->conversas($itens, $termo)),
            'mensagens' => [
                'total' => $mensagens['total'],
                'itens' => array_map(fn (MensagemDoWhatsapp $m): array => $this->mensagem($m, $porId, $termo), $mensagens['itens']),
            ],
            'documentos' => self::grupo($documentos),
            'fotos' => self::grupo($fotos),
        ];
    }

    /**
     * @param list<array<string, mixed>> $itens
     *
     * @return list<array<string, mixed>>
     */
    private function conversas(array $itens, string $termo): array
    {
        $minusculo = mb_strtolower($termo);
        $digitos = (string) preg_replace('/\D/', '', $termo);
        $achadas = array_filter($itens, static fn (array $c): bool => str_contains(mb_strtolower((string) $c['nome']), $minusculo)
            || (\strlen($digitos) > 3 && str_contains((string) preg_replace('/\D/', '', (string) $c['telefone']), $digitos)));

        return array_values(array_map(static fn (array $c): array => [
            'conversaId' => $c['id'],
            'titulo' => $c['nome'],
            'sub' => $c['telefone'],
            'momento' => $c['ultimaEm'],
        ], $achadas));
    }

    /**
     * @param array<int, array<string, mixed>> $porId
     *
     * @return array<string, mixed>
     */
    private function mensagem(MensagemDoWhatsapp $mensagem, array $porId, string $termo): array
    {
        $conversaId = (int) $mensagem->getConversa()->getId();
        $prefixo = match ($mensagem->getDirecao()) {
            DirecaoDaMensagem::Nota => 'Nota: ',
            DirecaoDaMensagem::Saida => 'Você: ',
            default => '',
        };

        return [
            'conversaId' => $conversaId,
            'mensagemId' => $mensagem->getId(),
            'titulo' => $porId[$conversaId]['nome'] ?? '',
            'sub' => $prefixo . self::corte((string) $mensagem->getTexto(), $termo),
            'momento' => $mensagem->getMomento()->format(\DATE_ATOM),
            'nota' => DirecaoDaMensagem::Nota === $mensagem->getDirecao(),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $porId
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function anexos(Tenant $tenant, array $porId, string $termo): array
    {
        $documentos = [];
        $fotos = [];
        foreach ($this->mensagens->anexosComONome($tenant, array_keys($porId), $termo) as $anexo) {
            $item = self::anexo($anexo, $porId);
            if (str_starts_with($anexo->getMime(), 'image/') || str_starts_with($anexo->getMime(), 'video/')) {
                $fotos[] = $item;
                continue;
            }
            $documentos[] = $item;
        }

        return [$documentos, $fotos];
    }

    /**
     * @param array<int, array<string, mixed>> $porId
     *
     * @return array<string, mixed>
     */
    private static function anexo(AnexoDoWhatsapp $anexo, array $porId): array
    {
        $mensagem = $anexo->getMensagem();
        $conversaId = (int) $mensagem->getConversa()->getId();
        $sentido = DirecaoDaMensagem::Entrada === $mensagem->getDirecao() ? 'recebido' : 'enviado';

        return [
            'conversaId' => $conversaId,
            'titulo' => $anexo->getNomeOriginal() ?? 'arquivo',
            'sub' => ($porId[$conversaId]['nome'] ?? '') . ' · ' . $sentido,
            'momento' => $mensagem->getMomento()->format(\DATE_ATOM),
        ];
    }

    /**
     * @param list<array<string, mixed>> $itens
     *
     * @return array{total: int, itens: list<array<string, mixed>>}
     */
    private static function grupo(array $itens): array
    {
        return ['total' => \count($itens), 'itens' => \array_slice($itens, 0, self::POR_GRUPO)];
    }

    /** O trecho do desenho (`corte`, L1319): começa 24 caracteres antes do achado, cerca de 76, com reticências. */
    private static function corte(string $texto, string $termo): string
    {
        $texto = (string) preg_replace('/\s+/', ' ', $texto);
        $posicao = mb_stripos($texto, $termo);
        $inicio = false === $posicao ? 0 : max(0, $posicao - 24);
        $trecho = mb_substr($texto, $inicio, 76);

        return ($inicio > 0 ? '…' : '') . $trecho . ($inicio + 76 < mb_strlen($texto) ? '…' : '');
    }
}
