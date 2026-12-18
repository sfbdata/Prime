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
 *     <id>|<momento em UTC, Y-m-d\TH:i:s\Z>|<direção>|<tipo>|<id do autor ou vazio>|<situação ou vazio>|<apagada 1/0>|<sha256 dos anexos disponíveis, em ordem de id do anexo, unidos por ",", ou vazio>|<texto transcrito em base64, ou vazio se nulo ou apagada>
 *
 * O texto transcrito é o texto da mensagem com cada link de pacote (`/pacote/whatsapp/<64 hexadecimais>`) trocado por
 * `/pacote/whatsapp/[link protegido]` ({@see self::textoTranscrito()}): o token do pacote abre os anexos e não sai no
 * documento exportado. O PDF mostra o mesmo texto mascarado, então a impressão é a do texto como aparece no papel.
 *
 * Fuso: a coluna `momento` é gravada sem fuso; o Doctrine a lê no fuso padrão do PHP (America/Sao_Paulo no BlueJus) e
 * aqui ela é convertida para UTC. Recalcular a impressão direto do banco exige ler o `momento` no mesmo fuso
 * (America/Sao_Paulo) antes de converter para UTC. O texto em base64 não deixa o "|" ou a quebra de linha de uma
 * mensagem imitar a fronteira de outro campo.
 */
final class ImpressaoDoConteudo
{
    public const CABECALHO = 'BLUEJUS-WA-TRANSCRICAO|v1';
    public const LINK_PROTEGIDO = '/pacote/whatsapp/[link protegido]';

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

    /**
     * O texto da mensagem como vai para o registro exportado (PDF e impressão): o link do pacote sai sem o token. Nulo
     * continua nulo.
     */
    public static function textoTranscrito(?string $texto): ?string
    {
        return null === $texto ? null : (string) preg_replace('#/pacote/whatsapp/[a-f0-9]{64}#', self::LINK_PROTEGIDO, $texto);
    }

    /** @param list<AnexoDoWhatsapp> $anexos */
    private static function linha(MensagemDoWhatsapp $mensagem, array $anexos): string
    {
        $apagada = null !== $mensagem->getApagadaEm();
        $texto = self::textoTranscrito($mensagem->getTexto());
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
