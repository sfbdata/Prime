<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\Repository\RedefinicaoSenhaRepository;
use App\Auth\Service\ForcaDaSenha;
use App\Auth\Service\RedefinicaoSenhaMailerInterface;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Tenant\Service\HistoricoDaFicha;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Troca de senha pela ficha do colaborador (edit-role). Quem pode trocar a senha de quem é da `HierarquiaDePerfis`, que o
 * controller confere antes. Aqui ficam as regras da senha: a régua das outras telas para todos e, quando a pessoa troca
 * a PRÓPRIA senha, a senha atual, com o mesmo limite de tentativas do Meu Perfil (`perfil_senha_atual`).
 */
final class TrocarSenhaPelaFichaUseCase
{
    public const SENHA_ATUAL_INCORRETA = 'Senha atual incorreta.';
    public const SENHA_IGUAL_A_ATUAL = 'A nova senha precisa ser diferente da atual.';

    /** A chave de cada recusa no catálogo de idiomas; o português de lá é igual ao daqui. */
    public const CHAVE_DA_RECUSA = [
        ForcaDaSenha::ERRO => 'escritorio.editar_usuario.recusa.senha_fora_da_regua',
        AlterarSenhaUseCase::MUITAS_TENTATIVAS => 'escritorio.editar_usuario.recusa.senha_muitas_tentativas',
        self::SENHA_ATUAL_INCORRETA => 'escritorio.editar_usuario.recusa.senha_atual_incorreta',
        self::SENHA_IGUAL_A_ATUAL => 'escritorio.editar_usuario.recusa.senha_igual_a_atual',
    ];

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly RateLimiterFactoryInterface $perfilSenhaAtualLimiter,
        private readonly HistoricoDaFicha $historico,
        private readonly RedefinicaoSenhaRepository $redefinicaoRepository,
        private readonly RedefinicaoSenhaMailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Só confere, não grava: o formulário da ficha mostra a recusa antes de salvar o resto.
     *
     * @throws \DomainException com o texto para a tela
     */
    public function conferir(User $ator, User $alvo, string $novaSenha, string $senhaAtual): void
    {
        if (strlen($novaSenha) > ForcaDaSenha::MAXIMO_EM_BYTES || !ForcaDaSenha::aceita($novaSenha)) {
            throw new \DomainException(ForcaDaSenha::ERRO);
        }
        if (!self::propria($ator, $alvo)) {
            return;
        }
        if (!$this->perfilSenhaAtualLimiter->create((string) $alvo->getId())->consume()->isAccepted()) {
            throw new \DomainException(AlterarSenhaUseCase::MUITAS_TENTATIVAS);
        }
        if (!$this->passwordHasher->isPasswordValid($alvo, $senhaAtual)) {
            throw new \DomainException(self::SENHA_ATUAL_INCORRETA);
        }
        if ($senhaAtual === $novaSenha) {
            throw new \DomainException(self::SENHA_IGUAL_A_ATUAL);
        }
    }

    /** Troca a senha já conferida e registra quem trocou a de quem. A senha nunca vai para a trilha. O `flush` é da ficha. */
    public function executar(User $ator, User $alvo, Tenant $tenant, string $novaSenha): void
    {
        $alvo->setPassword($this->passwordHasher->hashPassword($alvo, $novaSenha));
        // Como no Meu Perfil (AlterarSenhaUseCase): o link ou código pedido antes da troca deixa de valer.
        $this->redefinicaoRepository->invalidarPendentesDoUsuario($alvo);
        $this->historico->registrar(HistoricoDaFicha::SENHA, $ator, $alvo, $tenant, ['password']);
    }

    /** Depois do `flush`: avisa a dona da conta que outra pessoa trocou a senha dela. Erro de envio não desfaz a troca. */
    public function avisar(User $ator, User $alvo, Tenant $tenant): void
    {
        if (self::propria($ator, $alvo)) {
            return;
        }
        try {
            $this->mailer->avisarSenhaAlterada($alvo, (string) $tenant->getName());
        } catch (\Throwable $e) {
            $this->logger->error('Aviso de senha alterada não saiu.', ['exception' => $e, 'userId' => $alvo->getId()]);
        }
    }

    public static function propria(User $ator, User $alvo): bool
    {
        return $ator === $alvo || ($ator->getId() !== null && $ator->getId() === $alvo->getId());
    }
}
