<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * A marca do cadastro facial recém-feito (M19.1, spec facial-sem-fornecedor-m19-1, decisão (c); PR 4): o
 * `POST /ponto/facial/cadastrar` que grava o template deixa na sessão {escritório, pessoa, criado}. A batida seguinte
 * dessa pessoa, nesse escritório e dentro de 90 s, passa pela facial obrigatória como "Registro no sistema", sem
 * evento: o cadastro acabou de provar o rosto, e sem isso a primeira batida de quem se cadastra ficaria presa no 422
 * da obrigatória (o template já existe, mas a tela ainda não conferiu).
 *
 * Só o servidor escreve e só o servidor lê: o navegador não tem como pedir a passagem. É de USO ÚNICO, como o
 * {@see DesafioDaFacial}: qualquer tentativa de consumir apaga a marca, e um cadastro novo a substitui. Sem a marca,
 * nada muda.
 */
final class CadastroFacialRecemFeito
{
    /** A validade da marca, em segundos (a mesma do desafio). */
    public const VALIDADE_EM_SEGUNDOS = 90;

    public const CHAVE_DA_SESSAO = 'ponto_facial_cadastro_recente';

    public function __construct(
        private readonly ClockInterface $relogio,
    ) {
    }

    public function marcar(SessionInterface $sessao, int $escritorioId, int $pessoaId): void
    {
        $sessao->set(self::CHAVE_DA_SESSAO, [
            'escritorio' => $escritorioId,
            'pessoa' => $pessoaId,
            'criado' => $this->relogio->now()->getTimestamp(),
        ]);
    }

    /**
     * Consome a marca: true só se ela é desta pessoa, deste escritório e ainda dentro dos 90 s. Apaga a marca em
     * qualquer caso: uso único.
     */
    public function consumir(SessionInterface $sessao, int $escritorioId, int $pessoaId): bool
    {
        $guardada = $sessao->get(self::CHAVE_DA_SESSAO);
        $sessao->remove(self::CHAVE_DA_SESSAO);

        if (!\is_array($guardada) || !\is_int($guardada['escritorio'] ?? null) || !\is_int($guardada['pessoa'] ?? null)
            || !\is_int($guardada['criado'] ?? null)) {
            return false;
        }
        if ($guardada['escritorio'] !== $escritorioId || $guardada['pessoa'] !== $pessoaId) {
            return false;
        }

        return $this->relogio->now()->getTimestamp() - $guardada['criado'] <= self::VALIDADE_EM_SEGUNDOS;
    }
}
