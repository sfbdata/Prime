// @ts-check
// Simulações com agentes (só no dev, http://localhost:8080). Fora do `npm test`: gravam dado de verdade no banco do
// dev. Rodar: `npm run simular:voto`. Prints e relatório vão para a pasta de SIMULACAO_SAIDA (padrão: test-results).
const { defineConfig, devices } = require('@playwright/test');
// Carrega o e2e/.env (o config comum faz isso ao ser lido).
require('./playwright.config.js');

module.exports = defineConfig({
    testDir: '.',
    timeout: 15 * 60 * 1000,
    retries: 0,
    workers: 1,
    reporter: 'list',
    use: {
        baseURL: 'http://localhost:8080',
        headless: true,
        locale: 'pt-BR',
        reducedMotion: 'reduce',
        actionTimeout: 20000,
        navigationTimeout: 30000,
    },
    projects: [
        { name: 'setup', testMatch: 'tests/auth.setup.js' },
        {
            name: 'simulacao',
            testMatch: 'simulacoes/**/*.spec.js',
            use: { ...devices['Desktop Chrome'], storageState: 'storage/auth.json' },
            dependencies: ['setup'],
        },
    ],
});
