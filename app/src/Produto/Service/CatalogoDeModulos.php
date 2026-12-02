<?php

declare(strict_types=1);

namespace App\Produto\Service;

use App\Produto\Enum\Produto;

/**
 * Os 13 módulos que o usuário primário liga e desliga em Configurações > Módulos do escritório (desenho bj-config.js
 * `MODS`, na ordem dele). Para cada um:
 *  - `produto`: o produto contratado que o módulo exige. Sem ele o módulo nem aparece na lista (a regra só esconde).
 *  - `recurso`: a chave de "Telas e recursos" do Master que também o controla, se houver (desligada pelo Master, o
 *    módulo sai da lista do mesmo jeito).
 *  - `rotas`: prefixos do NOME da rota que o módulo desligado bloqueia (vence o prefixo mais longo, como no
 *    {@see CatalogoDeProdutos}). Rota pública, de núcleo ou de plataforma nunca é bloqueada.
 *  - `atalho`: a chave do atalho da barra do topo ({@see \App\Profile\Preferencia\AtalhosDoTopo}), se houver.
 */
final class CatalogoDeModulos
{
    /** @var array<string, array{produto: Produto, recurso: ?string, rotas: list<string>, atalho: ?string}> */
    private const MODULOS = [
        'demandas'    => ['produto' => Produto::Expediente, 'recurso' => null, 'rotas' => ['demandas_'], 'atalho' => 'demandas'],
        'metas'       => ['produto' => Produto::Expediente, 'recurso' => 'metas', 'rotas' => ['tarefa_minhas'], 'atalho' => 'metas'],
        'push'        => ['produto' => Produto::Expediente, 'recurso' => null, 'rotas' => ['push_processual_'], 'atalho' => 'push'],
        'assinatura'  => ['produto' => Produto::Assinatura, 'recurso' => 'assinatura', 'rotas' => ['assinatura_eletronica_'], 'atalho' => 'assinatura'],
        'agenda'      => ['produto' => Produto::Expediente, 'recurso' => null, 'rotas' => ['agenda_', 'app_agenda_'], 'atalho' => 'agenda'],
        'trabalho'    => ['produto' => Produto::Expediente, 'recurso' => 'trabalho', 'rotas' => ['trabalho_externo_'], 'atalho' => 'trabalho'],
        'ponto'       => ['produto' => Produto::Ponto, 'recurso' => 'ponto', 'rotas' => ['ponto_'], 'atalho' => 'ponto'],
        'voto'        => ['produto' => Produto::Voto, 'recurso' => 'voto', 'rotas' => ['voto_'], 'atalho' => 'voto'],
        'calculo'     => ['produto' => Produto::Calculo, 'recurso' => null, 'rotas' => ['calculo_'], 'atalho' => 'calculo'],
        'servicedesk' => ['produto' => Produto::Expediente, 'recurso' => null, 'rotas' => ['service_desk_'], 'atalho' => 'servicedesk'],
        'cobrancas'   => ['produto' => Produto::Cobrancas, 'recurso' => null, 'rotas' => ['cobranca_'], 'atalho' => null],
        'kanban'      => ['produto' => Produto::Kanban, 'recurso' => null, 'rotas' => ['kanban_'], 'atalho' => null],
        'ia'          => ['produto' => Produto::Ia, 'recurso' => null, 'rotas' => ['chat_ia_', 'inteligencia_', 'central_ia_'], 'atalho' => null],
    ];

    /**
     * Rotas que começam com o prefixo de um módulo mas servem a outra tela que continua aberta: as horas pagas são uma
     * aba da ficha do colaborador (Escritório > Usuários). Assim como a jornada, o home office e as justificativas
     * dessa ficha (rotas `app_*`, fora dos prefixos), não somem com o Ponto desligado.
     */
    private const LIVRES = ['ponto_horas_pagas_'];

    /** @return list<string> as chaves, na ordem do desenho */
    public static function chaves(): array
    {
        return array_keys(self::MODULOS);
    }

    public static function existe(string $chave): bool
    {
        return isset(self::MODULOS[$chave]);
    }

    public static function produto(string $chave): Produto
    {
        return self::MODULOS[$chave]['produto'];
    }

    public static function recurso(string $chave): ?string
    {
        return self::MODULOS[$chave]['recurso'];
    }

    public static function atalho(string $chave): ?string
    {
        return self::MODULOS[$chave]['atalho'];
    }

    /** @return list<string> */
    public static function prefixos(string $chave): array
    {
        return self::MODULOS[$chave]['rotas'];
    }

    /** O módulo dono da rota (prefixo mais longo), ou null se a rota não é de nenhum módulo. */
    public static function moduloDaRota(string $rota): ?string
    {
        foreach (self::LIVRES as $livre) {
            if (str_starts_with($rota, $livre)) {
                return null;
            }
        }
        $achado = null;
        $tamanho = 0;
        foreach (self::MODULOS as $chave => $modulo) {
            foreach ($modulo['rotas'] as $prefixo) {
                if (strlen($prefixo) > $tamanho && str_starts_with($rota, $prefixo)) {
                    $achado = $chave;
                    $tamanho = strlen($prefixo);
                }
            }
        }

        return $achado;
    }
}
