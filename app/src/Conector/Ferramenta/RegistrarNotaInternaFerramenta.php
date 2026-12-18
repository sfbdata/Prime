<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Conector\Service\ServidorDeAutorizacao;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\UseCase\EscreverNotaInternaUseCase;

/**
 * `registrar_nota_interna` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8 da spec whatsapp-api-oficial-1812, B12).
 * Gravação direta (acrescenta, não apaga nada, 6.6): a nota interna pelo {@see EscreverNotaInternaUseCase}, como a
 * central. A nota só a equipe vê, nunca vai ao cliente e vale fora da janela de 24 horas; a trilha registra sem o texto.
 *
 * Antes do UseCase, as travas, a B4 e o segredo de justiça de toda ferramenta do WhatsApp
 * ({@see ConversasDoWhatsappNoConector}). O UseCase confere de novo a B4 e a conversa "de outro responsável"; as duas
 * recusas viram mensagem fixa, sem o nome de quem conduz.
 */
final class RegistrarNotaInternaFerramenta implements FerramentaDoConector
{
    public const NOME = 'registrar_nota_interna';

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly EscreverNotaInternaUseCase $escreverNota,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Registrar nota interna no WhatsApp';
    }

    public function descricao(): string
    {
        return 'Anota numa conversa do WhatsApp (conversa_id) o que foi apurado, visível só para a equipe do escritório: a nota nunca vai ao cliente. '
            . 'Grava na hora, com a pessoa conectada como autora. Texto de até ' . MensagemDoWhatsapp::MAX_TEXTO . ' caracteres. '
            . 'Conversa que outra pessoa está conduzindo recusa; conversa que a pessoa não vê responde "não encontrado"; conversa ligada a pasta em segredo de justiça não sai pelo conector.';
    }

    public function esquemaDeEntrada(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'conversa_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'O id da conversa (veja ler_conversas).'],
                'texto' => ['type' => 'string', 'minLength' => 1, 'maxLength' => MensagemDoWhatsapp::MAX_TEXTO, 'description' => 'O texto da nota interna.'],
            ],
            'required' => ['conversa_id', 'texto'],
            'additionalProperties' => false,
        ];
    }

    public function executar(array $argumentos, ChamadaDoConector $chamada): RespostaDaFerramenta
    {
        // Segunda camada: a `ScopePolicy` já deu 403 antes do SDK a quem não tem `mcp:escrita` (5.1).
        if (!$chamada->temEscopo(ServidorDeAutorizacao::ESCOPO_ESCRITA)) {
            throw ErroDaFerramenta::semPermissao();
        }
        ConversasDoWhatsappNoConector::exigirCampos($argumentos, ['conversa_id', 'texto']);
        $conversaId = ConversasDoWhatsappNoConector::conversaId($argumentos);
        $texto = ConversasDoWhatsappNoConector::textoDaEntrada($argumentos);
        $this->whatsapp->conversa($chamada, self::NOME, $conversaId);

        try {
            $nota = $this->escreverNota->executar($chamada->contexto->pessoa, $chamada->contexto->escritorio, $conversaId, $texto);
        } catch (ConversaNaoEncontrada) {
            throw ErroDaFerramenta::naoEncontrado();
        } catch (ConversaDeOutroResponsavel) {
            throw ErroDaFerramenta::recusada(ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL);
        } catch (\InvalidArgumentException) {
            throw ErroDaFerramenta::entradaInvalida();
        }

        return new RespostaDaFerramenta(
            [
                'estado' => 'gravada',
                'conversa_id' => $conversaId,
                'nota_id' => (int) $nota->getId(),
                'momento' => $nota->getMomento()->format(\DateTimeInterface::ATOM),
                'visivel_para' => 'só a equipe do escritório',
            ],
            contagens: ['nota' => 1],
            ids: ['conversa' => [$conversaId], 'mensagem' => [(int) $nota->getId()]],
        );
    }
}
