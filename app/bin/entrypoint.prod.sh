#!/bin/sh
set -e

echo "🚀 Iniciando container Symfony..."

cd /var/www/app

echo "📁 Garantindo estrutura de diretórios..."
mkdir -p var/cache var/log public/uploads

echo "🔐 Ajustando permissões..."
chmod -R 775 var
chown -R www-data:www-data var
# uploads é volume grande e persistido (arquivos já são www-data, criados pelo app): garante só o
# dir-raiz gravável, SEM -R. O chown/chmod recursivo sobre ~11k+ arquivos a cada boot era um dos
# motivos da lentidão do deploy — e é redundante (nada cria upload com outro dono).
chmod 775 public/uploads
chown www-data:www-data public/uploads

# 1G é medido, não chutado: em 16/12/2026 o warmup com cache já existente passou de 512 MB (pico de 513) e derrubou a
# partida da v3.41.0 duas vezes. O CI prova com 768M (qualidade.yml, "Partida de produção cabe na memória"), então o
# crescimento aparece no PR, antes de chegar aqui.
echo "🧹 Limpando cache..."
php -d memory_limit=1G bin/console cache:clear --env=prod --no-debug || true

echo "🔥 Recriando cache..."
php -d memory_limit=1G bin/console cache:warmup --env=prod --no-debug

echo "📦 Copiando assets estáticos (SEM uploads)..."
# Copia só os assets buildados (build/bundles/css/js/index.php), NUNCA public/uploads: os uploads
# moram no volume uploads_prod, que só o php, o worker e o scheduler montam (o nginx não, desde a
# auditoria 3.13), e o bloqueio /uploads/ do C5.1 roteia tudo ao PHP. Copiar uploads p/ o static
# seria expor arquivo ao nginx, além de trabalho inútil (centenas de MB a cada deploy).
find public -mindepth 1 -maxdepth 1 ! -name uploads -exec cp -rf {} /var/www/static/ \;

echo "🗄️ Rodando migrations..."
php -d memory_limit=1G bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration || true

echo "✅ Symfony pronto! Iniciando PHP-FPM..."

exec "$@"