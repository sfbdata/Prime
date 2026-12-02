<?php

declare(strict_types=1);

namespace App\Metricas\Service;

/**
 * Traduz o caminho de uma tela (`/pasta/12`) no nome do módulo. Só o NOME do módulo é guardado: o caminho, o número
 * da pasta e o resto da URL nunca chegam ao banco (spec metricas-e-consentimento-login-v137 §3). Lista fixa: primeiro
 * trecho do caminho; o que não está na lista conta como "Outra".
 */
final class ModuloDaTela
{
    public const OUTRA = 'Outra';
    public const CAMINHO_MAXIMO = 200;

    private const MODULOS = [
        'dashboard' => 'Painel',
        'inicio' => 'Painel',
        'pasta' => 'Pasta',
        'processos' => 'Pasta',
        'cliente' => 'Clientes',
        'clientes' => 'Clientes',
        'expediente' => 'Expediente',
        'agenda' => 'Agenda',
        'agendador' => 'Agenda',
        'cobrancas' => 'Cobranças',
        'kanban' => 'Tarefas',
        'tarefas' => 'Tarefas',
        'demandas' => 'Demandas',
        'ponto' => 'Ponto Eletrônico',
        'push-processual' => 'Push Processual',
        'djen' => 'Publicações',
        'calculo' => 'Cálculo',
        'assinatura' => 'Assinatura',
        'assinar' => 'Assinatura',
        'voto' => 'Voto',
        'votar' => 'Voto',
        'contribua' => 'Contribuição',
        'indicacao' => 'Convidar Amigos',
        'service-desk' => 'Service Desk',
        'servicedesk' => 'Service Desk',
        'suporte' => 'Service Desk',
        'trabalho-externo' => 'Trabalho Externo',
        'vagas' => 'Site de vagas',
        'vagas-juridicas' => 'Site de vagas',
        'perfil' => 'Meu Perfil',
        'conta' => 'Meu Perfil',
        'escritorio' => 'Meu Escritório',
        'tenant' => 'Meu Escritório',
        'central' => 'Central',
        'notificacoes' => 'Notificações',
        'chat-ia' => 'Assistente de I.A.',
        'master' => 'Master',
        'login' => 'Login',
        'cadastro' => 'Login',
        'register' => 'Login',
        'senha' => 'Login',
        'auditoria' => 'Auditoria',
        'ajuda' => 'Ajuda',
        'novidades' => 'Novidades',
        'termos' => 'Termos e política',
        'politica-de-privacidade' => 'Termos e política',
    ];

    /** Devolve o módulo do caminho, ou null quando o texto nem é um caminho (quem manda lixo não é contado). */
    public function doCaminho(string $caminho): ?string
    {
        if ($caminho === '' || $caminho[0] !== '/' || \strlen($caminho) > self::CAMINHO_MAXIMO) {
            return null;
        }
        $semResto = preg_split('/[?#]/', $caminho, 2)[0];
        $primeiro = strtolower(explode('/', ltrim($semResto, '/'), 2)[0]);

        // A raiz leva ao painel inicial.
        return $primeiro === '' ? self::MODULOS['dashboard'] : (self::MODULOS[$primeiro] ?? self::OUTRA);
    }
}
