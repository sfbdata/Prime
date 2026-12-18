<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Cliente\Entity\Cliente;
use App\Cliente\Exception\CadastroInvalidoException;
use App\Cliente\Exception\SemPermissaoParaEditarClienteException;
use App\Cliente\Service\CamposDoCadastro;
use App\Cliente\Service\HistoricoDoCliente;
use App\Cliente\UseCase\CriarClienteDaPastaUseCase;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Service\MensagemNaCentral;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Salvar no sistema" do cartão de contato recebido (F63), na central (PR 2.4a): a pessoa do cartão vira cliente do
 * escritório (decisão do Coordenador, 18/12).
 *
 * 1. A mensagem é um cartão que o contato mandou, numa conversa que a pessoa vê e pode mudar (B4, V4).
 * 2. Criar cliente exige a permissão "Criar e editar cliente" (`resources.cliente.edit`).
 * 3. O cliente nasce sem pasta, com o nome do cartão, o primeiro telefone (normalizado; incompleto é recusado) como celular e WhatsApp, e o Histórico do
 *    cadastro ganha "criou o cadastro". Sem CPF, não há duplicidade a conferir (a única proibida é por CPF).
 * 4. A conversa ganha a nota "Contato salvo no sistema: {nome}, {telefone}." do desenho; a trilha registra o fato sem
 *    nome nem número (O4).
 */
final readonly class SalvarContatoRecebidoUseCase
{
    public const CAPACIDADE = 'resources.cliente.edit';
    public const NOTA = 'Contato salvo no sistema: %s, %s.';
    public const TELEFONE_INCOMPLETO = 'O telefone deste contato não está completo (falta o DDD ou o código do país). Cadastre o cliente pela tela de clientes.';

    public function __construct(
        private MensagemNaCentral $mensagens,
        private PermissionChecker $permissionChecker,
        private CamposDoCadastro $campos,
        private HistoricoDoCliente $historico,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private EntityManagerInterface $em,
        private ClockInterface $relogio,
        private NormalizadorDeTelefone $normalizador,
    ) {
    }

    /**
     * @throws MensagemNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     * @throws SemPermissaoParaEditarClienteException
     * @throws CadastroInvalidoException
     * @throws \InvalidArgumentException a mensagem não é um cartão recebido, ou o cartão não existe
     */
    public function executar(User $usuario, Tenant $tenant, int $mensagemId, int $cartao = 0): Cliente
    {
        $mensagem = $this->mensagens->paraMudar($usuario, $tenant, $mensagemId);
        if (!$this->permissionChecker->hasPermission($usuario, $tenant, self::CAPACIDADE)) {
            throw new SemPermissaoParaEditarClienteException('Sem permissão para cadastrar cliente.');
        }
        ['nome' => $nome, 'telefone' => $telefone] = $this->cartao($mensagem, $cartao);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $mensagem, $nome, $telefone): Cliente {
            $cliente = CriarClienteDaPastaUseCase::pfEmBranco();
            $cliente->setTenant($tenant);
            $cliente->setCriadoPor($usuario);
            $this->campos->aplicar($cliente, ['nome' => $nome, 'telefone' => $telefone, 'whatsapp' => $telefone], $tenant);
            $this->em->persist($cliente);
            $this->historico->cadastroCriado($cliente, $usuario, $tenant);

            $conversa = $mensagem->getConversa();
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), \sprintf(self::NOTA, $nome, $telefone), $usuario, $agora));
            $this->em->flush();
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Geral,
                'contato_salvo_no_sistema',
                ['mensagem_id' => $mensagem->getId(), 'cliente_id' => $cliente->getId()],
                $usuario,
                $this->papel->de($usuario, $tenant),
                $conversa->getId(),
            );
            $this->em->flush();

            return $cliente;
        });
    }

    /** @return array{nome: string, telefone: string} */
    private function cartao(MensagemDoWhatsapp $mensagem, int $indice): array
    {
        $cartoes = $mensagem->getContatoCompartilhado();
        if (DirecaoDaMensagem::Entrada !== $mensagem->getDirecao() || TipoDeMensagem::Contato !== $mensagem->getTipo() || $mensagem->estaApagada() || null === $cartoes) {
            throw new \InvalidArgumentException('Esta mensagem não traz um contato para salvar.');
        }
        $cartao = $cartoes[$indice] ?? null;
        $digitos = null === $cartao ? '' : (string) preg_replace('/\D+/', '', (string) ($cartao['telefones'][0] ?? ''));
        if (null === $cartao || '' === $digitos) {
            throw new \InvalidArgumentException('Este contato não tem telefone para salvar.');
        }
        // O cartão traz o telefone como o remetente escreveu ("(61) 98888-7777"): sem o normalizador, viraria outro país.
        $telefone = $this->normalizador->tentarNormalizar((string) $cartao['telefones'][0]);
        if (null === $telefone) {
            throw new \InvalidArgumentException(self::TELEFONE_INCOMPLETO);
        }
        $nome = trim($cartao['nome']);

        return ['nome' => '' === $nome ? $telefone->comMais() : $nome, 'telefone' => $telefone->comMais()];
    }
}
