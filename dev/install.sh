#!/bin/sh
set -eu
cd /app
composer config repositories.nova path /extension
composer require --no-interaction inspace/nova-craft-plugin:@dev craftcms/ckeditor:^4
php craft setup/security-key --interactive=0
php craft setup/db-creds --driver=pgsql --server=db --port=5432 --database=craft --user=craft --password=local-preview-only --interactive=0
php craft install --email=editor@example.test --username=editor --password="$NOVA_LOCAL_PASSWORD" --site-name="NOVA Craft preview" --site-url=http://localhost:18751 --interactive=0
php craft plugin/install nova --interactive=0
php craft plugin/install ckeditor --interactive=0
mkdir -p templates
cp /extension/dev/home.twig templates/index.twig
cp /extension/dev/service.twig templates/service-example.twig
mkdir -p templates/nova-demo
cp /extension/dev/nova-demo/*.twig templates/nova-demo/
php /extension/dev/example.php
php craft sections/create --type=single --handle=novaExample --name="Service example" --entry-types=novaService --uri-format=service-example --template=service-example --interactive=0
mkdir -p web/nova-demo-assets
chown application:application web/nova-demo-assets
chown -R application:application storage web/cpresources config .env
su -s /bin/sh application -c 'php /extension/dev/demo-entries.php'
