<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Editar contato" e "Nomear contato" (F53, F77; PR 2.4b): corrige o nome e o telefone. Nome vazio volta ao nome do
 * WhatsApp; telefone vazio mantém o atual. O telefone passa pelo serviço único de normalização (E.164) e não pode ser
 * de outro contato do escritório. Como diz o desenho, "a correção fica registrada na conversa, com autor e horário":
 * uma nota interna com o antes e o depois; a trilha guarda só quais campos mudaram, sem os valores.
 */
final readonly class EditarContatoDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoPainelDoContato $conversaDoPainel,
        private ContatoDoWhatsappRepository $contatos,
        private NormalizadorDeTelefone $normalizador,
        private ApresentacaoDaCentral $apresentacao,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws \InvalidArgumentException telefone que não vira E.164 ou que já é de outro contato
     */
    public function executar(User $usuario, Tenant $tenant, int $conversaId, string $nome, string $telefone): void
    {
        $conversa = $this->conversaDoPainel->paraMudar($usuario, $tenant, $conversaId);
        $contato = $conversa->getContato();
        $novo = $this->telefoneNovo($tenant, $contato, $telefone);
        $antes = ['nome' => $contato->getNomeParaMostrar(), 'telefone' => $this->apresentacao->telefone($contato->getTelefoneE164()), 'dado' => $contato->getNome()];
        $nome = mb_substr(trim($nome), 0, 120);
        $campos = array_keys(array_filter(['nome' => ('' === $nome ? null : $nome) !== $antes['dado'], 'telefone' => null !== $novo]));
        if ([] === $campos) {
            return;
        }

        try {
            $this->em->wrapInTransaction(function () use ($usuario, $tenant, $conversa, $contato, $nome, $novo, $antes, $campos): void {
                $contato->corrigir($nome, $novo);
                $this->registrar($usuario, $tenant, $conversa, $antes, $campos);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Outra pessoa deu o mesmo telefone a outro contato entre a consulta e a gravação: o índice único decide.
            throw new \InvalidArgumentException('Este telefone já é de outro contato do escritório.', 0, $e);
        }
    }

    /** O telefone digitado em E.164, ou nulo quando ficou vazio ou igual ao atual. */
    private function telefoneNovo(Tenant $tenant, ContatoDoWhatsapp $contato, string $digitado): ?TelefoneE164
    {
        if ('' === trim($digitado)) {
            return null;
        }
        try {
            $telefone = $this->normalizador->normalizar($digitado);
        } catch (TelefoneInvalidoException) {
            throw new \InvalidArgumentException('Telefone inválido. Informe o número com DDD, por exemplo +55 61 90000-0000.');
        }
        if ($telefone->digitos === $contato->getTelefoneE164()) {
            return null;
        }
        $outro = $this->contatos->doEscritorio($tenant, $telefone->digitos, null);
        if (null !== $outro && $outro !== $contato) {
            throw new \InvalidArgumentException('Este telefone já é de outro contato do escritório.');
        }

        return $telefone;
    }

    /**
     * @param array{nome: string, telefone: string, dado: ?string} $antes
     * @param list<string>                                          $campos
     */
    private function registrar(User $usuario, Tenant $tenant, ConversaDoWhatsapp $conversa, array $antes, array $campos): void
    {
        $contato = $conversa->getContato();
        $texto = \sprintf(
            'Cadastro do contato corrigido: nome de "%s" para "%s" e telefone de %s para %s.',
            $antes['nome'],
            $contato->getNomeParaMostrar(),
            '' === $antes['telefone'] ? 'Não informado' : $antes['telefone'],
            $this->apresentacao->telefone($contato->getTelefoneE164()) ?: 'Não informado',
        );
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $nota = MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), $texto, $usuario, $agora);
        $this->em->persist($nota);
        $this->em->flush();
        $dados = ['contato_id' => $contato->getId(), 'campos' => $campos, 'mensagem_id' => $nota->getId()];
        $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Geral, 'contato_corrigido', $dados, $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
        $this->em->flush();
    }
}
