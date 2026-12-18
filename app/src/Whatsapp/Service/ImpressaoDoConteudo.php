<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoAnexo;

/**
 * A impressão digital SHA-256 do conteúdo transcrito no registro exportado (`whatsapp_registro_exportado.sha256_conteudo`,
 * a que o selo do PDF mostra). Formato canônico, versão 1, para quem quiser recalcular:
 *
 * Texto UTF-8, linhas unidas por "\n", sem "\n" no fim; `hash('sha256', texto)` em hexadecimal minúsculo.
 *
 *     BLUEJUS-WA-TRANSCRICAO|v1
 *     escritorio|<id do escritório>
 *     conversa|<id da conversa>
 *     contato|<telefone E.164 do contato, ou vazio>
 *     notas|<1 com notas internas, 0 sem>
 *     mensagens|<quantidade de mensagens transcritas>
 *
 * e uma linha por mensagem transcrita, na ordem (momento, depois id):
 *
 *     <id>|<momento em UTC, Y-m-d\TH:i:s\Z>|<direção>|<tipo>|<id do autor ou vazio>|<situação ou vazio>|<apagada 1/0>|<sha256 dos anexos disponíveis, em ordem de id do anexo, unidos por ",", ou vazio>|<texto em base64, ou vazio se nulo ou apagada>
 *
 * O momento vai em UTC: o fuso do servidor não muda a impressão. O texto em base64 não deixa o "|" ou a quebra de linha
 * de uma mensagem imitar a fronteira de outro campo.
 */
final class ImpressaoDoConteudo
{
    public const CABECALHO = 'BLUEJUS-WA-TRANSCRICAO|v1';

    private function __construct()
    {
    }

    /**
     * @param list<MensagemDoWhatsapp>               $mensagens  as transcritas, já na ordem e já sem as notas quando for o caso
     * @param array<int, list<AnexoDoWhatsapp>>      $anexos     por id de mensagem
     */
    public static function calcular(ConversaDoWhatsapp $conversa, array $mensagens, array $anexos, bool $comNotas): string
    {
        return hash('sha256', self::texto($conversa, $mensagens, $anexos, $comNotas));
    }

    /**
     * @param list<MensagemDoWhatsapp>          $mensagens
     * @param array<int, list<AnexoDoWhatsapp>> $anexos
     */
    public static function texto(ConversaDoWhatsapp $conversa, array $mensagens, array $anexos, bool $comNotas): string
    {
        $linhas = [
            self::CABECALHO,
            'escritorio|' . $conversa->getTenant()?->getId(),
            'conversa|' . $conversa->getId(),
            'contato|' . ($conversa->getContato()->getTelefoneE164() ?? ''),
            'notas|' . ($comNotas ? '1' : '0'),
            'mensagens|' . \count($mensagens),
        ];
        foreach ($mensagens as $mensagem) {
            $linhas[] = self::linha($mensagem, $anexos[(int) $mensagem->getId()] ?? []);
        }

        return implode("\n", $linhas);
    }

    /** @param list<AnexoDoWhatsapp> $anexos */
    private static function linha(MensagemDoWhatsapp $mensagem, array $anexos): string
    {
        $apagada = null !== $mensagem->getApagadaEm();
        $texto = $mensagem->getTexto();
        usort($anexos, static fn (AnexoDoWhatsapp $a, AnexoDoWhatsapp $b): int => (int) $a->getId() <=> (int) $b->getId());
        $hashes = [];
        foreach ($anexos as $anexo) {
            if (SituacaoDoAnexo::Disponivel === $anexo->getSituacao() && null !== $anexo->getSha256()) {
                $hashes[] = $anexo->getSha256();
            }
        }

        return implode('|', [
            (string) $mensagem->getId(),
            $mensagem->getMomento()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            $mensagem->getDirecao()->value,
            $mensagem->getTipo()->value,
            (string) $mensagem->getAutor()?->getId(),
            (string) $mensagem->getSituacao()?->value,
            $apagada ? '1' : '0',
            implode(',', $hashes),
            $apagada || null === $texto ? '' : base64_encode($texto),
        ]);
    }
}
