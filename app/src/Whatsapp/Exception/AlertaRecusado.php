<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

use App\Whatsapp\Entity\ModeloDeAlerta;
use Symfony\Component\HttpFoundation\Response;

/**
 * Um pedido da aba Alerta (F121, F122, C28) recusado. A mensagem é a chave do catálogo (`whatsapp.alerta.recusa.*`),
 * traduzida por quem leva a recusa à tela; o código é o status HTTP.
 */
final class AlertaRecusado extends \DomainException
{
    /** @param array<string, int> $parametros */
    private function __construct(string $chave, int $status, private readonly array $parametros = [])
    {
        parent::__construct($chave, $status);
    }

    /** A aba Alerta é do usuário primário (§5). */
    public static function soPrimario(): self
    {
        return new self('whatsapp.alerta.recusa.so_primario', Response::HTTP_FORBIDDEN);
    }

    public static function modeloNaoEncontrado(): self
    {
        return new self('whatsapp.alerta.recusa.modelo_nao_encontrado', Response::HTTP_NOT_FOUND);
    }

    public static function nomeVazio(): self
    {
        return new self('whatsapp.alerta.recusa.nome_vazio', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function nomeLongo(): self
    {
        return new self('whatsapp.alerta.recusa.nome_longo', Response::HTTP_UNPROCESSABLE_ENTITY, ['maximo' => ModeloDeAlerta::NOME_MAXIMO]);
    }

    public static function textoVazio(): self
    {
        return new self('whatsapp.alerta.recusa.texto_vazio', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function textoLongo(): self
    {
        return new self('whatsapp.alerta.recusa.texto_longo', Response::HTTP_UNPROCESSABLE_ENTITY, ['maximo' => ModeloDeAlerta::TEXTO_MAXIMO]);
    }

    public static function limiteDeModelos(): self
    {
        return new self('whatsapp.alerta.recusa.limite_de_modelos', Response::HTTP_UNPROCESSABLE_ENTITY, ['maximo' => ModeloDeAlerta::MAXIMO_POR_ESCRITORIO]);
    }

    public static function numeroInvalido(): self
    {
        return new self('whatsapp.alerta.recusa.numero_invalido', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return array<string, int> */
    public function getParametros(): array
    {
        return $this->parametros;
    }
}
