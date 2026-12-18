<?php

declare(strict_types=1);

namespace App\Shared\Service;

/**
 * Confere os segredos de produção antes do go-live (auditoria 4.11): o APP_SECRET assina o HMAC do código de troca
 * de senha, a referência de recarga, o link rastreado, o descadastro e o lembrar-me; as chaves de cifra guardam os
 * tokens do sync e o certificado do banco do Contribua. Na Assinatura de documentos, o segredo do link e do código, a
 * chave que cifra a selfie da Reforçada, o segredo do código de validação do selo e o token do validador de PDF
 * (este, vazio, é aviso e não problema). No Ponto, o token do serviço facial e a chave que cifra o template facial
 * (vazios também são só aviso). No WhatsApp, a chave do token da Meta, os identificadores e o segredo do app e o token
 * de verificação do webhook (vazios, só aviso). Nenhum problema nem aviso devolvido traz o valor conferido.
 */
final class ConferenteDeSegredos
{
    public const TAMANHO_MINIMO_DO_APP_SECRET = 32;

    /** A mesma conta do `ChaveDaAssinatura::configurada()` e do `ChaveDoSelo::configurada()` (o Shared não depende do domínio). */
    public const TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA = 32;

    /**
     * @param string $modelo conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, em texto para o operador; vazio quando está tudo certo
     */
    public function conferir(string $appSecret, string $chaveDoSync, string $chaveDoContribua, string $modelo): array
    {
        $doModelo = self::valoresDoModelo($modelo);
        $problemas = [];

        if (mb_strlen($appSecret) < self::TAMANHO_MINIMO_DO_APP_SECRET) {
            $problemas[] = sprintf('APP_SECRET tem menos de %d caracteres. Gere outro com: php -r \'echo bin2hex(random_bytes(32));\'', self::TAMANHO_MINIMO_DO_APP_SECRET);
        } elseif (self::igualAoModelo($appSecret, $doModelo['APP_SECRET'] ?? '')) {
            $problemas[] = 'APP_SECRET é o mesmo do .env.prod.example (público no repositório). Gere outro.';
        }

        foreach (['SYNC_CRYPTO_KEY' => $chaveDoSync, 'CONTRIBUA_CRYPTO_KEY' => $chaveDoContribua] as $nome => $chave) {
            $problema = self::problemaDaChaveDeCifra($nome, $chave, $doModelo[$nome] ?? '');
            if ($problema !== null) {
                $problemas[] = $problema;
            }
        }

        return $problemas;
    }

    /**
     * Os segredos da Assinatura de documentos, com as mesmas regras de quem os usa: o `ASSINATURA_SEGREDO` com ao
     * menos 32 caracteres sem contar espaço e quebra de linha das pontas (`ChaveDaAssinatura`); a
     * `ASSINATURA_SELFIE_CHAVE` com 64 hexadecimais e nada antes nem depois (`CofreDaSelfie`). Nenhum dos dois igual ao
     * do modelo.
     *
     * @param string $modelo conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo
     */
    public function conferirAssinatura(
        #[\SensitiveParameter] string $segredo,
        #[\SensitiveParameter] string $chaveDaSelfie,
        string $modelo,
    ): array {
        $doModelo = self::valoresDoModelo($modelo);
        $problemas = [];

        if (\strlen(trim($segredo)) < self::TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA) {
            $problemas[] = sprintf('ASSINATURA_SEGREDO ausente ou com menos de %d caracteres. Siga docs/runbooks/assinatura-segredo-em-producao.md.', self::TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA);
        } elseif (self::igualAoModelo($segredo, $doModelo['ASSINATURA_SEGREDO'] ?? '')) {
            $problemas[] = 'ASSINATURA_SEGREDO é o mesmo do .env.prod.example (público no repositório). Gere outro.';
        }

        if ($chaveDaSelfie === '') {
            $problemas[] = 'ASSINATURA_SELFIE_CHAVE não está definida: a assinatura Reforçada fica recusada. Siga docs/runbooks/assinatura-selfie-chave-em-producao.md.';
        } elseif (preg_match('/^[0-9a-fA-F]{64}\z/', $chaveDaSelfie) !== 1) {
            $problemas[] = 'ASSINATURA_SELFIE_CHAVE fora do formato: precisa de 64 caracteres hexadecimais, sem espaço nem quebra de linha.';
        } elseif (self::igualAoModelo($chaveDaSelfie, $doModelo['ASSINATURA_SELFIE_CHAVE'] ?? '')) {
            $problemas[] = 'ASSINATURA_SELFIE_CHAVE é a mesma do .env.prod.example (pública no repositório). Gere outra.';
        }

        return $problemas;
    }

    /**
     * O segredo do código de validação do selo da Assinatura (etapa 3), com a regra de quem o usa (`ChaveDoSelo`): ao
     * menos 32 caracteres sem contar espaço e quebra de linha das pontas. Nunca igual ao do modelo, ao
     * `ASSINATURA_SEGREDO` nem ao `APP_SECRET` (segredo próprio).
     *
     * @param string $modelo conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo
     */
    public function conferirSelo(
        #[\SensitiveParameter] string $segredoDoSelo,
        #[\SensitiveParameter] string $segredoDaAssinatura,
        #[\SensitiveParameter] string $appSecret,
        string $modelo,
    ): array {
        if (\strlen(trim($segredoDoSelo)) < self::TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA) {
            return [sprintf('ASSINATURA_SELO_SEGREDO ausente ou com menos de %d caracteres: o envio de documentos fica recusado. Siga docs/runbooks/assinatura-selo-segredo-em-producao.md.', self::TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA)];
        }
        if (self::igualAoModelo($segredoDoSelo, self::valoresDoModelo($modelo)['ASSINATURA_SELO_SEGREDO'] ?? '')) {
            return ['ASSINATURA_SELO_SEGREDO é o mesmo do .env.prod.example (público no repositório). Gere outro.'];
        }
        if (hash_equals($segredoDaAssinatura, $segredoDoSelo) || hash_equals($appSecret, $segredoDoSelo)) {
            return ['ASSINATURA_SELO_SEGREDO repete o ASSINATURA_SEGREDO ou o APP_SECRET: precisa ser próprio. Gere outro.'];
        }

        return [];
    }

    /**
     * O token do validador de PDF da Assinatura (etapa 6): vai no cabeçalho `Authorization: Bearer` do php e do worker
     * e fica no ambiente do contêiner `validador_pdf`. Vazio é um estado válido (E6-4: o validador recusa toda chamada,
     * e os níveis gov.br e ICP-Brasil e o selo do PDF final ficam desligados): não é problema, é aviso
     * (`avisosDoValidador()`). Preenchido, precisa de ao menos 32 caracteres, só os do token Bearer (RFC 6750: letras,
     * números e `-._~+/`, com `=` só no fim) e nada antes nem depois, porque o cabeçalho não leva espaço nem quebra de
     * linha. Nunca igual ao do modelo nem a nenhum dos outros segredos que este comando confere (`APP_SECRET`,
     * `SYNC_CRYPTO_KEY`, `CONTRIBUA_CRYPTO_KEY`, `ASSINATURA_SEGREDO`, `ASSINATURA_SELFIE_CHAVE`,
     * `ASSINATURA_SELO_SEGREDO`): o contêiner do validador não recebe os outros segredos do BlueJus.
     *
     * @param array<string, string> $outrosSegredos NOME => valor dos outros segredos, só para comparar (nunca é devolvido)
     * @param string                $modelo         conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo ou o token está vazio
     */
    public function conferirValidador(
        #[\SensitiveParameter] string $tokenDoValidador,
        #[\SensitiveParameter] array $outrosSegredos,
        string $modelo,
    ): array {
        return self::problemasDoTokenDeServico('ASSINATURA_VALIDADOR_TOKEN', $tokenDoValidador, $outrosSegredos, $modelo);
    }

    /**
     * O que não recusa os segredos, mas o operador precisa saber: o token do validador vazio (E6-4) deixa os níveis
     * gov.br e ICP-Brasil e o selo do PDF final desligados. Não muda o código de saída do comando.
     *
     * @return list<string> os avisos, sem valores; vazio quando não há o que avisar
     */
    public function avisosDoValidador(#[\SensitiveParameter] string $tokenDoValidador): array
    {
        if (trim($tokenDoValidador) !== '') {
            return [];
        }

        return ['ASSINATURA_VALIDADOR_TOKEN não está definido: o validador de PDF recusa toda chamada, e os níveis gov.br e ICP-Brasil e o selo do PDF final ficam desligados. Para ligar, siga docs/runbooks/assinatura-validador-em-producao.md.'];
    }

    /**
     * O token do serviço facial do Ponto (M19.1), com as mesmas regras do token do validador de PDF: vai no cabeçalho
     * `Authorization: Bearer` do php e do worker e fica no ambiente do contêiner `facial`, que não recebe nenhum outro
     * segredo do BlueJus. Vazio é um estado válido (a facial fica desligada e a batida segue pelo sistema): não é
     * problema, é aviso (`avisosDoFacial()`).
     *
     * @param array<string, string> $outrosSegredos NOME => valor dos outros segredos, só para comparar (nunca é devolvido)
     * @param string                $modelo         conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo ou o token está vazio
     */
    public function conferirFacial(
        #[\SensitiveParameter] string $tokenDoFacial,
        #[\SensitiveParameter] array $outrosSegredos,
        string $modelo,
    ): array {
        return self::problemasDoTokenDeServico('PONTO_FACIAL_TOKEN', $tokenDoFacial, $outrosSegredos, $modelo);
    }

    /**
     * O token do serviço facial vazio deixa o reconhecimento facial do Ponto desligado. Não muda o código de saída.
     *
     * @return list<string> os avisos, sem valores; vazio quando não há o que avisar
     */
    public function avisosDoFacial(#[\SensitiveParameter] string $tokenDoFacial): array
    {
        if (trim($tokenDoFacial) !== '') {
            return [];
        }

        return ['PONTO_FACIAL_TOKEN não está definido: o reconhecimento facial do Ponto fica desligado, e a batida segue pelo sistema. Para ligar, siga docs/runbooks/facial-ponto-em-producao.md.'];
    }

    /**
     * A chave que cifra o template facial do Ponto (M19.1), com a regra de quem a usa (`CofreDoTemplateFacial`): 64
     * hexadecimais e nada antes nem depois. Vazia é um estado válido (a facial fica indisponível e a batida segue pelo
     * sistema): não é problema, é aviso (`avisosDaChaveDoFacial()`). Nunca igual à do modelo nem a nenhum dos outros
     * segredos (o `PONTO_FACIAL_TOKEN` e a `ASSINATURA_SELFIE_CHAVE` saem do mesmo `openssl rand -hex 32`); a comparação
     * ignora maiúsculas, porque o hexadecimal vale o mesmo nos dois jeitos.
     *
     * @param array<string, string> $outrosSegredos NOME => valor dos outros segredos, só para comparar (nunca é devolvido)
     * @param string                $modelo         conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo ou a chave está vazia
     */
    public function conferirChaveDoFacial(
        #[\SensitiveParameter] string $chave,
        #[\SensitiveParameter] array $outrosSegredos,
        string $modelo,
    ): array {
        if ($chave === '') {
            return [];
        }
        if (preg_match('/^[0-9a-fA-F]{64}\z/', $chave) !== 1) {
            return ['PONTO_FACIAL_CHAVE fora do formato: precisa de 64 caracteres hexadecimais, sem espaço nem quebra de linha. Gere outra com: openssl rand -hex 32'];
        }
        if (self::igualAoModelo(strtolower($chave), strtolower(self::valoresDoModelo($modelo)['PONTO_FACIAL_CHAVE'] ?? ''))) {
            return ['PONTO_FACIAL_CHAVE é a mesma do .env.prod.example (pública no repositório). Gere outra.'];
        }
        foreach ($outrosSegredos as $outroNome => $outro) {
            if (hash_equals(strtolower($outro), strtolower($chave))) {
                return [sprintf('PONTO_FACIAL_CHAVE repete o valor de %s: precisa ser própria. Gere outra com: openssl rand -hex 32', $outroNome)];
            }
        }

        return [];
    }

    /**
     * A chave do template facial vazia deixa o cadastro facial do Ponto indisponível. Não muda o código de saída.
     *
     * @return list<string> os avisos, sem valores; vazio quando não há o que avisar
     */
    public function avisosDaChaveDoFacial(#[\SensitiveParameter] string $chave): array
    {
        if ($chave !== '') {
            return [];
        }

        return ['PONTO_FACIAL_CHAVE não está definida: o cadastro facial do Ponto fica indisponível, e a batida segue pelo sistema. Para ligar, siga docs/runbooks/facial-ponto-em-producao.md.'];
    }

    /**
     * A chave que cifra o token da Meta de cada escritório no WhatsApp (spec whatsapp-api-oficial-1812, §3.3), com a
     * regra de quem a usa (`CofreDoWhatsapp`): 64 hexadecimais e nada antes nem depois. Vazia é um estado válido
     * enquanto nenhum escritório conectou (o cofre recusa guardar e ler token): não é problema, é aviso
     * (`avisosDaChaveDoWhatsapp()`). Nunca igual à do modelo nem a nenhum dos outros segredos; a comparação ignora
     * maiúsculas, porque o hexadecimal vale o mesmo nos dois jeitos.
     *
     * @param array<string, string> $outrosSegredos NOME => valor dos outros segredos, só para comparar (nunca é devolvido)
     * @param string                $modelo         conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo ou a chave está vazia
     */
    public function conferirChaveDoWhatsapp(
        #[\SensitiveParameter] string $chave,
        #[\SensitiveParameter] array $outrosSegredos,
        string $modelo,
    ): array {
        if ($chave === '') {
            return [];
        }
        if (preg_match('/^[0-9a-fA-F]{64}\z/', $chave) !== 1) {
            return ['WHATSAPP_CRYPTO_KEY fora do formato: precisa de 64 caracteres hexadecimais, sem espaço nem quebra de linha. Gere outra com: openssl rand -hex 32'];
        }
        if (self::igualAoModelo(strtolower($chave), strtolower(self::valoresDoModelo($modelo)['WHATSAPP_CRYPTO_KEY'] ?? ''))) {
            return ['WHATSAPP_CRYPTO_KEY é a mesma do .env.prod.example (pública no repositório). Gere outra.'];
        }
        foreach ($outrosSegredos as $outroNome => $outro) {
            if (hash_equals(strtolower($outro), strtolower($chave))) {
                return [sprintf('WHATSAPP_CRYPTO_KEY repete o valor de %s: precisa ser própria. Gere outra com: openssl rand -hex 32', $outroNome)];
            }
        }

        return [];
    }

    /**
     * A chave do WhatsApp vazia deixa a conexão do número com a Meta indisponível. Não muda o código de saída.
     *
     * @return list<string> os avisos, sem valores; vazio quando não há o que avisar
     */
    public function avisosDaChaveDoWhatsapp(#[\SensitiveParameter] string $chave): array
    {
        if ($chave !== '') {
            return [];
        }

        return ['WHATSAPP_CRYPTO_KEY não está definida: o WhatsApp não guarda nem lê o token da Meta, e nenhum escritório conecta o número. Para ligar, gere com: openssl rand -hex 32'];
    }

    /**
     * As regras do token Bearer de um serviço interno (validador de PDF, serviço facial): vazio não é problema; senão,
     * ao menos 32 caracteres, só os do token Bearer (RFC 6750) e nada antes nem depois, nunca igual ao do modelo nem a
     * nenhum dos outros segredos.
     *
     * @param array<string, string> $outrosSegredos
     *
     * @return list<string>
     */
    private static function problemasDoTokenDeServico(
        string $nome,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] array $outrosSegredos,
        string $modelo,
    ): array {
        if (trim($token) === '') {
            return [];
        }
        if (preg_match('#^[A-Za-z0-9\-._~+/]+=*\z#', $token) !== 1) {
            return [$nome . ' fora do formato: só letras, números e -._~+/ (com = só no fim), sem espaço nem quebra de linha. Gere outro com: openssl rand -hex 32'];
        }
        if (\strlen($token) < self::TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA) {
            return [sprintf('%s com menos de %d caracteres. Gere outro com: openssl rand -hex 32', $nome, self::TAMANHO_MINIMO_DO_SEGREDO_DA_ASSINATURA)];
        }
        if (self::igualAoModelo($token, self::valoresDoModelo($modelo)[$nome] ?? '')) {
            return [$nome . ' é o mesmo do .env.prod.example (público no repositório). Gere outro.'];
        }
        foreach ($outrosSegredos as $outroNome => $outro) {
            if (hash_equals($outro, $token)) {
                return [sprintf('%s repete o valor de %s: precisa ser próprio. Gere outro com: openssl rand -hex 32', $nome, $outroNome)];
            }
        }

        return [];
    }

    /** As variáveis do WhatsApp pela API oficial da Meta (spec whatsapp-api-oficial-1812, §3.3), na ordem do aviso. */
    public const VARIAVEIS_DO_WHATSAPP = ['WHATSAPP_CRYPTO_KEY', 'META_APP_ID', 'META_APP_SECRET', 'META_CONFIG_ID', 'WHATSAPP_VERIFY_TOKEN'];

    /** As quatro do cadastro na Meta. A WHATSAPP_CRYPTO_KEY tem conferência e aviso próprios ({@see conferirChaveDoWhatsapp()}). */
    public const VARIAVEIS_DA_META = ['META_APP_ID', 'META_APP_SECRET', 'META_CONFIG_ID', 'WHATSAPP_VERIFY_TOKEN'];

    /**
     * Os segredos do cadastro na Meta (spec whatsapp-api-oficial-1812, §3.3), com as regras de quem os usa. Vazio é um
     * estado válido (o cadastro fica desligado neste servidor): não é problema, é aviso (`avisosDoWhatsapp()`). A
     * `WHATSAPP_CRYPTO_KEY` é conferida por {@see conferirChaveDoWhatsapp()}; aqui ela só entra na comparação. Preenchidos:
     *  - `META_APP_ID` e `META_CONFIG_ID`: só dígitos, como a Meta os cria, e nunca o exemplo do modelo;
     *  - `META_APP_SECRET`: 32 hexadecimais (o formato do App Secret da Meta), próprio;
     *  - `WHATSAPP_VERIFY_TOKEN`: as regras do token de serviço (32 caracteres ou mais, sem espaço), próprio.
     * "Próprio": diferente do modelo e de cada um dos outros segredos; a comparação das chaves hexadecimais ignora
     * maiúsculas.
     *
     * @param array<string, string> $valores        NOME => valor das cinco variáveis ({@see VARIAVEIS_DO_WHATSAPP})
     * @param array<string, string> $outrosSegredos NOME => valor dos outros segredos, só para comparar (nunca é devolvido)
     * @param string                $modelo         conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string> os problemas achados, sem os valores; vazio quando está tudo certo ou desligado
     */
    public function conferirWhatsapp(#[\SensitiveParameter] array $valores, #[\SensitiveParameter] array $outrosSegredos, string $modelo): array
    {
        $doModelo = self::valoresDoModelo($modelo);
        $chave = trim($valores['WHATSAPP_CRYPTO_KEY'] ?? '');
        $segredo = trim($valores['META_APP_SECRET'] ?? '');
        $outros = $outrosSegredos + ['WHATSAPP_CRYPTO_KEY' => $chave, 'META_APP_SECRET' => $segredo];

        return [
            ...self::problemaDaChaveHexadecimal('META_APP_SECRET', $segredo, 32, $doModelo, $outros),
            ...self::problemasDosIdsDaMeta($valores, $doModelo),
            ...self::problemasDoTokenDeServico('WHATSAPP_VERIFY_TOKEN', $valores['WHATSAPP_VERIFY_TOKEN'] ?? '', $outros, $modelo),
        ];
    }

    /**
     * Sem as quatro variáveis da Meta o cadastro fica desligado neste servidor; com só algumas, ele quebra no meio. A
     * falta da `WHATSAPP_CRYPTO_KEY` tem aviso próprio ({@see avisosDaChaveDoWhatsapp()}). Não muda o código de saída.
     *
     * @param array<string, string> $valores NOME => valor das cinco variáveis
     *
     * @return list<string> os avisos, sem valores; vazio quando as quatro estão preenchidas
     */
    public function avisosDoWhatsapp(#[\SensitiveParameter] array $valores): array
    {
        $faltando = array_values(array_filter(self::VARIAVEIS_DA_META, static fn (string $nome): bool => trim($valores[$nome] ?? '') === ''));
        if ($faltando === []) {
            return [];
        }
        if (\count($faltando) === \count(self::VARIAVEIS_DA_META)) {
            return ['META_APP_ID, META_APP_SECRET, META_CONFIG_ID e WHATSAPP_VERIFY_TOKEN não estão definidas: o cadastro do WhatsApp pela API oficial da Meta fica desligado neste servidor.'];
        }

        return [sprintf('WhatsApp configurado pela metade: falta %s. O cadastro na Meta não termina sem as quatro variáveis.', implode(', ', $faltando))];
    }

    /**
     * Uma chave hexadecimal de tamanho fixo, vazia é aceita (desligado).
     *
     * @param array<string, string> $doModelo
     * @param array<string, string> $outros
     *
     * @return list<string>
     */
    private static function problemaDaChaveHexadecimal(string $nome, #[\SensitiveParameter] string $valor, int $tamanho, array $doModelo, #[\SensitiveParameter] array $outros): array
    {
        if ($valor === '') {
            return [];
        }
        if (preg_match('/^[0-9a-fA-F]{' . $tamanho . '}\z/', $valor) !== 1) {
            return [sprintf('%s fora do formato: precisa de %d caracteres hexadecimais, sem espaço nem quebra de linha.', $nome, $tamanho)];
        }
        if (self::igualAoModelo(strtolower($valor), strtolower($doModelo[$nome] ?? ''))) {
            return [$nome . ' é a mesma do .env.prod.example (pública no repositório). Gere ou copie a verdadeira.'];
        }
        foreach ($outros as $outroNome => $outro) {
            if ($outroNome !== $nome && $outro !== '' && hash_equals(strtolower($outro), strtolower($valor))) {
                return [sprintf('%s repete o valor de %s: precisa ser própria.', $nome, $outroNome)];
            }
        }

        return [];
    }

    /**
     * @param array<string, string> $valores
     * @param array<string, string> $doModelo
     *
     * @return list<string>
     */
    private static function problemasDosIdsDaMeta(array $valores, array $doModelo): array
    {
        $problemas = [];
        foreach (['META_APP_ID', 'META_CONFIG_ID'] as $nome) {
            $valor = trim($valores[$nome] ?? '');
            if ($valor === '') {
                continue;
            }
            if (preg_match('/^\d{1,32}\z/', $valor) !== 1) {
                $problemas[] = sprintf('%s fora do formato: só dígitos, como aparece no painel de apps da Meta.', $nome);
            } elseif (self::igualAoModelo($valor, $doModelo[$nome] ?? '')) {
                $problemas[] = sprintf('%s é o valor de exemplo do .env.prod.example. Preencha com o valor real.', $nome);
            }
        }

        return $problemas;
    }

    /** Tamanho mínimo do segredo do HMAC do Ponto e do APP_SECRET do Voto (vazio desliga o recurso e não é problema). */
    public const TAMANHO_MINIMO_DO_SEGREDO_DO_AMBIENTE = 32;

    /**
     * Senha do banco, chave da Datajud, DSN do e-mail e segredos do Ponto e do Voto: recusa o valor que ainda é o
     * placeholder do modelo (.env.prod.example, público) e, nos dois segredos, o curto demais. Valor vazio é ignorado
     * (o recurso está desligado ou a variável não chega a este contêiner). Nunca devolve o valor conferido.
     *
     * @param array<string, string> $valores NOME => valor (POSTGRES_PASSWORD, DATABASE_URL, VOTO_DATABASE_URL, DATAJUD_API_KEY, MAILER_DSN, PONTO_HMAC_SECRET, VOTO_APP_SECRET)
     * @param string                $modelo  conteúdo do .env.prod.example, só para comparar (nunca é devolvido)
     *
     * @return list<string>
     */
    public function conferirAmbiente(#[\SensitiveParameter] array $valores, string $modelo): array
    {
        $doModelo = self::valoresDoModelo($modelo);

        return [
            ...self::problemasDasSenhasDoBanco($valores, $doModelo),
            ...self::problemasDosValoresDeExemplo($valores, $doModelo),
            ...self::problemasDosSegredosDoAmbiente($valores, $doModelo),
        ];
    }

    /**
     * @param array<string, string> $valores
     * @param array<string, string> $doModelo
     *
     * @return list<string>
     */
    private static function problemasDasSenhasDoBanco(#[\SensitiveParameter] array $valores, array $doModelo): array
    {
        $senhasDoModelo = array_filter([
            $doModelo['POSTGRES_PASSWORD'] ?? '',
            self::senhaDaUrl($doModelo['DATABASE_URL'] ?? ''),
            self::senhaDaUrl($doModelo['VOTO_DATABASE_URL'] ?? ''),
        ], static fn (string $v): bool => $v !== '');
        $senhasDoAmbiente = [
            'POSTGRES_PASSWORD' => $valores['POSTGRES_PASSWORD'] ?? '',
            'DATABASE_URL' => self::senhaDaUrl($valores['DATABASE_URL'] ?? ''),
            'VOTO_DATABASE_URL' => self::senhaDaUrl($valores['VOTO_DATABASE_URL'] ?? ''),
        ];

        $problemas = [];
        foreach ($senhasDoAmbiente as $nome => $senha) {
            foreach ($senha === '' ? [] : $senhasDoModelo as $doModeloSenha) {
                if (hash_equals($doModeloSenha, $senha)) {
                    $problemas[] = sprintf('A senha do banco em %s é a do .env.prod.example (pública no repositório). Gere outra.', $nome);
                    break;
                }
            }
        }

        return $problemas;
    }

    /**
     * @param array<string, string> $valores
     * @param array<string, string> $doModelo
     *
     * @return list<string>
     */
    private static function problemasDosValoresDeExemplo(#[\SensitiveParameter] array $valores, array $doModelo): array
    {
        $problemas = [];
        foreach (['DATAJUD_API_KEY', 'MAILER_DSN'] as $nome) {
            $valor = $valores[$nome] ?? '';
            if ($valor !== '' && self::igualAoModelo($valor, $doModelo[$nome] ?? '')) {
                $problemas[] = sprintf('%s é o valor de exemplo do .env.prod.example. Preencha com o valor real.', $nome);
            }
        }

        return $problemas;
    }

    /**
     * @param array<string, string> $valores
     * @param array<string, string> $doModelo
     *
     * @return list<string>
     */
    private static function problemasDosSegredosDoAmbiente(#[\SensitiveParameter] array $valores, array $doModelo): array
    {
        $problemas = [];
        foreach (['PONTO_HMAC_SECRET', 'VOTO_APP_SECRET'] as $nome) {
            $valor = trim($valores[$nome] ?? '');
            if ($valor === '') {
                continue;
            }
            if (\strlen($valor) < self::TAMANHO_MINIMO_DO_SEGREDO_DO_AMBIENTE) {
                $problemas[] = sprintf('%s com menos de %d caracteres. Gere outro com: openssl rand -hex 32', $nome, self::TAMANHO_MINIMO_DO_SEGREDO_DO_AMBIENTE);
            } elseif (self::igualAoModelo($valor, $doModelo[$nome] ?? '')) {
                $problemas[] = sprintf('%s é o mesmo do .env.prod.example (público no repositório). Gere outro.', $nome);
            }
        }

        return $problemas;
    }

    /** A senha dentro de uma URL de banco (decodificada); vazio se não houver. */
    private static function senhaDaUrl(#[\SensitiveParameter] string $url): string
    {
        if ($url === '') {
            return '';
        }
        $partes = parse_url($url);

        return \is_array($partes) && isset($partes['pass']) ? rawurldecode($partes['pass']) : '';
    }

    private static function problemaDaChaveDeCifra(string $nome, string $chave, string $doModelo): ?string
    {
        // Mesma decodificação do CifradorDeSegredo e do CofreDeCertificado: base64 estrito de 32 bytes.
        $bytes = base64_decode($chave, true);
        if ($bytes === false || strlen($bytes) !== \SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return sprintf('%s não decodifica para %d bytes (base64). Gere outra com: php -r \'echo base64_encode(random_bytes(32));\'', $nome, \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        }

        if (self::igualAoModelo($chave, $doModelo)) {
            return sprintf('%s é a mesma do .env.prod.example (pública no repositório). Gere outra.', $nome);
        }

        return null;
    }

    private static function igualAoModelo(string $valor, string $doModelo): bool
    {
        return $doModelo !== '' && hash_equals($doModelo, $valor);
    }

    /** @return array<string, string> NOME => valor, sem aspas em volta */
    private static function valoresDoModelo(string $modelo): array
    {
        $valores = [];
        foreach (preg_split('/\R/', $modelo) ?: [] as $linha) {
            if (preg_match('/^\s*(?:export\s+)?([A-Z0-9_]+)\s*=(.*)$/', $linha, $m) !== 1) {
                continue;
            }
            $valor = trim($m[2]);
            if (strlen($valor) >= 2 && ($valor[0] === '"' || $valor[0] === "'") && $valor[-1] === $valor[0]) {
                $valor = substr($valor, 1, -1);
            }
            $valores[$m[1]] ??= $valor;
        }

        return $valores;
    }
}
