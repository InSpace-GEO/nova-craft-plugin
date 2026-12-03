# Install and update NOVA for Craft

Use Composer in the CMS project. Legacy support starts with NOVA 1.0.2 for Craft 3.9.15–3.9.x and 4.18.9–4.18.x. Craft 5 support starts at 5.3. The build environment needs PHP 8.2.36 or later within 8.x, and the cURL and Sodium extensions. The delivery worker also needs access to the PHP CLI and persistent private storage.

```sh
composer config repositories.nova vcs https://github.com/InSpace-GEO/nova-craft-plugin
composer require "inspace/nova-craft-plugin:^1.0.2"
```

Commit the project manifest and lockfile, then deploy using `composer install`. Activate the plugin with `php craft plugin/install nova` in the project-config authoring environment and deploy the resulting project config. On subsequent deployments, run `php craft up --interactive=0`.

For future 1.x updates, run `composer update inspace/nova-craft-plugin` in the build environment. Review the lockfile changes, test a draft with the saved layout, and deploy through the same process. Preserve the CMS's NOVA private storage and encryption configuration across deployments.

## Install the release ZIP

Download `nova-craft-plugin-1.0.2.zip` and its adjacent `.sha256` file from the release. From the download directory, verify the file with `sha256sum -c nova-craft-plugin-1.0.2.zip.sha256`. Extract the archive into `packages/nova-craft-plugin` in your Craft project, with `composer.json` directly inside that directory. From the project root run:

```sh
composer config --json repositories.nova '{"type":"path","url":"packages/nova-craft-plugin","options":{"symlink":false,"versions":{"inspace/nova-craft-plugin":"1.0.2"}}}'
composer require "inspace/nova-craft-plugin:^1.0.2"
php craft plugin/install nova
```

Keep the extracted package available to subsequent builds. To receive tagged updates, replace the path repository with the VCS repository in the first command above and run the package-specific Composer update.
