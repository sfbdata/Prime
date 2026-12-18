<?php

declare(strict_types=1);

namespace App\Inteligencia\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Inteligencia\Contexto\MontadorDeContextoDoPush;
use App\Inteligencia\Contract\TravaDaConversa;
use App\Inteligencia\DTO\ConversaDoWhatsappParaAIa;
use App\Inteligencia\DTO\PedidoDeLinguagem;
use App\Inteligencia\DTO\RespostaDeLinguagem;
use App\Inteligencia\DTO\RespostaSobreConversaOutput;
use App\Inteligencia\DTO\ResultadoDaAnalise;
use App\Inteligencia\Entity\AnaliseDeInteligencia;
use App\Inteligencia\Entity\PerguntaDaConversa;
use App\Inteligencia\Enum\TipoDeAnalise;
use App\Inteligencia\Exception\AceiteDesatualizadoException;
use App\Inteligencia\Exception\FalhaDoProvedorException;
use App\Inteligencia\Exception\InteligenciaIndisponivelException;
use App\Inteligencia\Exception\PerguntaEmAndamentoException;
use App\Inteligencia\Exception\PerguntaInvalidaException;
use App\Inteligencia\Exception\PerguntaSobreConversaFalhouException;
use App\Inteligencia\Exception\ProvedorIndisponivelException;
use App\Inteligencia\Exception\RespostaInvalidaException;
use App\Inteligencia\Prompt\PromptDaConversaDoWhatsapp;
use App\Inteligencia\Repository\AnaliseDeInteligenciaRepository;
use App\Inteligencia\Repository\ConfiguracaoDeInteligenciaRepository;
use App\Inteligencia\Service\DisponibilidadeDeInteligencia;
use App\Inteligencia\Service\InterpretadorDeRespostaDoChat;
use App\Inteligencia\Service\ProvedorDeLinguagem;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * "Perguntar ao Claude" na conversa do WhatsApp (PR 2.7, spec whatsapp-api-oficial-1812, B12). Síncrono, sem fila, como
 * o agrupamento do lote: a pessoa pergunta e espera a resposta na mesma tela. Mesma cadeia da IA, sem caminho novo.
 *
 * Quem chama é o domínio do WhatsApp, que já conferiu a conversa (escritório, chave e liberação do WhatsApp, quem pode
 * ver pela B4, o Master pela B5 e o segredo de justiça da pasta ligada) e entrega só o que pode sair
 * ({@see ConversaDoWhatsappParaAIa}). Aqui, na ordem: texto da pergunta (1 a 2000, senão 422), disponibilidade da IA
 * (plataforma, escritório, módulo, cota: 409/429), aceite do escritório na versão que cita as conversas do WhatsApp
 * (409), uma pergunta por vez por pessoa, em qualquer conversa (409), o limitador de quem pede (429) e a linha da análise gravada ANTES do
 * provedor (conta na cota mesmo se falhar).
 *
 * O que foi enviado não é persistido: a linha guarda o hash do que saiu, o id da conversa e a contagem de mensagens. A
 * resposta fica em `resumo`/`pontos` (conteúdo particular, apagado pela retenção da IA); `texto_bruto` fica vazio.
 */
final class PerguntarSobreConversaDoWhatsappUseCase
{
    /**
     * A pergunta que ficou presa em `processando` (processo morto no meio da chamada) deixa de travar depois disto e é
     * marcada como falha. Folga sobre os 120 s do provedor, para uma chamada lenta de verdade não abrir outra em paralelo.
     */
    private const PRESA_DEPOIS_DE = '-5 minutes';

    public const MOTIVO_DA_PRESA = 'sem resposta: a chamada não terminou';

    public function __construct(
        private readonly DisponibilidadeDeInteligencia $disponibilidade,
        private readonly ConfiguracaoDeInteligenciaRepository $configuracoes,
        private readonly ProvedorDeLinguagem $provedor,
        private readonly AnaliseDeInteligenciaRepository $analises,
        private readonly MontadorDeContextoDoPush $protecao,
        private readonly PromptDaConversaDoWhatsapp $prompt,
        private readonly InterpretadorDeRespostaDoChat $interpretador,
        private readonly TravaDaConversa $trava,
        #[Autowire(service: 'monolog.logger.inteligencia')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param callable|null                                   $antesDeCriar o limitador de quem pede; só roda quando uma análise nova vai ser gravada
     * @param callable(AnaliseDeInteligencia, int): void|null $aoCriar      roda na mesma transação, com a análise já gravada e o número de
     *                                                                       mensagens enviadas (a trilha do WhatsApp): falhar aqui desfaz a análise
     *
     * @throws PerguntaInvalidaException            422
     * @throws InteligenciaIndisponivelException    409/429
     * @throws AceiteDesatualizadoException         409
     * @throws PerguntaEmAndamentoException         409
     * @throws PerguntaSobreConversaFalhouException 502, com a análise já gravada
     */
    public function executar(User $user, Tenant $tenant, ConversaDoWhatsappParaAIa $conversa, string $pergunta, ?callable $antesDeCriar = null, ?callable $aoCriar = null): RespostaSobreConversaOutput
    {
        $pergunta = self::perguntaValida($pergunta);
        $this->exigirIaComAceite($user, $tenant);

        $protegida = $this->protegida($tenant, $conversa);
        $pedido = $this->prompt->montar($protegida, $this->protegido($tenant, $pergunta));

        $analise = $this->trava->emTransacaoTravada(
            $tenant,
            0,   // pasta 0 não existe: a trava é da pessoa no WhatsApp, separada da aba "Perguntar" das pastas
            $user,
            fn (): AnaliseDeInteligencia => $this->novaAnalise($user, $tenant, $protegida, $antesDeCriar, $aoCriar),
        );

        [$resposta, $resultado] = $this->perguntar($analise, $pedido);
        $this->concluir($analise, $resposta, $resultado);

        return new RespostaSobreConversaOutput((int) $analise->getId(), $resultado->resumo, $resultado->pontos, \count($protegida->mensagens));
    }

    private static function perguntaValida(string $pergunta): string
    {
        $pergunta = trim($pergunta);
        if ($pergunta === '') {
            throw PerguntaInvalidaException::vazia();
        }
        if (mb_strlen($pergunta) > PerguntaDaConversa::TAMANHO_MAXIMO) {
            throw PerguntaInvalidaException::longaDemais(PerguntaDaConversa::TAMANHO_MAXIMO);
        }

        return $pergunta;
    }

    private function exigirIaComAceite(User $user, Tenant $tenant): void
    {
        $disponibilidade = $this->disponibilidade->para($user, $tenant);
        if (!$disponibilidade->estaDisponivel()) {
            throw new InteligenciaIndisponivelException($disponibilidade);
        }
        if (!($this->configuracoes->findDoTenant($tenant)?->aceiteCobreConversasDoWhatsapp() ?? false)) {
            throw AceiteDesatualizadoException::semConversasDoWhatsapp();
        }
    }

    /** A conversa neutralizada e mascarada pela preferência atual do escritório; mensagem que fica vazia sai. */
    private function protegida(Tenant $tenant, ConversaDoWhatsappParaAIa $conversa): ConversaDoWhatsappParaAIa
    {
        $mensagens = [];
        foreach ($conversa->mensagens as $mensagem) {
            $texto = $this->protegido($tenant, $mensagem['texto']);
            if ($texto !== '') {
                $mensagens[] = ['de' => $mensagem['de'], 'quando' => $mensagem['quando'], 'texto' => $texto];
            }
        }

        return new ConversaDoWhatsappParaAIa($conversa->conversaId, $this->protegido($tenant, $conversa->primeiroNomeDoContato), $mensagens, $conversa->pastaId);
    }

    private function protegido(Tenant $tenant, string $texto): string
    {
        return $this->protecao->analiseAnterior($tenant, $texto) ?? '';
    }

    /**
     * Uma pergunta aberta da pessoa, em qualquer conversa, recusa a nova. A que passou do prazo é de um processo que
     * morreu no meio da chamada: vira falha, para não ficar "processando" para sempre na auditoria. O prazo fica bem acima
     * dos 120 s do provedor (uma chamada viva não chega a ele). A marcação vai ao banco no flush da análise nova; se o
     * limitador recusar antes, o rollback a desfaz e a próxima pergunta marca de novo.
     */
    private function exigirNenhumaEmAndamento(User $user, Tenant $tenant): void
    {
        $presa = new \DateTimeImmutable(self::PRESA_DEPOIS_DE);
        foreach ($this->analises->perguntasDoWhatsappAbertasDe($tenant, $user) as $aberta) {
            if ($aberta->getCriadaEm() >= $presa) {
                throw new PerguntaEmAndamentoException();
            }
            $aberta->falhar(self::MOTIVO_DA_PRESA);
        }
    }

    /** Dentro da trava da pessoa: a checagem "em andamento", o limitador, a gravação e a trilha acontecem juntos. */
    private function novaAnalise(User $user, Tenant $tenant, ConversaDoWhatsappParaAIa $conversa, ?callable $antesDeCriar, ?callable $aoCriar): AnaliseDeInteligencia
    {
        $this->exigirNenhumaEmAndamento($user, $tenant);
        if ($antesDeCriar !== null) {
            $antesDeCriar();
        }

        $resumo = ['conversaId' => $conversa->conversaId, 'mensagens' => \count($conversa->mensagens)];
        if ($conversa->pastaId !== null) {
            $resumo['pastaId'] = $conversa->pastaId;
        }
        $analise = new AnaliseDeInteligencia(
            tenant: $tenant,
            solicitante: $user,
            tipo: TipoDeAnalise::PerguntaDoWhatsapp,
            alvoTipo: AnaliseDeInteligencia::ALVO_CONVERSA_WHATSAPP,
            alvoId: $conversa->conversaId,
            versaoDoPrompt: PromptDaConversaDoWhatsapp::VERSAO,
            contextoHash: hash('sha256', $conversa->impressao()),
            contextoResumo: $resumo,
        );
        $analise->iniciarProcessamento();
        $analise->registrarProvedor($this->provedor->nome());
        $this->analises->salvar($analise, true);
        if ($aoCriar !== null) {
            $aoCriar($analise, \count($conversa->mensagens));
        }

        return $analise;
    }

    /**
     * @return array{0: RespostaDeLinguagem, 1: ResultadoDaAnalise}
     *
     * @throws PerguntaSobreConversaFalhouException com a análise já marcada e gravada
     */
    private function perguntar(AnaliseDeInteligencia $analise, PedidoDeLinguagem $pedido): array
    {
        try {
            $resposta = $this->provedor->completar($pedido);

            return [$resposta, $this->interpretador->interpretar($resposta->texto)];
        } catch (ProvedorIndisponivelException $e) {
            $analise->marcarIndisponivel($e->getMessage());

            throw $this->falhou($analise, $e);
        } catch (FalhaDoProvedorException $e) {
            $analise->falhar($e->getMessage());

            throw $this->falhou($analise, $e);
        } catch (RespostaInvalidaException $e) {
            $analise->falhar('resposta inválida do modelo');

            throw $this->falhou($analise, $e);
        } catch (\Throwable $e) {
            // Fora do contrato da porta: a linha não fica em `processando`. Só a classe vai ao motivo.
            $analise->falhar('erro inesperado: ' . $e::class);
            $this->falhou($analise, $e);

            throw $e;
        }
    }

    private function concluir(AnaliseDeInteligencia $analise, RespostaDeLinguagem $resposta, ResultadoDaAnalise $resultado): void
    {
        $analise->concluir(
            resumo: $resultado->resumo,
            pontos: $resultado->pontos,
            quemAge: null,
            // A resposta inteira já está em resumo e pontos; o texto cru repetiria o que a conversa disse.
            textoBruto: '',
            provedor: $this->provedor->nome(),
            modelo: $resposta->modelo,
            tokensEntrada: $resposta->tokensEntrada,
            tokensSaida: $resposta->tokensSaida,
            duracaoMs: $resposta->duracaoMs,
        );
        $this->analises->salvar($analise, true);

        $this->logger->info('Pergunta sobre conversa do WhatsApp respondida.', [
            'analiseId' => $analise->getId(),
            'tenantId' => $analise->getTenant()?->getId(),
            'mensagens' => $analise->getContextoResumo()['mensagens'] ?? 0,
            'tokensEntrada' => $resposta->tokensEntrada,
            'tokensSaida' => $resposta->tokensSaida,
            'duracaoMs' => $resposta->duracaoMs,
        ]);
    }

    private function falhou(AnaliseDeInteligencia $analise, \Throwable $erro): PerguntaSobreConversaFalhouException
    {
        $this->analises->salvar($analise, true);
        $this->logger->warning('Pergunta sobre conversa do WhatsApp sem resposta.', [
            'analiseId' => $analise->getId(),
            'tenantId' => $analise->getTenant()?->getId(),
            'status' => $analise->getStatus()->value,
            'erro' => $erro::class,
        ]);

        return new PerguntaSobreConversaFalhouException($erro);
    }
}
