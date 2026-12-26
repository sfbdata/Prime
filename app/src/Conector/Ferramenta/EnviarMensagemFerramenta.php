<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\DTO\ResultadoDaConfirmacao;
use App\Conector\Exception\ErroDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Conector\Service\PropostasDoConector;
use App\Conector\Service\ServidorDeAutorizacao;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * `enviar_mensagem` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8 da spec whatsapp-api-oficial-1812, B12). Gravação
 * que SEMPRE devolve proposta ({@see PropostasDoConector::propor()}): nunca envia direto. Só depois do "sim" de uma
 * pessoa pela `confirmar_acao` o {@see EnviarMensagemExecutor} repassa para {@see executarConfirmada()}, que responde
 * pelo {@see ResponderConversaUseCase}, como a central: a mensagem nasce `pendente` e vai para a fila `whatsapp`.
 *
 * Ordem das recusas (a mesma ao propor e ao {@see reconferir()}): as travas da ferramenta do WhatsApp (linha da tabela e
 * portão, sem dizer se a conversa existe) → a conversa do escritório que a pessoa vê (B4; senão, "não encontrado") → o
 * segredo de justiça → a conversa com outro responsável → a guarda única de envio ({@see GuardaDeEnvioDoWhatsapp}:
 * contato bloqueado, janela de 24 horas fechada). O resumo da proposta mostra o primeiro nome do contato e o texto
 * mascarado ({@see ConversasDoWhatsappNoConector::mascarado()}); os dados guardam o texto exato que vai sair. O destino
 * (primeiro nome e número da conversa) abre o resumo, em destaque, para a pessoa ver para quem vai antes do sim: o texto
 * de um cliente pode tentar mandar o modelo enviar a outra conversa (auditoria de 18/12/2026, M1).
 *
 * Limite próprio de envio (auditoria de 18/12/2026, B10), conferido ao propor, depois das recusas e antes de gravar a
 * proposta: o mesmo limitador da resposta pela central (`whatsapp_responder`, 20 por minuto), com duas chaves só do
 * conector, uma por pessoa e escritório e outra pelo escritório inteiro (a soma das pessoas e dos apps). Passou de uma
 * das duas: recusa com {@see LIMITE} e nada é gravado.
 */
// Não implementa o ExecutorDeProposta: as duas interfaces declaram `TAG` e o PHP recusa a classe (como a MudarAndamento).
final class EnviarMensagemFerramenta implements FerramentaDoConector
{
    public const NOME = 'enviar_mensagem';

    public const NA_FILA = 'A mensagem entrou na fila de envio do WhatsApp. A situação muda quando a Meta confirmar a entrega.';

    public const MOTIVO_LIMITE = 'limite_de_envio';
    public const LIMITE = 'Muitas mensagens do WhatsApp em pouco tempo. Aguarde um minuto e tente de novo.';

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly VisibilidadeDasConversas $visibilidade,
        private readonly GuardaDeEnvioDoWhatsapp $guardaDeEnvio,
        private readonly PropostasDoConector $propostas,
        private readonly ResponderConversaUseCase $responder,
        private readonly RateLimiterFactoryInterface $whatsappResponderLimiter,
        private readonly RateLimiterFactoryInterface $conectorChamadaLimiter,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Enviar mensagem pelo WhatsApp';
    }

    public function descricao(): string
    {
        return 'Envia ao cliente, pelo WhatsApp do escritório, uma resposta de texto numa conversa (conversa_id e texto, até ' . MensagemDoWhatsapp::MAX_TEXTO . ' caracteres). '
            . 'Nunca envia na hora: devolve uma proposta, e só envia depois que uma pessoa disser sim pelo confirmar_acao. Mostre o resumo à pessoa antes. '
            . 'Só sai com a janela de 24 horas aberta (o cliente escreveu nas últimas 24 horas) e com o contato desbloqueado. Conversa que outra pessoa está conduzindo recusa; '
            . 'conversa que a pessoa não vê responde "não encontrado"; conversa ligada a pasta em segredo de justiça não sai pelo conector. '
            . 'O resumo abre com o destino (primeiro nome e número da conversa): mostre-o à pessoa. Há limite de mensagens por minuto, por pessoa e por escritório.';
    }

    public function esquemaDeEntrada(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'conversa_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'O id da conversa (veja ler_conversas).'],
                'texto' => ['type' => 'string', 'minLength' => 1, 'maxLength' => MensagemDoWhatsapp::MAX_TEXTO, 'description' => 'O texto exato que vai ao cliente.'],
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
        $conversa = $this->conferida($chamada, $conversaId);
        $this->exigirLimite($chamada);

        $escritorio = $chamada->contexto->escritorio;
        $contato = $this->whatsapp->contato($conversa, $escritorio);
        $resumo = sprintf(
            "DESTINO: %s, conversa %d. Confira se é a conversa certa antes de dizer sim.\nEnviar pelo WhatsApp a %s (conversa %d) esta mensagem:\n%s",
            $contato,
            $conversaId,
            $contato,
            $conversaId,
            $this->whatsapp->mascarado($escritorio, $texto),
        );

        return $this->propostas->propor($chamada, self::NOME, TabelaDeAbaEChave::UNICA, ['conversa_id' => $conversaId, 'texto' => $texto], $resumo);
    }

    /** @param array<string, mixed> $dados */
    public function reconferir(string $acao, array $dados, ChamadaDoConector $chamada): void
    {
        [$conversaId] = self::dadosDa($acao, $dados);
        $this->conferida($chamada, $conversaId);
    }

    /** @param array<string, mixed> $dados */
    public function executarConfirmada(string $acao, array $dados, ChamadaDoConector $chamada): ResultadoDaConfirmacao
    {
        [$conversaId, $texto] = self::dadosDa($acao, $dados);
        try {
            $mensagem = $this->responder->executar($chamada->contexto->pessoa, $chamada->contexto->escritorio, $conversaId, $texto);
        } catch (ConversaNaoEncontrada) {
            throw ErroDaFerramenta::naoEncontrado();
        } catch (ConversaDeOutroResponsavel) {
            throw ErroDaFerramenta::recusada(ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL);
        } catch (EnvioRecusado $e) {
            throw ErroDaFerramenta::recusada($e->motivo->texto());
        } catch (\InvalidArgumentException) {
            throw ErroDaFerramenta::entradaInvalida();
        }
        $mensagemId = (int) $mensagem->getId();

        return new ResultadoDaConfirmacao(
            ['estado' => 'na_fila', 'conversa_id' => $conversaId, 'mensagem_id' => $mensagemId, 'situacao' => $mensagem->getSituacao()?->value, 'aviso' => self::NA_FILA],
            [$mensagemId],
            ['mensagem' => 1],
            ['conversa' => [$conversaId], 'mensagem' => [$mensagemId]],
        );
    }

    /**
     * O limite de envio do conector (B10), sem limitador novo: primeiro o da pessoa no escritório, no `whatsapp_responder`
     * (20 por minuto, chave `conector-pessoa-<escritório>-<pessoa>`, que não divide a cota com a central, de chave
     * `<pessoa>-<conversa>`); depois o do escritório inteiro, a soma das pessoas e dos apps, no `conector_chamada`
     * (120 por minuto, chave `whatsapp-envio-<escritório>`, que não divide a cota com o portão do conector, de chave
     * `<pessoa>:<escritório>`). O teto do escritório tem de ser maior que o da pessoa: com os dois iguais, o do
     * escritório chegaria ao fim junto com o da primeira pessoa e o da pessoa nunca recusaria sozinho.
     *
     * @throws ErroDaFerramenta
     */
    private function exigirLimite(ChamadaDoConector $chamada): void
    {
        $escritorioId = (int) $chamada->contexto->escritorio->getId();
        $limites = [
            [$this->whatsappResponderLimiter, 'conector-pessoa-' . $escritorioId . '-' . (int) $chamada->contexto->pessoa->getId()],
            [$this->conectorChamadaLimiter, 'whatsapp-envio-' . $escritorioId],
        ];
        foreach ($limites as [$limitador, $chave]) {
            if (!$limitador->create($chave)->consume(1)->isAccepted()) {
                throw new ErroDaFerramenta(self::MOTIVO_LIMITE, self::LIMITE);
            }
        }
    }

    /**
     * A conversa que ainda pode receber a resposta agora, desta pessoa, na ordem da classe.
     *
     * @throws ErroDaFerramenta
     */
    private function conferida(ChamadaDoConector $chamada, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $this->whatsapp->conversa($chamada, self::NOME, $conversaId);
        if ($this->visibilidade->ehDeOutro($chamada->contexto->pessoa, $chamada->contexto->escritorio, $conversa)) {
            throw ErroDaFerramenta::recusada(ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL);
        }
        $motivo = $this->guardaDeEnvio->motivoParaTexto($conversa);
        if ($motivo !== null) {
            throw ErroDaFerramenta::recusada($motivo->texto());
        }

        return $conversa;
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{0: int, 1: string}
     *
     * @throws ErroDaFerramenta
     */
    private static function dadosDa(string $acao, array $dados): array
    {
        if ($acao !== TabelaDeAbaEChave::UNICA) {
            throw ErroDaFerramenta::entradaInvalida();
        }

        return [ConversasDoWhatsappNoConector::conversaId($dados), ConversasDoWhatsappNoConector::textoDaEntrada($dados)];
    }
}
