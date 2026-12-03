<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * O desafio da prova de vida (M19.1, spec facial-sem-fornecedor-m19-1, seções 2 e 6): o servidor sorteia o lado para a
 * pessoa virar o rosto ("esquerda" ou "direita", sempre o da pessoa) e guarda na sessão {id aleatório, lado, criado,
 * escritório}. Vale 120 s e é de USO ÚNICO: qualquer tentativa de consumir (certa, errada ou vencida) apaga o desafio, e
 * um desafio novo substitui o anterior. O desafio de um escritório não vale em outro (a sessão pode trocar de escritório).
 *
 * Os 120 s cobrem a captura guiada ao vivo (até 75 s), a permissão da câmera antes dela e o envio dos quadros depois. A
 * consulta de pose só confere o desafio ({@see self::conferir()}): não o gasta nem estica o prazo.
 *
 * O id é o recibo que o navegador devolve junto com os quadros; sem ele, ou com o de outra sessão, a captura é recusada.
 * O lado nunca vem do navegador: quem diz o lado ao motor é este desafio.
 */
final class DesafioDaFacial
{
    /** A validade do desafio, em segundos. */
    public const VALIDADE_EM_SEGUNDOS = 120;

    private const CHAVE_DA_SESSAO = 'ponto_facial_desafio';

    public function __construct(
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * Sorteia o lado (aleatório criptográfico) e guarda o desafio na sessão, no lugar de qualquer outro.
     *
     * @return array{id: string, lado: string}
     */
    public function sortear(SessionInterface $sessao, int $escritorioId): array
    {
        $id = bin2hex(random_bytes(16));
        $lado = MotorFacial::LADOS[random_int(0, \count(MotorFacial::LADOS) - 1)];
        $sessao->set(self::CHAVE_DA_SESSAO, [
            'id' => $id,
            'lado' => $lado,
            'criado' => $this->relogio->now()->getTimestamp(),
            'escritorio' => $escritorioId,
        ]);

        return ['id' => $id, 'lado' => $lado];
    }

    /**
     * Consome o desafio: devolve o lado se o id é o guardado, do mesmo escritório e ainda dentro dos 120 s; senão, null
     * (vencido, de outro id, de outro escritório ou já usado). Apaga o desafio em qualquer caso: uso único.
     */
    public function consumir(SessionInterface $sessao, string $id, int $escritorioId): ?string
    {
        $lado = $this->conferir($sessao, $id, $escritorioId);
        $sessao->remove(self::CHAVE_DA_SESSAO);

        return $lado;
    }

    /**
     * O lado do desafio, com as mesmas regras do {@see self::consumir()}, sem mexer na sessão: o desafio continua valendo
     * pelo tempo que faltava.
     */
    public function conferir(SessionInterface $sessao, string $id, int $escritorioId): ?string
    {
        $guardado = $sessao->get(self::CHAVE_DA_SESSAO);

        if (!\is_array($guardado) || !\is_string($guardado['id'] ?? null) || !\is_string($guardado['lado'] ?? null)
            || !\is_int($guardado['criado'] ?? null) || !\is_int($guardado['escritorio'] ?? null)) {
            return null;
        }
        if ($id === '' || !hash_equals($guardado['id'], $id) || $guardado['escritorio'] !== $escritorioId) {
            return null;
        }
        if ($this->relogio->now()->getTimestamp() - $guardado['criado'] > self::VALIDADE_EM_SEGUNDOS) {
            return null;
        }

        return \in_array($guardado['lado'], MotorFacial::LADOS, true) ? $guardado['lado'] : null;
    }
}
