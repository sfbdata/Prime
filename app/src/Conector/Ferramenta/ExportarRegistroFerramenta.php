<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Conector\Service\ServidorDeAutorizacao;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\UseCase\ExportarConversaDoWhatsappUseCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * `exportar_registro` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8b da spec whatsapp-api-oficial-1812, B12; desenho
 * 22, lista `mcpL`: "Gera o documento com selo e código de validação para juntar à pasta").
 *
 * Gravação direta (6.6: acrescenta, não apaga nada): o mesmo {@see ExportarConversaDoWhatsappUseCase} do "Exportar" da
 * central, que gera o PDF com selo, grava o registro, deixa a nota "Registro exportado" na conversa e escreve a trilha.
 * Notas internas só entram com `com_notas` verdadeiro (padrão falso: o documento vai para a pasta e pode sair do
 * escritório).
 *
 * Antes do UseCase, as travas, a B4 sem o passe do primário e o segredo de justiça de toda ferramenta do WhatsApp
 * ({@see ConversasDoWhatsappNoConector}). Como na central, exportar não é escrever na conversa: quem a vê, exporta, mesmo
 * que outra pessoa a conduza. O PDF não vai na resposta: sai o código, o endereço público de validação e o endereço
 * para baixar no BlueJus (com login).
 *
 * Cada chamada gera um PDF, uma nota na conversa e uma linha na trilha: um app de I.A. em laço encheria a conversa.
 * Por isso há limite por pessoa no escritório, no limitador da central (`whatsapp_responder`, 20 por minuto) com chave
 * própria, separada da do envio; passou, recusa com {@see LIMITE} e nada é gerado.
 */
final class ExportarRegistroFerramenta implements FerramentaDoConector
{
    public const NOME = 'exportar_registro';
    public const MOTIVO_LIMITE = 'limite_de_exportacao';
    public const LIMITE = 'Muitos registros do WhatsApp gerados em pouco tempo. Aguarde um minuto e tente de novo.';

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly ExportarConversaDoWhatsappUseCase $exportar,
        private readonly UrlGeneratorInterface $urls,
        private readonly RateLimiterFactoryInterface $whatsappResponderLimiter,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Exportar o registro do atendimento do WhatsApp';
    }

    public function descricao(): string
    {
        return 'Gera o registro de uma conversa do WhatsApp (conversa_id) em PDF, com selo e código de validação, para juntar à pasta. '
            . 'Grava na hora, com a pessoa conectada como autora, e deixa a nota "Registro exportado" na conversa. '
            . 'As notas internas só entram com com_notas = true. Há limite de registros por minuto, por pessoa. Devolve o código, o endereço público de validação e o endereço para baixar o PDF no BlueJus (pede login); o PDF não vem na resposta. '
            . 'Conversa que a pessoa não vê responde "não encontrado"; conversa ligada a pasta em segredo de justiça não sai pelo conector.';
    }

    public function esquemaDeEntrada(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'conversa_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'O id da conversa (veja ler_conversas).'],
                'com_notas' => ['type' => 'boolean', 'description' => 'Incluir as notas internas da equipe no documento. Padrão: não.'],
            ],
            'required' => ['conversa_id'],
            'additionalProperties' => false,
        ];
    }

    public function executar(array $argumentos, ChamadaDoConector $chamada): RespostaDaFerramenta
    {
        // Segunda camada: a `ScopePolicy` já deu 403 antes do SDK a quem não tem `mcp:escrita` (5.1).
        if (!$chamada->temEscopo(ServidorDeAutorizacao::ESCOPO_ESCRITA)) {
            throw ErroDaFerramenta::semPermissao();
        }
        ConversasDoWhatsappNoConector::exigirCampos($argumentos, ['conversa_id', 'com_notas']);
        $conversaId = ConversasDoWhatsappNoConector::conversaId($argumentos);
        $comNotas = self::comNotas($argumentos);
        $this->whatsapp->conversa($chamada, self::NOME, $conversaId);
        $this->exigirLimite($chamada);

        try {
            $registro = $this->exportar->executar($chamada->contexto->pessoa, $chamada->contexto->escritorio, $conversaId, $comNotas);
        } catch (ConversaNaoEncontrada) {
            throw ErroDaFerramenta::naoEncontrado();
        }

        return new RespostaDaFerramenta(
            [
                'estado' => 'gerado',
                'conversa_id' => $conversaId,
                'registro_id' => (int) $registro->getId(),
                'codigo' => $registro->getCodigo(),
                'com_notas' => $registro->isComNotasInternas(),
                'emitido_em' => $registro->getEmitidoEm()->format(\DateTimeInterface::ATOM),
                'validacao' => $this->urls->generate('publico_whatsapp_validar_token', ['token' => $registro->getTokenValidacao()], UrlGeneratorInterface::ABSOLUTE_URL),
                'baixar' => $this->urls->generate('whatsapp_exportacao_pdf', ['id' => $registro->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
            ],
            contagens: ['registro' => 1],
            ids: ['conversa' => [$conversaId], 'registro' => [(int) $registro->getId()]],
        );
    }

    /** @throws ErroDaFerramenta */
    private function exigirLimite(ChamadaDoConector $chamada): void
    {
        $chave = 'conector-exportar-' . (int) $chamada->contexto->escritorio->getId() . '-' . (int) $chamada->contexto->pessoa->getId();
        if (!$this->whatsappResponderLimiter->create($chave)->consume(1)->isAccepted()) {
            throw new ErroDaFerramenta(self::MOTIVO_LIMITE, self::LIMITE);
        }
    }

    /**
     * @param array<string, mixed> $argumentos
     *
     * @throws ErroDaFerramenta
     */
    private static function comNotas(array $argumentos): bool
    {
        $valor = $argumentos['com_notas'] ?? false;

        return \is_bool($valor) ? $valor : throw ErroDaFerramenta::entradaInvalida();
    }
}
