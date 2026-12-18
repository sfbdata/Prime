<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaCriadaSemEnvio;
use App\Whatsapp\Exception\ConversaJaExisteNoWhatsapp;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TelefoneDaNovaConversa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Nova conversa" da central (desenho 22, §5 e §9 O2): começa o atendimento por nome e telefone. Como o contato novo
 * está fora da janela de 24 horas, a primeira mensagem é um modelo aprovado.
 *
 * 1. Recusas de dado antes de gravar (a exceção dentro da transação fecha o EntityManager): nome de 1 a 120
 *    caracteres, telefone que fecha em E.164 e modelo do escritório.
 * 2. Já existe conversa com o telefone: {@see ConversaJaExisteNoWhatsapp} (409), sem criar nem enviar nada.
 * 3. Numa transação: acha o contato do telefone (sem conversa) ou cria; o nome só entra se o contato não tinha;
 *    cria a conversa, com quem iniciou como responsável, e registra `conversa_iniciada` na trilha. Corrida (outra
 *    pessoa criou o mesmo contato ou conversa ao mesmo tempo): o índice único recusa e vira a mesma 409.
 * 4. Depois do COMMIT, o envio é o do {@see EnviarModeloDoWhatsappUseCase} (guarda de envio, Meta, trilha). Se ele
 *    recusar, a conversa criada FICA e a recusa sobe como {@see ConversaCriadaSemEnvio}, com o id, para a tela abri-la.
 *
 * A permissão do módulo fica no controller.
 */
final readonly class IniciarConversaDoWhatsappUseCase
{
    private const TAMANHO_DO_NOME = 120;

    public function __construct(
        private EntityManagerInterface $em,
        private TelefoneDaNovaConversa $telefones,
        private ContatoDoWhatsappRepository $contatos,
        private ConversaDoWhatsappRepository $conversas,
        private ModeloDoWhatsappRepository $modelos,
        private VisibilidadeDasConversas $visibilidade,
        private EnviarModeloDoWhatsappUseCase $envio,
        private TrilhaDoWhatsapp $trilha,
        private PapelNaTrilha $papel,
        private ClockInterface $relogio,
    ) {
    }

    /**
     * @param list<string> $valores um para cada variável `{{n}}` do corpo do modelo, na ordem
     *
     * @return array{conversaId: int, mensagemId: int}
     *
     * @throws PedidoRecusadoNoWhatsapp nome, telefone ou modelo inválido (nada foi criado)
     * @throws ConversaJaExisteNoWhatsapp
     * @throws ConversaCriadaSemEnvio a conversa existe, o modelo não saiu
     */
    public function executar(User $usuario, Tenant $tenant, string $nome, string $telefone, int $modeloId, array $valores): array
    {
        $nome = self::nomeValido($nome);
        $tel = $this->telefones->normalizar($telefone);
        $this->modelos->doEscritorioPorId($tenant, $modeloId) ?? throw new PedidoRecusadoNoWhatsapp('Modelo não encontrado.');
        $contato = $this->contatos->doEscritorio($tenant, $tel->digitos, null);
        if (null !== $contato) {
            $this->recusarSeTemConversa($usuario, $tenant, $contato);
        }

        try {
            $conversaId = $this->criar($usuario, $tenant, $nome, $tel, $contato);
        } catch (UniqueConstraintViolationException) {
            throw new ConversaJaExisteNoWhatsapp(null);
        }

        return $this->enviar($usuario, $tenant, $conversaId, $modeloId, $valores);
    }

    private function recusarSeTemConversa(User $usuario, Tenant $tenant, ContatoDoWhatsapp $contato): void
    {
        $existente = $this->conversas->doContato($contato);
        if (null !== $existente) {
            throw new ConversaJaExisteNoWhatsapp($this->visibilidade->podeVer($usuario, $tenant, $existente) ? $existente->getId() : null);
        }
    }

    private function criar(User $usuario, Tenant $tenant, string $nome, TelefoneE164 $tel, ?ContatoDoWhatsapp $contato): int
    {
        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $nome, $tel, $contato): int {
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
            if (null === $contato) {
                $contato = new ContatoDoWhatsapp($tenant, $tel, null, $agora);
                $this->em->persist($contato);
            }
            $contato->nomearSeSemNome($nome);
            $conversa = new ConversaDoWhatsapp($tenant, $contato);
            $conversa->assumirSeLivre($usuario, $agora);
            $this->em->persist($conversa);
            $this->em->flush();
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Geral, 'conversa_iniciada', ['contato_id' => $contato->getId()], $usuario, $this->papel->de($usuario, $tenant), $conversa->getId());
            $this->em->flush();

            return (int) $conversa->getId();
        });
    }

    /**
     * @param list<string> $valores
     *
     * @return array{conversaId: int, mensagemId: int}
     */
    private function enviar(User $usuario, Tenant $tenant, int $conversaId, int $modeloId, array $valores): array
    {
        try {
            $mensagem = $this->envio->executar($usuario, $tenant, $conversaId, $modeloId, $valores);
        } catch (EnvioRecusado|PedidoRecusadoNoWhatsapp $recusa) {
            throw new ConversaCriadaSemEnvio($conversaId, $recusa);
        }

        return ['conversaId' => $conversaId, 'mensagemId' => (int) $mensagem->getId()];
    }

    private static function nomeValido(string $nome): string
    {
        $nome = trim($nome);
        if ('' === $nome || mb_strlen($nome) > self::TAMANHO_DO_NOME) {
            throw new PedidoRecusadoNoWhatsapp(\sprintf('Informe o nome do contato, com até %d caracteres.', self::TAMANHO_DO_NOME));
        }

        return $nome;
    }
}
