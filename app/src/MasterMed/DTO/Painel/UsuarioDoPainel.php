<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Uma linha da aba Usuários e CRMs. */
final readonly class UsuarioDoPainel
{
    public const ESTADO_APOIO = 'apoio';
    public const ESTADO_PODE_ANUNCIAR = 'pode_anunciar';
    public const ESTADO_SEM_RQE = 'sem_rqe';
    public const ESTADO_A_CONFERIR = 'a_conferir';

    public function __construct(
        public string $nome,
        public string $iniciais,
        public bool $titular,
        /** Avatar verde: titular de conta que tem inscrição. */
        public bool $comInscricao,
        /** Titular: endereço do site da conta. */
        public ?string $enderecoDoSite,
        /** Secretária: nome do médico da conta. */
        public ?string $nomeDoMedico,
        public ?string $crmPrincipal,
        public ?string $crmSecundaria,
        public ?string $rqe,
        public ?string $especialidade,
        /** Uma das constantes `ESTADO_*`: define o selo de Publicidade e o de Situação. */
        public string $estado,
        /** Papel, nome, CRM e RQE em minúsculas, para a busca no cliente. */
        public string $busca,
    ) {
    }
}
