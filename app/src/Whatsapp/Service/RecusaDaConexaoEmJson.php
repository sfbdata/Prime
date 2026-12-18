<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\EscritorioDoPlanoBNaoEncontrado;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\TokenIlegivel;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Exception\WhatsappSemChave;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As recusas da aba Conexão e do plano B do Master como JSON `{erro}`, com o texto do catálogo
 * (`whatsapp.conexao.recusa.*`). Nenhuma resposta leva a mensagem crua da Meta, o token ou o PIN. O que não é recusa
 * conhecida volta null, e quem chama relança.
 */
final class RecusaDaConexaoEmJson
{
    public const SEM_ACESSO = 'whatsapp.conexao.recusa.sem_acesso';
    public const TOKEN_INVALIDO = 'whatsapp.conexao.recusa.token_invalido';

    public function __construct(
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    public function resposta(\Throwable $erro): ?JsonResponse
    {
        [$chave, $status] = match (true) {
            $erro instanceof AccessDeniedException => [self::SEM_ACESSO, Response::HTTP_FORBIDDEN],
            $erro instanceof SoOPrimarioConfiguraOWhatsapp => [SoOPrimarioConfiguraOWhatsapp::CHAVE, Response::HTTP_FORBIDDEN],
            $erro instanceof PedidoDaConexaoInvalido => [$erro->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY],
            $erro instanceof ConexaoNaoPermiteAAcao => [$erro->getMessage(), Response::HTTP_CONFLICT],
            $erro instanceof TokenIlegivel => ['whatsapp.conexao.recusa.reconectar', Response::HTTP_CONFLICT],
            $erro instanceof EscritorioDoPlanoBNaoEncontrado => [EscritorioDoPlanoBNaoEncontrado::CHAVE, Response::HTTP_NOT_FOUND],
            $erro instanceof MetaNaoConcluiuOPedido => [MetaNaoConcluiuOPedido::CHAVE, Response::HTTP_BAD_GATEWAY],
            $erro instanceof WhatsappNaoConfiguradoNoServidor, $erro instanceof WhatsappSemChave => [WhatsappNaoConfiguradoNoServidor::CHAVE, Response::HTTP_SERVICE_UNAVAILABLE],
            default => [null, 0],
        };

        return null === $chave ? null : $this->recusa($chave, $status);
    }

    public function recusa(string $chave, int $status): JsonResponse
    {
        return new JsonResponse(['erro' => $this->tradutor->trans($chave)], $status);
    }
}
