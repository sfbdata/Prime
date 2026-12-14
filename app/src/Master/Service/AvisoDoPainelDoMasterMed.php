<?php

declare(strict_types=1);

namespace App\Master\Service;

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A mensagem que o Master lê no toast do /master/med depois de uma ação (desenho 05, janela e aviso). Fica na sessão,
 * numa chave própria, e NÃO no flash bag: o `base.html.twig` mostra todo flash como alerta do sistema, e aqui o aviso
 * é do painel, dentro da página. Lida uma vez: {@see retirar()} apaga.
 */
final class AvisoDoPainelDoMasterMed
{
    public const TIPO_OK = 'ok';
    public const TIPO_ERRO = 'erro';

    private const CHAVE = 'master_med_aviso';

    public function __construct(private readonly RequestStack $requisicoes)
    {
    }

    public function guardar(string $tipo, string $texto): void
    {
        $this->sessao()?->set(self::CHAVE, ['tipo' => $tipo === self::TIPO_OK ? self::TIPO_OK : self::TIPO_ERRO, 'texto' => $texto]);
    }

    /** @return array{tipo: string, texto: string}|null */
    public function retirar(): ?array
    {
        $sessao = $this->sessao();
        $aviso = $sessao?->remove(self::CHAVE);

        return \is_array($aviso) && \is_string($aviso['tipo'] ?? null) && \is_string($aviso['texto'] ?? null)
            ? ['tipo' => $aviso['tipo'], 'texto' => $aviso['texto']]
            : null;
    }

    private function sessao(): ?\Symfony\Component\HttpFoundation\Session\SessionInterface
    {
        try {
            return $this->requisicoes->getSession();
        } catch (SessionNotFoundException) {
            return null;
        }
    }
}
