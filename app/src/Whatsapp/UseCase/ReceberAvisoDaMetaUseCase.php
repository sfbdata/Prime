<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Message\BaixarMidiaDoWhatsapp;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\EventoRecebidoDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\CodigoDoDia;
use App\Whatsapp\Service\MensagensAutomaticas;
use App\Whatsapp\Service\NumeracaoDeAtendimentos;
use App\Whatsapp\Webhook\EntradaDoAviso;
use App\Whatsapp\Webhook\MensagemRecebida;
use App\Whatsapp\Webhook\MidiaRecebida;
use App\Whatsapp\Webhook\StatusRecebido;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Grava o que chegou num aviso da Meta, já lido e separado por número (roda no worker, sem sessão).
 *
 * 1. O número diz de quem é o aviso: a conexão é achada pelo `phone_number_id` e o `waba_id` tem de bater. Número
 *    desconhecido, de outra conta ou desconectado: o aviso é descartado e só o id do evento fica gravado, nunca o
 *    conteúdo.
 * 2. Cada mensagem e cada carimbo é uma transação própria, aberta pelo registro do id do evento: reenvio da Meta não
 *    duplica, e uma falha desfaz o registro junto, para a nova tentativa do worker refazer.
 * 3. Mensagem do cliente: acha ou cria o contato (telefone normalizado ou BSUID), a conversa e o atendimento aberto
 *    (abrir um atendimento reabre a conversa), grava a mensagem e, se tem arquivo, o anexo `baixando` e o pedido de
 *    download na fila. O pedido vai pelo transporte doctrine, na MESMA transação: só existe se a mensagem existir.
 *    Texto com um código do dia (CodigoDoDia::estaNoTexto) marca a mensagem de segurança (F64).
 * 4. Depois da mensagem gravada, as automáticas (boas-vindas e ausência, {@see MensagensAutomaticas}) na mesma transação.
 * 5. Carimbo (enviada, entregue, lida, falha): só na mensagem do mesmo escritório, e só para a frente.
 *
 * O escritório vai explícito em toda consulta: o worker não tem sessão e o filtro de tenant está desligado.
 */
final readonly class ReceberAvisoDaMetaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConexaoWhatsappRepository $conexoes,
        private EventoRecebidoDoWhatsappRepository $eventos,
        private ContatoDoWhatsappRepository $contatos,
        private ConversaDoWhatsappRepository $conversas,
        private MensagemDoWhatsappRepository $mensagens,
        private NumeracaoDeAtendimentos $numeracao,
        private NormalizadorDeTelefone $normalizador,
        private MessageBusInterface $bus,
        private ClockInterface $relogio,
        private LoggerInterface $logger,
        private CodigoDoDia $codigoDoDia,
        private MensagensAutomaticas $automaticas,
    ) {
    }

    public function executar(EntradaDoAviso $entrada): void
    {
        $conexao = $this->conexaoDe($entrada);
        if (null === $conexao) {
            foreach ([...$entrada->mensagens, ...$entrada->status] as $evento) {
                $this->eventos->registrarSeNovo($evento->idDoEvento(), null, $this->agora());
            }

            return;
        }

        $tenant = $conexao->getTenant();
        foreach ($entrada->mensagens as $mensagem) {
            $this->em->wrapInTransaction(function () use ($tenant, $mensagem): void {
                if ($this->eventos->registrarSeNovo($mensagem->idDoEvento(), $tenant->getId(), $this->agora())) {
                    $this->receberMensagem($tenant, $mensagem);
                }
            });
        }
        foreach ($entrada->status as $status) {
            $this->em->wrapInTransaction(function () use ($tenant, $status): void {
                if ($this->eventos->registrarSeNovo($status->idDoEvento(), $tenant->getId(), $this->agora())) {
                    $this->aplicarStatus($tenant, $status);
                }
            });
        }
    }

    private function conexaoDe(EntradaDoAviso $entrada): ?ConexaoWhatsapp
    {
        $conexao = $this->conexoes->buscarPorPhoneNumberId($entrada->phoneNumberId);
        if (null === $conexao || $conexao->getWabaId() !== $entrada->wabaId || !$conexao->recebeAvisos()) {
            $this->logger->notice('Aviso do WhatsApp para número sem conexão ativa descartado.', [
                'phone_number_id' => $entrada->phoneNumberId,
            ]);

            return null;
        }

        return $conexao;
    }

    private function receberMensagem(Tenant $tenant, MensagemRecebida $recebida): void
    {
        $telefone = null === $recebida->telefone ? null : $this->normalizador->tentarNormalizar('+' . $recebida->telefone);
        if (null === $telefone && null === $recebida->bsuid) {
            $this->logger->notice('Mensagem do WhatsApp sem telefone válido nem BSUID descartada.', ['wamid' => $recebida->wamid]);

            return;
        }

        $contato = $this->contatoDe($tenant, $telefone, $recebida);
        $conversa = $this->conversas->doContato($contato) ?? new ConversaDoWhatsapp($tenant, $contato);
        $this->em->persist($conversa);
        $atendimento = $this->atendimentoAberto($tenant, $conversa, $recebida->momento);

        $agora = $this->agora();
        $mensagem = MensagemDoWhatsapp::recebida(
            $conversa,
            $atendimento,
            $recebida->wamid,
            $recebida->tipo,
            $recebida->texto,
            $recebida->momento,
            $agora,
            null === $recebida->respondeAWamid ? null : $this->mensagens->porWamid($tenant, $recebida->respondeAWamid),
            $recebida->contatos,
            $recebida->localizacao,
            $recebida->reageAWamid,
        );
        if (null !== $recebida->texto && $this->codigoDoDia->estaNoTexto($tenant, $recebida->texto, $recebida->momento)) {
            $mensagem->marcarDeSeguranca();
        }
        $this->em->persist($mensagem);
        $conversa->receberDoCliente($recebida->momento, $this->resumo($recebida));

        $this->guardarComAnexo($tenant, $mensagem, $recebida->midia);
        $this->automaticas->responder($tenant, $conversa, $atendimento, $recebida->tipo, $recebida->momento);
    }

    /** Grava a mensagem e, se ela trouxe arquivo, cria o anexo e pede o download na mesma transação (fila whatsapp). */
    private function guardarComAnexo(Tenant $tenant, MensagemDoWhatsapp $mensagem, ?MidiaRecebida $midia): void
    {
        $anexo = null;
        if (null !== $midia) {
            $anexo = new AnexoDoWhatsapp($tenant, $mensagem, $midia->mediaId, $midia->mime, $midia->nomeDoArquivo);
            $this->em->persist($anexo);
        }
        $this->em->flush();

        if (null !== $anexo) {
            $this->bus->dispatch(new BaixarMidiaDoWhatsapp((int) $anexo->getId()));
        }
    }

    private function contatoDe(Tenant $tenant, ?TelefoneE164 $telefone, MensagemRecebida $recebida): ContatoDoWhatsapp
    {
        $contato = $this->contatos->doEscritorio($tenant, $telefone?->digitos, $recebida->bsuid);
        if (null === $contato) {
            $contato = new ContatoDoWhatsapp($tenant, $telefone, $recebida->bsuid, $this->agora());
            $this->em->persist($contato);
        }
        $contato->atualizarDoWhatsapp($recebida->nomeNoWhatsapp, $telefone, $recebida->bsuid);

        return $contato;
    }

    /** O atendimento em andamento da conversa, ou um novo, numerado no ano da mensagem. */
    private function atendimentoAberto(Tenant $tenant, ConversaDoWhatsapp $conversa, \DateTimeImmutable $momento): AtendimentoDoWhatsapp
    {
        $atual = $conversa->getAtendimentoAtual();
        if (null !== $atual && $atual->estaAberto()) {
            return $atual;
        }

        $ano = (int) $this->agora()->format('Y');
        $atendimento = new AtendimentoDoWhatsapp($tenant, $conversa, $ano, $this->numeracao->proxima($tenant, $ano), $momento);
        $this->em->persist($atendimento);
        $conversa->comecarAtendimento($atendimento);

        return $atendimento;
    }

    private function aplicarStatus(Tenant $tenant, StatusRecebido $status): void
    {
        $mensagem = $this->mensagens->porWamid($tenant, $status->wamid);
        if (null !== $mensagem && $mensagem->aplicarSituacao($status->situacao, $status->erroCodigo, $status->erroTexto)) {
            $this->em->flush();
        }
    }

    /** O que a lista da central mostra embaixo do nome: o texto, ou o tipo do que chegou. */
    private function resumo(MensagemRecebida $mensagem): string
    {
        if (TipoDeMensagem::Reacao === $mensagem->tipo) {
            return null === $mensagem->texto ? 'Tirou a reação' : 'Reagiu com ' . $mensagem->texto;
        }
        if (null !== $mensagem->texto) {
            return $mensagem->texto;
        }

        return match ($mensagem->tipo) {
            TipoDeMensagem::Imagem => 'Foto',
            TipoDeMensagem::Documento => $mensagem->midia->nomeDoArquivo ?? 'Documento',
            TipoDeMensagem::Audio => 'Áudio',
            TipoDeMensagem::Video => 'Vídeo',
            TipoDeMensagem::Figurinha => 'Figurinha',
            TipoDeMensagem::Contato => 'Contato',
            TipoDeMensagem::Localizacao => 'Localização',
            default => 'Mensagem que o BlueJus ainda não mostra',
        };
    }

    private function agora(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->relogio->now());
    }
}
