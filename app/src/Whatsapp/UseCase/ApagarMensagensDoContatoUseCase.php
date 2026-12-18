<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\SoOPrimarioApagaAsMensagens;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Apagar as mensagens de um contato a pedido dele (B6, LGPD; aprovado pelo Samuel em 18/12; PR 2.4a).
 *
 * 1. Só o usuário primário do escritório apaga.
 * 2. Some o conteúdo de TODAS as mensagens da conversa (texto, cartão de contato, lugar, estrela, destaque), inclusive
 *    as notas internas, que falam do contato (decisão do Coordenador), e todos os arquivos, inclusive do armazenamento.
 *    As cópias encaminhadas para outras conversas também somem (um nível; decisão do Coordenador em 18/12). A lista
 *    deixa de mostrar o começo da última mensagem.
 * 3. Os arquivos saem do armazenamento só DEPOIS do commit ({@see RemocaoAposTransacao}).
 * 4. Fica só o registro na trilha: o pedido, quem apagou, quando e quantos, sem texto.
 *
 * O contato e a conversa continuam (o pedido é das mensagens); a mensagem que ainda estava na fila não sai mais
 * ({@see EnviarMensagemDoWhatsappUseCase}).
 */
final readonly class ApagarMensagensDoContatoUseCase
{
    private const CONTEXTO = 'whatsapp: mensagens apagadas a pedido do contato';

    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private ConversaDoWhatsappRepository $conversas,
        private MensagemDoWhatsappRepository $mensagens,
        private EntityManagerInterface $em,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private RemocaoAposTransacao $remocao,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @return array{mensagens: int, arquivos: int} quantas mensagens e arquivos foram apagados agora
     *
     * @throws SoOPrimarioApagaAsMensagens
     * @throws ConversaNaoEncontrada
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId): array
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw new SoOPrimarioApagaAsMensagens();
        }
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId) ?? throw new ConversaNaoEncontrada();

        /** @var list<string> $chaves */
        $chaves = [];
        $mensagens = 0;
        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, &$chaves, &$mensagens): void {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            // Primeiro trava as mensagens da conversa e as cópias delas: o encaminhamento em andamento termina antes
            // (e a cópia dele entra no apagamento) ou espera e encontra o original apagado.
            $this->mensagens->travarMensagensDaConversa($conversa);
            $chaves = $this->mensagens->apagarAnexosDaConversa($conversa, $usuario, $agora);
            $mensagens = $this->mensagens->apagarTodasDaConversa($conversa, $usuario, $agora);
            $conversa->esquecerResumo();
            $this->em->flush();
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Apagamento,
                'mensagens_do_contato_apagadas',
                ['a_pedido_do_contato' => true, 'mensagens' => $mensagens, 'arquivos' => \count($chaves)],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversa->getId(),
            );
            $this->em->flush();
        });
        $this->remocao->remover(
            array_map(static fn (string $chave) => ChavesDeWhatsapp::guardadaNoEscritorio($tenant, $chave), $chaves),
            self::CONTEXTO,
        );

        return ['mensagens' => $mensagens, 'arquivos' => \count($chaves)];
    }
}
