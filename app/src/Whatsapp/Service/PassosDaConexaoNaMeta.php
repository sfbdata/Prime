<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\TokenIlegivel;
use App\Whatsapp\Exception\WhatsappSemChave;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\DadosDoNumero;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use Psr\Log\LoggerInterface;

/**
 * Os passos comuns ao Embedded Signup ({@see \App\Whatsapp\UseCase\ConcluirCadastroNaMetaUseCase}) e ao plano B do
 * Master ({@see \App\Whatsapp\UseCase\ConectarManualmenteUseCase}): conferir antes de chamar a Meta, provar que o token
 * alcança o número e a conta, e gravar a conexão com o token cifrado.
 *
 * Toda falha da Meta vira {@see MetaNaoConcluiuOPedido}: no log vão só o passo, o código e o status da Meta (nunca o
 * token nem a mensagem crua); na tela, um texto simples.
 */
final class PassosDaConexaoNaMeta
{
    private const ID_DA_META = '/^\d{1,32}\z/';

    public function __construct(
        private readonly ClienteDaMeta $meta,
        private readonly CofreDoWhatsapp $cofre,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** O `waba_id` e o `phone_number_id` só com dígitos, como a Meta os cria. */
    public function exigirIdentificadores(string $wabaId, string $phoneNumberId): void
    {
        if (1 !== preg_match(self::ID_DA_META, $wabaId) || 1 !== preg_match(self::ID_DA_META, $phoneNumberId)) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.identificadores_invalidos');
        }
    }

    /** Sem a chave de cifra, o token não teria onde ficar: nada é pedido à Meta. */
    public function exigirCofre(): void
    {
        if (!$this->cofre->configurado()) {
            throw new WhatsappNaoConfiguradoNoServidor();
        }
    }

    /**
     * O número ou a conta (WABA) já está ligado a outro escritório, ou esta conexão ainda guarda o token de OUTRO
     * número (trocar o número é desconectar e conectar de novo): recusa antes de qualquer chamada à Meta.
     */
    public function exigirNumeroDisponivel(Tenant $tenant, ?ConexaoWhatsapp $conexao, string $phoneNumberId, string $wabaId): void
    {
        if ($this->conexoes->phoneNumberIdEmUsoPorOutroEscritorio($phoneNumberId, $tenant)) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.numero_de_outro_escritorio');
        }
        if ($this->conexoes->wabaIdEmUsoPorOutroEscritorio($wabaId, $tenant)) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.conta_de_outro_escritorio');
        }
        if (null !== $conexao && null !== $conexao->getTokenCifrado() && $conexao->getPhoneNumberId() !== $phoneNumberId) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.trocar_numero');
        }
    }

    /**
     * As credenciais de uma conexão que precisa estar Conectada (nome e foto do perfil). Token que não abre pede para
     * conectar de novo; chave ausente no servidor é 503.
     */
    public function acessoDaConectada(ConexaoWhatsapp $conexao): AcessoAMeta
    {
        if (!$conexao->estaConectada()) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.nao_conectada');
        }
        try {
            return $this->cofre->acessoDe($conexao);
        } catch (TokenIlegivel) {
            throw new ConexaoNaoPermiteAAcao('whatsapp.conexao.recusa.reconectar');
        } catch (WhatsappSemChave) {
            throw new WhatsappNaoConfiguradoNoServidor();
        }
    }

    /**
     * Lê o número (o token alcança o número; sem um número utilizável, para aqui) e assina os webhooks na conta (o token
     * alcança a conta).
     */
    public function provar(AcessoAMeta $acesso): DadosDoNumero
    {
        $numero = $this->naMeta('lerNumero', fn (): DadosDoNumero => $this->meta->lerNumero($acesso));
        self::numeroE164($numero->numeroExibido);
        $this->naMeta('assinarWebhooks', fn () => $this->meta->assinarWebhooks($acesso));

        return $numero;
    }

    /**
     * Chama a Meta num passo nomeado. Falha vira {@see MetaNaoConcluiuOPedido}, com o log só do passo e do código.
     *
     * @template T
     *
     * @param \Closure(): T $chamada
     *
     * @return T
     */
    public function naMeta(string $passo, \Closure $chamada): mixed
    {
        try {
            return $chamada();
        } catch (FalhaNaMeta $e) {
            $this->logger->warning('WhatsApp: a Meta recusou um passo da conexão.', ['passo' => $passo, 'codigo' => $e->codigo, 'status' => $e->status]);

            throw new MetaNaoConcluiuOPedido($e->codigo, $passo);
        }
    }

    /** Cifra o token com o escritório e o número e deixa a conexão Conectada, com o que a Meta disse do número. */
    public function gravarConectada(ConexaoWhatsapp $conexao, AcessoAMeta $acesso, DadosDoNumero $numero): void
    {
        $e164 = self::numeroE164($numero->numeroExibido);
        $cifrado = $this->cofre->cifrar($acesso->token, (int) $conexao->getTenant()->getId(), $acesso->phoneNumberId);
        $conexao->concluir($e164, $acesso->phoneNumberId, $acesso->wabaId, $cifrado, CofreDoWhatsapp::VERSAO, $numero->nomeVerificado);
        $conexao->atualizarDaMeta($numero->nomeVerificado, $numero->qualidade, $conexao->getLimiteDeDestinatarios(), $numero->contaComercialOficial);
        try {
            $this->conexoes->salvar($conexao, flush: true);
        } catch (UniqueConstraintViolationException $e) {
            // Outro escritório ganhou a corrida pelo mesmo número (ou pela mesma conta) entre a conferência e a gravação.
            throw new ConexaoNaoPermiteAAcao(str_contains($e->getMessage(), 'waba_id')
                ? 'whatsapp.conexao.recusa.conta_de_outro_escritorio'
                : 'whatsapp.conexao.recusa.numero_de_outro_escritorio');
        }
    }

    /** "+55 61 90000-0000" vira "+5561900000000". Sem 8 a 15 dígitos, a Meta não devolveu um número utilizável. */
    private static function numeroE164(string $exibido): string
    {
        $digitos = (string) preg_replace('/\D+/', '', $exibido);
        if (1 !== preg_match('/^\d{8,15}\z/', $digitos)) {
            throw new MetaNaoConcluiuOPedido(FalhaNaMeta::SEM_RESPOSTA, 'lerNumero');
        }

        return '+' . $digitos;
    }
}
