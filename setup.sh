#!/bin/bash
# Setup script: installs WordPress, activates theme/plugin, imports page content.
# Usage: docker compose up -d && bash setup.sh

set -e

WP="docker compose exec -T wordpress"

echo "⏳ Waiting for WordPress to be ready..."
until $WP curl -sf http://localhost:80 -o /dev/null 2>/dev/null; do
  sleep 2
done

echo "📦 Installing WP-CLI..."
$WP bash -c "curl -sO https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar && chmod +x wp-cli.phar && mv wp-cli.phar /usr/local/bin/wp"

echo "🔧 Installing WordPress..."
$WP wp core install \
  --url="http://localhost:8080" \
  --title="Blink Demo" \
  --admin_user=admin \
  --admin_password=admin \
  --admin_email=admin@test.com \
  --allow-root

echo "🎨 Activating theme and plugin..."
$WP wp theme activate blink-starter --allow-root
$WP wp plugin activate blink-connect --allow-root

echo "📝 Setting permalinks..."
$WP wp rewrite structure '/%postname%/' --allow-root
$WP wp rewrite flush --allow-root

echo "🗑️  Removing default pages..."
$WP wp post delete $($WP wp post list --post_type=page --format=ids --allow-root) --force --allow-root 2>/dev/null || true
$WP wp post delete $($WP wp post list --post_type=post --format=ids --allow-root) --force --allow-root 2>/dev/null || true

echo "📄 Importing pages..."
declare -A TITLES=(
  [home]="Home"
  [about]="About"
  [contact]="Contact"
  [demos]="AI Demos"
  [agent]="AI Agent"
  [live-chat]="Live Chat Demo"
  [whiteboard]="Collaborative Whiteboard"
  [survey]="Survey Demo"
  [articles]="Articles"
)

for page in home about contact demos agent live-chat whiteboard survey articles; do
  FILE="site-content/pages/${page}.html"
  if [ ! -f "$FILE" ]; then
    echo "  ⚠️  Skipping $page (no file)"
    continue
  fi

  TITLE="${TITLES[$page]}"
  docker cp "$FILE" "$(docker compose ps -q wordpress):/tmp/${page}.html"
  PAGE_ID=$($WP wp post create \
    --post_type=page \
    --post_title="$TITLE" \
    --post_name="$page" \
    --post_status=publish \
    --porcelain \
    --allow-root)

  $WP wp post update "$PAGE_ID" \
    --post_content="$($WP cat /tmp/${page}.html)" \
    --allow-root

  echo "  ✅ $TITLE (/$page/)"
done

echo "🏠 Setting homepage..."
HOME_ID=$($WP wp post list --post_type=page --name=home --field=ID --allow-root)
$WP wp option update show_on_front page --allow-root
$WP wp option update page_on_front "$HOME_ID" --allow-root

echo ""
echo "✅ Done! Visit http://localhost:8080"
echo "   Admin: http://localhost:8080/wp-admin (admin / admin)"
