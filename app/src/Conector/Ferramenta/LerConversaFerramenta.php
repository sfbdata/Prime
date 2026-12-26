<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\UseCase\AbrirConversaDaCentralUseCase;

/**
 * `ler_conversa` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8 da spec whatsapp-api-oficial-1812, B12). Só leitura.
 * O histórico de uma conversa, como a central o abre ({@see AbrirConversaDaCentralUseCase}): as
 * {@see AbrirConversaDaCentralUseCase::LIMITE_DE_MENSAGENS} últimas mensagens, com as notas internas e os anexos.
 *
 * As mesmas consultas do UseCase da tela, mas não a saída dele: ela traz a URL do anexo e o telefone do contato
 * compartilhado, que não saem pelo conector. Do anexo saem só nome, tipo e tamanho; do contato, só o primeiro nome.
 * Conversa de outro escritório ou que a pessoa não vê: "não encontrado"; ligada a pasta em segredo de justiça: recusa.
 * A página 1 traz as mensagens mais recentes; a seguinte, as mais antigas.
 */
final class LerConversaFerramenta implements FerramentaDoConector
{
    public const NOME = 'ler_conversa';

    public const ORCAMENTO_POR_PAGINA = 35_000;
    public const ITENS_POR_PAGINA = 100;

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly MensagemDoWhatsappRepository $mensagens,
        private readonly GuardaDeEnvioDoWhatsapp $guardaDeEnvio,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Ler uma conversa do WhatsApp';
    }

    public function descricao(): string
    {
        return 'Abre o histórico de uma conversa do WhatsApp (conversa_id, veja ler_conversas), com as notas internas da equipe (de: nota) e os anexos. '
            . 'Do anexo saem só o nome, o tipo e o tamanho, nunca o conteúdo. Do contato sai só o primeiro nome, nunca o telefone. '
            . 'A página 1 traz as mensagens mais recentes; peça as mais antigas em "pagina". Conversa que a pessoa não vê responde "não encontrado"; '
            . 'conversa ligada a pasta em segredo de justiça não sai pelo conector. ' . ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO;
    }

    public function esquemaDeEntrada(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'conversa_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'O id da conversa (veja ler_conversas).'],
                'pagina' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A página do histórico; 1 (padrão) é a das mais recentes.'],
            ],
            'required' => ['conversa_id'],
            'additionalProperties' => false,
        ];
    }

    public function executar(array $argumentos, ChamadaDoConector $chamada): RespostaDaFerramenta
    {
        ConversasDoWhatsappNoConector::exigirCampos($argumentos, ['conversa_id', 'pagina']);
        $conversaId = ConversasDoWhatsappNoConector::conversaId($argumentos);
        $pagina = ConversasDoWhatsappNoConector::paginaPedida($argumentos);
        $conversa = $this->whatsapp->conversa($chamada, self::NOME, $conversaId);

        $escritorio = $chamada->contexto->escritorio;
        $mensagens = $this->mensagens->ultimasDaConversa($conversa, AbrirConversaDaCentralUseCase::LIMITE_DE_MENSAGENS);
        $anexos = $this->mensagens->anexosDas($escritorio, array_map(static fn (MensagemDoWhatsapp $m): int => (int) $m->getId(), $mensagens));
        $todas = array_map(fn (MensagemDoWhatsapp $m): array => $this->whatsapp->mensagem($escritorio, $m, $anexos[(int) $m->getId()] ?? null), $mensagens);
        [$daPagina, $proxima] = ConversasDoWhatsappNoConector::paginaDoFim($todas, $pagina, self::ORCAMENTO_POR_PAGINA, self::ITENS_POR_PAGINA);

        return new RespostaDaFerramenta(
            [
                'conversa' => $this->cabecalho($conversa, $chamada),
                'pagina' => $pagina,
                'total_de_mensagens' => \count($todas),
                'mensagens' => $daPagina,
                'aviso' => ConversasDoWhatsappNoConector::AVISO_DE_TERCEIRO,
            ],
            $proxima,
            ['mensagens' => \count($daPagina)],
            ['conversa' => [$conversaId]],
        );
    }

    /** @return array<string, mixed> */
    private function cabecalho(ConversaDoWhatsapp $conversa, ChamadaDoConector $chamada): array
    {
        $escritorio = $chamada->contexto->escritorio;
        $responsavel = $conversa->getResponsavel();

        return [
            'conversa_id' => (int) $conversa->getId(),
            'contato' => $this->whatsapp->contato($conversa, $escritorio),
            'situacao' => ApresentacaoDaCentral::situacao($conversa)['texto'],
            'responsavel' => $responsavel === null ? null : $this->whatsapp->rotulo($escritorio, $responsavel->getFullName(), 'Sem nome'),
            'e_minha' => $responsavel !== null && $responsavel->getId() === $chamada->contexto->pessoa->getId(),
            'pasta' => $this->whatsapp->pasta($chamada, $conversa),
            'bloqueado' => $conversa->getContato()->estaBloqueado(),
            'janela_de_24_horas_aberta' => $this->guardaDeEnvio->janelaAberta($conversa),
            'janela_fecha_em' => ConversasDoWhatsappNoConector::data($this->guardaDeEnvio->janelaFechaEm($conversa)),
            'atendimento' => $conversa->getAtendimentoAtual()?->getProtocolo(),
        ];
    }
}
