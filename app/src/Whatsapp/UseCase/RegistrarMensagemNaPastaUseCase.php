<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Service\RegistroDoSistemaNaPasta;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\PastaRecusadaNaConversa;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PastaDaConversa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Registrar na pasta" (botão direito da mensagem, item k do desenho; PR 2.4b faz o servidor, a tela do menu é do
 * 2.4a): junta a mensagem ao Registro da pasta vinculada, num cartão do sistema do tipo `whatsapp`, e deixa na conversa
 * a nota do desenho `Registrado na pasta <pasta>: "<trecho>"`. Pede pasta vinculada que a pessoa movimenta; a trilha
 * guarda só os ids.
 */
final readonly class RegistrarMensagemNaPastaUseCase
{
    private const TRECHO_NA_NOTA = 80;
    private const MAXIMO_NO_REGISTRO = 3000;

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoPainelDoContato $conversaDoPainel,
        private PastaDaConversa $pastaDaConversa,
        private MensagemDoWhatsappRepository $mensagens,
        private RegistroDoSistemaNaPasta $registro,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada conversa ou mensagem que a pessoa não vê, de outra conversa ou apagada
     * @throws ConversaDeOutroResponsavel
     * @throws PastaRecusadaNaConversa
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, int $mensagemId): void
    {
        $conversa = $this->conversaDoPainel->paraMudar($usuario, $tenant, $conversaId);
        $pasta = $this->pastaDaConversa->vinculadaParaMovimentar($usuario, $conversa);
        $mensagem = $this->mensagens->vivaDaConversa($conversa, $mensagemId) ?? throw new ConversaNaoEncontrada();
        $anexo = $this->mensagens->anexosDas($tenant, [$mensagemId])[$mensagemId] ?? null;
        $trecho = trim((string) $mensagem->getTexto());
        $arquivo = null === $anexo ? '' : ($anexo->getNomeOriginal() ?? 'arquivo');

        $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $pasta, $mensagem, $trecho, $arquivo): void {
            $this->registro->registrar($pasta, $usuario, 'whatsapp', $this->textoDoRegistro($conversa, $mensagem, $trecho, $arquivo));
            $this->anotarNaConversa($usuario, $conversa, $pasta, $trecho, $arquivo);
            $dados = ['pasta_id' => $pasta->getId(), 'mensagem_id' => $mensagem->getId()];
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Pasta, 'mensagem_registrada_na_pasta', $dados, $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
            $this->em->flush();
        });
    }

    private function textoDoRegistro(ConversaDoWhatsapp $conversa, MensagemDoWhatsapp $mensagem, string $trecho, string $arquivo): string
    {
        $quem = match ($mensagem->getDirecao()) {
            DirecaoDaMensagem::Entrada => 'Mensagem de ' . $this->pastaDaConversa->quem($conversa->getContato()),
            DirecaoDaMensagem::Nota => 'Nota interna de ' . ($mensagem->getAutor()?->getFullName() ?? 'Escritório'),
            default => 'Mensagem de ' . ($mensagem->getAutor()?->getFullName() ?? 'Escritório') . ' para ' . $this->pastaDaConversa->quem($conversa->getContato()),
        };
        $texto = $quem . ' no WhatsApp, em ' . $mensagem->getMomento()->format('d/m/Y H:i');
        $texto .= '' === $trecho ? '' : ': "' . mb_substr($trecho, 0, self::MAXIMO_NO_REGISTRO) . '"';

        return $texto . ('' === $arquivo ? '.' : ' · arquivo ' . $arquivo . '.');
    }

    private function anotarNaConversa(User $usuario, ConversaDoWhatsapp $conversa, Pasta $pasta, string $trecho, string $arquivo): void
    {
        $curto = mb_strlen($trecho) > self::TRECHO_NA_NOTA ? mb_substr($trecho, 0, self::TRECHO_NA_NOTA) . '…' : $trecho;
        $nota = 'Registrado na pasta ' . PastaDaConversa::texto($pasta) . ': "' . $curto . '"' . ('' === $arquivo ? '' : ' · arquivo ' . $arquivo);
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $nota, $usuario, $agora));
    }
}
