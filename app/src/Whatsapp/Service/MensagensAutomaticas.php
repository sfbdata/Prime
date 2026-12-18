<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * O disparo das mensagens automáticas da aba Conexão (C10, C11; spec whatsapp-api-oficial-1812.md, correção O7 e
 * decisão A9), chamado pelo recebimento da mensagem do cliente, na mesma transação.
 *
 * 1. Boas-vindas: na primeira mensagem do cliente no atendimento (reação não conta), se ligada; uma por atendimento e,
 *    como a ausência, no máximo uma por contato a cada 24 horas (com um robô do outro lado, o Finalizar não vira laço).
 * 2. Aviso de ausência: se ligado e a mensagem chegou fora do horário, no fuso do escritório; uma vez por atendimento
 *    e no máximo uma por contato a cada 24 horas. A trilha guarda o atendimento e a hora; é lida primeiro sem trava, e
 *    a corrente do escritório só é travada (e a trilha relida) quando a automática vai sair (B9).
 * 3. Nada sai para contato bloqueado, nem em resposta a uma reação. O descadastrado recebe: o descadastro só o tira
 *    dos envios em massa, a conversa individual segue (B15). A janela de 24 horas está aberta
 *    (o cliente acabou de escrever), então não dependem de modelo aprovado.
 * 4. As duas saem como texto do escritório, sem autor, pela fila de envio; a segunda uns segundos depois. Não contam
 *    como resposta da equipe: a conversa continua na fila até alguém assumir.
 * 5. Texto que não monta fica no registro de erros e não desfaz a mensagem do cliente.
 * 6. As chaves do texto (C12) são trocadas sem diferença de maiúsculas; chave desconhecida fica como está.
 */
final readonly class MensagensAutomaticas
{
    public const BOAS_VINDAS = 'boas_vindas_enviada';
    public const AUSENCIA = 'ausencia_enviada';
    private const ESPERA_DA_SEGUNDA_MS = 3000;
    /** No máximo uma automática de cada tipo por contato neste intervalo (auditoria de 18/12, M2). */
    private const INTERVALO_POR_CONTATO = '24 hours';

    public function __construct(
        private ConfiguracaoDoWhatsappRepository $configuracoes,
        private EventoDaTrilhaDoWhatsappRepository $eventos,
        private MensagemDoWhatsappRepository $mensagens,
        private TrilhaDoWhatsapp $trilha,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ClockInterface $relogio,
        private LoggerInterface $logger,
    ) {
    }

    /** Responde, se for o caso, a mensagem que o cliente acabou de mandar (já gravada no atendimento). */
    public function responder(Tenant $tenant, ConversaDoWhatsapp $conversa, AtendimentoDoWhatsapp $atendimento, TipoDeMensagem $tipo, \DateTimeImmutable $momento): void
    {
        $configuracao = $this->configuracoes->doEscritorio($tenant);
        if (null === $configuracao || TipoDeMensagem::Reacao === $tipo || null !== $this->guarda->motivoParaTexto($conversa)) {
            return;
        }

        $enviar = $this->devidas($tenant, $conversa, $atendimento, $configuracao, $momento);
        if ([] === $enviar) {
            return;
        }

        try {
            $mensagens = $this->montar($tenant, $conversa, $atendimento, $configuracao, $enviar);
        } catch (\Throwable $erro) {
            // A mensagem do cliente vale mais que a automática: um texto que não monta não desfaz o recebimento.
            $this->logger->error('WhatsApp: a mensagem automática não foi montada.', ['tenant' => $tenant->getId(), 'conversa' => $conversa->getId(), 'erro' => $erro->getMessage()]);

            return;
        }
        $this->gravarEEnfileirar($tenant, $conversa, $atendimento, $mensagens);
    }

    /**
     * Quais automáticas esta mensagem pede, com o modelo de texto de cada uma. A trilha (que trava a corrente do
     * escritório só quando a automática vai sair) é a última conferência: a contagem e o horário, que não travam, vêm
     * antes. Uma de cada tipo por atendimento e, no máximo, uma de cada tipo por contato a cada 24 horas.
     *
     * @return array<string, string> modelo por ação da trilha
     */
    private function devidas(Tenant $tenant, ConversaDoWhatsapp $conversa, AtendimentoDoWhatsapp $atendimento, ConfiguracaoDoWhatsapp $configuracao, \DateTimeImmutable $momento): array
    {
        $conversaId = (int) $conversa->getId();
        $atendimentoId = (int) $atendimento->getId();
        $desde = \DateTimeImmutable::createFromInterface($this->relogio->now())->modify('-' . self::INTERVALO_POR_CONTATO);
        $enviar = [];
        if ($configuracao->isBoasVindasLigada()
            && 1 === $this->mensagens->entradasNoAtendimento($atendimento)
            && !$this->eventos->enviouAutomatica($tenant, $conversaId, self::BOAS_VINDAS, $atendimentoId, $desde)) {
            $enviar[self::BOAS_VINDAS] = $configuracao->getBoasVindasTexto();
        }
        if ($configuracao->isAusenciaLigada() && !$configuracao->estaNoHorario($momento)
            && !$this->eventos->enviouAutomatica($tenant, $conversaId, self::AUSENCIA, $atendimentoId, $desde)) {
            $enviar[self::AUSENCIA] = $configuracao->getAusenciaTexto();
        }

        return $enviar;
    }

    /**
     * @param array<string, string> $enviar modelo por ação da trilha
     *
     * @return array<string, MensagemDoWhatsapp> por ação da trilha
     */
    private function montar(Tenant $tenant, ConversaDoWhatsapp $conversa, AtendimentoDoWhatsapp $atendimento, ConfiguracaoDoWhatsapp $configuracao, array $enviar): array
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $valores = $this->valores($tenant, $conversa, $configuracao, $agora);
        $mensagens = [];
        foreach ($enviar as $acao => $modelo) {
            $texto = mb_substr(trim(self::preencher($modelo, $valores)), 0, MensagemDoWhatsapp::MAX_TEXTO);
            if ('' !== $texto) {
                // Um milissegundo entre as duas, para a conversa mostrar a boas-vindas antes da ausência.
                $mensagens[$acao] = MensagemDoWhatsapp::automatica($conversa, $atendimento, $texto, $agora->modify('+' . \count($mensagens) . ' millisecond'));
            }
        }

        return $mensagens;
    }

    /**
     * Grava as automáticas, deixa cada uma na trilha (com o atendimento, que a ausência confere) e as põe na fila de
     * envio, na transação do recebimento.
     *
     * @param array<string, MensagemDoWhatsapp> $mensagens por ação da trilha
     */
    private function gravarEEnfileirar(Tenant $tenant, ConversaDoWhatsapp $conversa, AtendimentoDoWhatsapp $atendimento, array $mensagens): void
    {
        if ([] === $mensagens) {
            return;
        }
        foreach ($mensagens as $mensagem) {
            $this->em->persist($mensagem);
        }
        $this->em->flush();
        foreach ($mensagens as $acao => $mensagem) {
            $dados = ['atendimento_id' => $atendimento->getId(), 'mensagem_id' => $mensagem->getId()];
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Envio, $acao, $dados, null, null, $conversa->getId());
        }
        $this->em->flush();
        $ordem = 0;
        foreach ($mensagens as $mensagem) {
            // A segunda sai uns segundos depois: a fila não garante a ordem, e o cliente lê a boas-vindas primeiro.
            $espera = 0 === $ordem++ ? [] : [new DelayStamp(self::ESPERA_DA_SEGUNDA_MS)];
            $this->bus->dispatch(new EnviarMensagemDoWhatsapp((int) $mensagem->getId()), $espera);
        }
    }

    /**
     * Troca as chaves `{nome}` do texto pelos valores, sem diferença de maiúsculas; a desconhecida fica como está.
     *
     * @param array<string, string> $valores
     */
    public static function preencher(string $texto, array $valores): string
    {
        return (string) preg_replace_callback(
            '/\{\s*([a-zA-Z_]+)\s*\}/',
            static fn (array $m): string => $valores[strtolower($m[1])] ?? $m[0],
            $texto,
        );
    }

    /** O telefone do contato como o escritório o lê; o gravado fora do padrão sai com o "+" e os dígitos. */
    private static function telefone(?string $digitos): string
    {
        if (null === $digitos) {
            return '';
        }
        try {
            return TelefoneE164::deDigitos($digitos)->formatado();
        } catch (TelefoneInvalidoException) {
            return '+' . $digitos;
        }
    }

    /**
     * Os valores das 10 chaves (C12) para esta conversa. Sem responsável, {advogado} e {responsavel} levam o nome do
     * escritório; sem pasta, {pasta} fica vazia.
     *
     * @return array<string, string>
     */
    private function valores(Tenant $tenant, ConversaDoWhatsapp $conversa, ConfiguracaoDoWhatsapp $configuracao, \DateTimeImmutable $agora): array
    {
        $contato = $conversa->getContato();
        $nome = trim((string) ($contato->getNome() ?? $contato->getNomeNoWhatsapp()));
        $escritorio = (string) $tenant->getName();
        $responsavel = $conversa->getResponsavel()?->getFullName() ?? $escritorio;
        $local = $agora->setTimezone(new \DateTimeZone($configuracao->getFuso()));

        return [
            'nome' => $nome,
            'primeiro_nome' => explode(' ', (string) preg_replace('/\s+/u', ' ', $nome))[0],
            'telefone' => self::telefone($contato->getTelefoneE164()),
            'escritorio' => $escritorio,
            'advogado' => $responsavel,
            'responsavel' => $responsavel,
            'pasta' => (string) $conversa->getPasta()?->getNup(),
            'data' => $local->format('d/m/Y'),
            'hora' => $local->format('H:i'),
            'horario' => $configuracao->getHoraInicio()->format('H:i') . ' às ' . $configuracao->getHoraFim()->format('H:i'),
        ];
    }
}
