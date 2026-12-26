<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\PacoteCriadoOutput;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\LinkDeDownloadDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoDePacoteInvalido;
use App\Whatsapp\Repository\AnexoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Pacote com link seguro (recomendado)" do envio em lote (PR 2.6, spec §4.5): os arquivos escolhidos da conversa num
 * link que o contato baixa sem login, por 7 dias, e a mensagem com o link enviada pelo caminho de resposta que já
 * existe ({@see ResponderConversaUseCase}: janela de 24 horas, bloqueio e fila).
 *
 * 1. A conversa tem de ser do escritório e visível para a pessoa (B4); senão, "não encontrada".
 * 2. De 1 a 50 arquivos, todos da conversa e do escritório e disponíveis; senão, pedido inválido (nada gravado).
 * 3. O token tem 64 hex de `random_bytes(32)`; o banco guarda só o sha256 dele.
 * 4. A guarda de envio é conferida antes de gravar e de novo pela resposta; se o envio for recusado, a transação desfaz
 *    o link junto (o link nunca fica válido sem a mensagem).
 */
final readonly class CriarPacoteDoWhatsappUseCase
{
    public const MAXIMO_DE_ARQUIVOS = 50;
    public const TEXTO = 'Enviei os documentos em um pacote único, pelo link seguro abaixo. O acesso vale por 7 dias e registra a data do download. Pacote %s.';

    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private AnexoDoWhatsappRepository $anexos,
        private VisibilidadeDasConversas $visibilidade,
        private GuardaDeEnvioDoWhatsapp $guarda,
        private ResponderConversaUseCase $responder,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private UrlGeneratorInterface $rotas,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @param list<int> $anexoIds
     *
     * @throws ConversaNaoEncontrada
     * @throws PedidoDePacoteInvalido
     * @throws EnvioRecusado
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, array $anexoIds): PacoteCriadoOutput
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        $ids = $this->idsValidos($tenant, $conversa, $anexoIds);
        $this->guarda->exigirTexto($conversa);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $ids): PacoteCriadoOutput {
            $token = bin2hex(random_bytes(32));
            $link = new LinkDeDownloadDoWhatsapp($conversa, $token, $ids, $usuario, \DateTimeImmutable::createFromInterface($this->relogio->now()));
            $this->em->persist($link);
            $this->em->flush();
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Responsavel,
                'pacote_enviado',
                ['link_id' => $link->getId(), 'anexos' => \count($ids)],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversa->getId(),
            );
            $url = $this->rotas->generate('publico_whatsapp_pacote', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
            $protocolo = $conversa->getAtendimentoAtual()?->getProtocolo() ?? (string) $link->getId();
            $mensagem = $this->responder->executar($usuario, $tenant, (int) $conversa->getId(), sprintf(self::TEXTO, $protocolo) . "\n" . $url);

            return new PacoteCriadoOutput($url, $link->getExpiraEm(), (int) $mensagem->getId());
        });
    }

    /**
     * @param list<int> $anexoIds
     *
     * @return list<int>
     */
    private function idsValidos(Tenant $tenant, ConversaDoWhatsapp $conversa, array $anexoIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $anexoIds)));
        if ([] === $ids) {
            throw new PedidoDePacoteInvalido(PedidoDePacoteInvalido::NENHUM);
        }
        if (\count($ids) > self::MAXIMO_DE_ARQUIVOS) {
            throw new PedidoDePacoteInvalido(PedidoDePacoteInvalido::DEMAIS);
        }
        if (\count($this->anexos->disponiveisDaConversa($tenant, $conversa, $ids)) !== \count($ids)) {
            throw new PedidoDePacoteInvalido(PedidoDePacoteInvalido::INDISPONIVEL);
        }
        sort($ids);

        return $ids;
    }
}
