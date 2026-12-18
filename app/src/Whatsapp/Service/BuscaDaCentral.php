<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;

/**
 * A busca da central (desenho 22, L1315 a L1346): só nas conversas que a pessoa vê, em quatro grupos de até 14 itens.
 * Conversa: o nome tem o termo, ou o telefone tem os dígitos do termo quando ele traz 4 dígitos ou mais. Mensagem: o
 * texto tem o termo. Documento e foto: o nome do arquivo tem o termo.
 */
final readonly class BuscaDaCentral
{
    public const POR_GRUPO = 14;

    public function __construct(
        private MensagemDoWhatsappRepository $mensagens,
        private ConversaDoWhatsappRepository $conversas,
        private ApresentacaoDaCentral $apresentacao,
    ) {
    }

    /**
     * @param list<int> $ids as conversas que a pessoa vê, todas (a busca não para nas 300 da tela)
     *
     * @return array<string, array{total: int, itens: list<array<string, mixed>>}>
     */
    public function buscar(Tenant $tenant, User $eu, array $ids, string $termo): array
    {
        $conversas = $this->conversas->comONomeOuTelefone($tenant, $ids, $termo, self::POR_GRUPO);
        $mensagens = $this->mensagens->comOTexto($tenant, $ids, $termo, self::POR_GRUPO);
        [$documentos, $fotos] = $this->anexos($tenant, $eu, $ids, $termo);

        return [
            'conversas' => [
                'total' => $conversas['total'],
                'itens' => array_map(fn (ConversaDoWhatsapp $c): array => $this->conversa($c, $eu), $conversas['itens']),
            ],
            'mensagens' => [
                'total' => $mensagens['total'],
                'itens' => array_map(fn (MensagemDoWhatsapp $m): array => $this->mensagem($m, $eu, $termo), $mensagens['itens']),
            ],
            'documentos' => self::grupo($documentos),
            'fotos' => self::grupo($fotos),
        ];
    }

    /** @return array<string, mixed> */
    private function conversa(ConversaDoWhatsapp $conversa, User $eu): array
    {
        $item = $this->apresentacao->item($conversa, $eu, null, 0);

        return [
            'conversaId' => $item['id'],
            'titulo' => $item['nome'],
            'sub' => $item['telefone'],
            'momento' => $item['ultimaEm'],
        ];
    }

    /** O nome que a lista mostra para a conversa. */
    private function nome(ConversaDoWhatsapp $conversa, User $eu): string
    {
        return (string) $this->apresentacao->item($conversa, $eu, null, 0)['nome'];
    }

    /** @return array<string, mixed> */
    private function mensagem(MensagemDoWhatsapp $mensagem, User $eu, string $termo): array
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
            'titulo' => $this->nome($mensagem->getConversa(), $eu),
            'sub' => $prefixo . self::corte((string) $mensagem->getTexto(), $termo),
            'momento' => $mensagem->getMomento()->format(\DATE_ATOM),
            'nota' => DirecaoDaMensagem::Nota === $mensagem->getDirecao(),
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function anexos(Tenant $tenant, User $eu, array $ids, string $termo): array
    {
        $documentos = [];
        $fotos = [];
        foreach ($this->mensagens->anexosComONome($tenant, $ids, $termo) as $anexo) {
            $item = $this->anexo($anexo, $eu);
            if (str_starts_with($anexo->getMime(), 'image/') || str_starts_with($anexo->getMime(), 'video/')) {
                $fotos[] = $item;
                continue;
            }
            $documentos[] = $item;
        }

        return [$documentos, $fotos];
    }

    /** @return array<string, mixed> */
    private function anexo(AnexoDoWhatsapp $anexo, User $eu): array
    {
        $mensagem = $anexo->getMensagem();
        $conversaId = (int) $mensagem->getConversa()->getId();
        $sentido = DirecaoDaMensagem::Entrada === $mensagem->getDirecao() ? 'recebido' : 'enviado';

        return [
            'conversaId' => $conversaId,
            'titulo' => $anexo->getNomeOriginal() ?? 'arquivo',
            'sub' => $this->nome($mensagem->getConversa(), $eu) . ' · ' . $sentido,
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
