# NOVA Craft CMS plugin

Open NOVA in the control panel. Select a service entry and a plain-text field, enter proposed copy and create a native preview draft.

## Guided layout editor

The editor follows the WordPress plugin’s static-layout workflow. Choose the NOVA content type and native destination, choose an example, then configure its content rules. Select a field from the list or click a uniquely identified field on the page. Original and Proposed compare test copy in the preview.

Save a field purpose and optional instructions on this site. Each changed rule creates a revision for the selected content type and native example. “Unmapped” removes the selected field’s rule. Saving a rule, creating a review draft, and publishing through the CMS are separate operations. Local rules are available when reopening the same design. Synchronizing revisions to posting-service is pending.

Run `docker compose exec -T web php /extension/tests/layout-rules.php` to verify revision, field, content type and locale isolation.

## Local development site

Docker Compose binds the site to loopback port 18751. The source tree is mounted read-only inside the web container. CMS files and content persist in Docker volumes. The admin is at http://localhost:18751/admin/nova.

On a fresh checkout and empty volumes, run these PowerShell commands. The account is editor. The generated local password is stored in the ignored .local directory.

```powershell
docker compose up -d
docker compose exec -T web composer create-project --no-interaction craftcms/craft . ^5
New-Item -ItemType Directory -Force .local | Out-Null
$env:NOVA_LOCAL_PASSWORD = [Guid]::NewGuid().ToString('N') + 'Az7!'
Set-Content .local/editor-password.txt $env:NOVA_LOCAL_PASSWORD
docker compose exec -T -e NOVA_LOCAL_PASSWORD web sh /extension/dev/install.sh
Remove-Item Env:NOVA_LOCAL_PASSWORD
```

Use `docker compose stop` and `docker compose start` for an existing installation. The installer provisions a fresh example site.

## Delivery compatibility

This development version supports manual native review and a same-origin preview. Example templates use a data-nova-field attribute to identify a field in the main page region. Ambiguous or absent markers use the field list. Automatic delivery execution, pinned mapping synchronization, multilingual writes, rich or repeated content, media imports and durable receipt recovery still need implementation and integration tests. The exception scenarios in [WordPress parity](docs/wordpress-parity.md) are acceptance criteria.

The read-only command `php bin/inspect-deliveries.php` inspects the first page of discovery results using NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN. It checks the site's identity, discovery identity, strong ETag and attempt header for each fetched snapshot. It outputs delivery identifiers and the cursor. Run `docker compose exec -T web sh /extension/tests/inspect-deliveries.sh` for the local fixture and rejected credential checks.

Run `php tests/publication-policy.php` for the publication-status regression cases. An optional first argument accepts the pinned WordPress publication-policy PHP file for a differential check.
