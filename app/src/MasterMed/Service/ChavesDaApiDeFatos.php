<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Os pares (identificador, segredo) com que o Med assina os fatos da API 1 (spec master-med 7.0). Só por variável de
 * ambiente, nunca em código, tabela ou log. São dois pares para a troca de chave sem parar: os dois valem ao mesmo
 * tempo. Par com identificador ou segredo vazio não vale; sem nenhum par válido, nenhuma chave é conhecida e toda
 * chamada recebe 401.
 */
final class ChavesDaApiDeFatos
{
    public function __construct(
        #[Autowire(env: 'default::MED_FATOS_CHAVE_ID')]
        private readonly ?string $idDaChave,
        #[Autowire(env: 'default::MED_FATOS_SEGREDO')]
        #[\SensitiveParameter]
        private readonly ?string $segredo,
        #[Autowire(env: 'default::MED_FATOS_CHAVE_ID_2')]
        private readonly ?string $idDaChave2,
        #[Autowire(env: 'default::MED_FATOS_SEGREDO_2')]
        #[\SensitiveParameter]
        private readonly ?string $segredo2,
    ) {
    }

    /** O segredo da chave pedida; nulo quando a chave não é de nenhum par válido. */
    public function segredoDa(string $idDaChave): ?string
    {
        if ($idDaChave === '') {
            return null;
        }
        foreach ([[$this->idDaChave, $this->segredo], [$this->idDaChave2, $this->segredo2]] as [$id, $segredo]) {
            if ($id !== null && hash_equals($id, $idDaChave) && $segredo !== null && $segredo !== '') {
                return $segredo;
            }
        }

        return null;
    }
}
