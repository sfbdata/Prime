<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * Por que a guarda (spec whatsapp-api-oficial-1812, §9 O2) segurou um envio. O texto é o que a tela mostra; os do
 * bloqueio, do descadastro e da janela são os do desenho 22.
 */
enum MotivoDaRecusaDoEnvio: string
{
    case Bloqueado = 'bloqueado';
    case Descadastrado = 'descadastrado';
    case ForaDaJanela = 'fora_da_janela';
    case ModeloNaoAprovado = 'modelo_nao_aprovado';
    case SemConsentimento = 'sem_consentimento';
    case CotaEsgotada = 'cota_esgotada';

    public function texto(): string
    {
        return match ($this) {
            self::Bloqueado => 'Contato bloqueado: este número não consegue enviar mensagens ao escritório, e o escritório não envia para ele. Pelo menu da conversa é possível desbloquear.',
            self::Descadastrado => 'Este contato pediu para não receber mensagens. O envio está bloqueado, conforme a política da Meta e a LGPD.',
            self::ForaDaJanela => 'Fora da janela de 24 horas, só modelo aprovado pela Meta, na categoria certa: marketing, utilidade ou autenticação.',
            self::ModeloNaoAprovado => 'Este modelo não está aprovado pela Meta. Só modelo aprovado é enviado.',
            self::SemConsentimento => 'Fora da janela de 24 horas, o envio precisa do consentimento do contato registrado no BlueJus.',
            self::CotaEsgotada => 'A conta do escritório na Meta chegou ao limite de contatos novos em 24 horas. Tente de novo mais tarde.',
        };
    }
}
