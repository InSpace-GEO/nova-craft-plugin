# NOVA Craft CMS plugin

Open NOVA field mapping in the CMS admin to configure a layout using an existing example page.

See [installation and updates](INSTALL.md) for the stable Composer package.

## NOVA connection and delivery logs

Each posting-service origin and website UUID has its own saved layouts. Switching back restores that connection’s revisions. Rotating a token keeps the same layouts. On upgrade, existing layouts belong to the currently configured connection. Layouts created before a site first connects follow that first connection.

If posting-service rejects delivery discovery with HTTP 401 or 403, **NOVA connection** shows the rejection. Check the website token and its delivery-read permission, then choose **Save connection** to recheck access and resume a waiting notification from its saved cursor.

To publish new entries in a single-site channel, select **Allow deliveries to publish new entries** under **Webhook publication mode**. The posting user needs permission to publish in that section. Explicit publish deliveries produce a live entry and a final URL receipt. Connections default to draft-only, and demo URLs still create unpublished drafts.

Select **Allow deliveries to publish and update NOVA entries** for a site where NOVA manages subsequent versions. A newer delivery from the same source can update the title, Plain Text fields and Link URLs, or publish an entry originally created as a draft. Link settings, omitted fields and other editorial content retain their current values. A draft-intent update to a live entry preserves its public status. Entries created before the plugin recorded source ownership require review.

Open **NOVA connection** in the mapping editor to save the service origin, website UUID, access token and notification signing secret. Administrators can refresh released deliveries from posting-service. Run the existing `bin/inspect-deliveries.php` command from the CMS root with the service environment variables unset to use the saved connection and record verified snapshots or failed inspections in the local delivery log. Explicit environment credentials keep their previous standalone behavior.

With saved credentials, run the delivery inspector with `--plan` to resolve each configured snapshot against its exact synchronized revision. It reports native destination field names and creation omissions. Missing optional values preserve existing content.

## Guided layout editor

Craft can use the same field twice with different handles and labels. Each instance appears separately in the field picker. Sync records the layout instance for each mapped or omitted custom field. If that handle later points to a different instance, the delivery asks for a layout review. Revisions synchronized before instance tracking keep their original behavior. The local **Inmeetadvies → Twee ramen inmeten** example has two headings backed by the same Plain Text field.

Sync captures Plain Text, Link, Email, Number and Lightswitch values in private revision storage. A saved design retains the selected elements and their order in Entries and Categories fields. New pages inherit those relationships by default. In Content rules, click a related article or category link, or select its field in the destination list, to omit optional relationships on new pages. A later text update preserves any relationships added by an editor. It also captures Matrix blocks composed of supported fields, including block order, editable titles, slugs and enabled state. New entries get their own blocks. A later delivery that updates the parent keeps editorial changes to those blocks. Try **Materiaalnotities → Geolied eiken in dagelijks gebruik** on the local site.

Craft CKEditor fields can retain their formatted content in the synchronized design. Select **Projectdetails** in **Atelierprojecten** to keep it or omit it from new entries. Click **Materialen en licht** in the preview to map just its heading. Plain-text elements inside the formatted field, including link labels and emphasized words, can be mapped or omitted individually. Click **Bekijk de leeshoek** to map its URL, then click again to map its label. Omitting the URL keeps the link text on new entries. In **Een screen in de tuinkamer**, click the illustration to map its alt text or leave the description empty on new entries. Click again to select the image URL. Omitting that URL removes the image from a new entry and retains its caption. Images with alternate sources, including picture and srcset markup, offer alt-text mapping. The caption is a separate destination. Later deliveries update previously mapped text when its tag and value still identify one element. If the field contains an embedded Craft entry, the plugin uses Craft’s native duplication of the live example to preserve ownership. Later edits or deletion of the example leave a captured revision usable. Sync again to capture edits. For unsupported fields and Matrix entries with scheduling or shared ownership, Craft duplicates the live example. The editor flags this dependency after sync. Revisions saved before example capture also use the live entry.

For a single-image Assets field that draws from one volume without a folder restriction, click the image and choose **Image URL (existing volume image)**. A delivery can select an existing image by its exact asset URL when the posting user and field settings allow it. Other image URLs require review. Try **Inmeetadvies → Twee ramen inmeten → Meetbeeld**.

For a top-level Link field with custom text enabled, choose **Link text** to map the button wording. When both its destination and label match an anchor in the preview, click the link again to switch between them. Omitting the custom label on creation uses Craft’s default text for that link type.

In Content rules, select a visible Matrix block title or Plain Text field in the preview, including fields in nested blocks, or choose it from the destination list by its sequence of block numbers. Optional text can be omitted from new entries. Later deliveries find the block by its native identity. Removing or disabling that block requires review. A site with an older captured design can sync its example again to make Matrix mappings available for new entries.

New layouts share their field rules across examples of the same destination and NOVA content type. When you choose another example in step 2, saving asks you to confirm the change. Syncing that revision keeps the posting-service template ID. Deliveries for an earlier revision still refer to its original example. Layouts saved before this change keep their example-specific history.

The editor follows the WordPress plugin’s static-layout workflow. Choose the NOVA content type and native destination, choose an example, then configure its content rules. Select a field from the list or click a uniquely identified field on the page. The preview displays the existing page and outlines the selected field. Posting-service performs content adaptation.

Step 2 includes saved drafts and inactive entries that the editor can view and save. Selecting one opens a native Craft preview. An unpublished design can be synchronized when the plugin can capture its fields for subsequent deliveries.

Configure multiple fields before choosing **Save layout**. One save commits the field purposes, custom-purpose guidance and SEO selections together as a local revision. **Keep existing content** removes a field binding. **Omit this field from new pages** records a separate omission for an optional destination. Under **SEO metadata**, select the destination for NOVA's SEO title or meta description. New layouts preselect native plain-text SEO fields identified by their handle or display name, including SEO-titel and Metabeschrijving. Previously saved layouts retain their selections. After saving a scalar layout, choose **Sync as content type default** to register its V3 template with posting-service and select it for that content type. This action requires configuration privileges and a site token with template-write access. A conflicting default or remote edit requires review. The plugin retains a local field map for each confirmed remote revision. Sites using NOVA-managed content templates use a separate service contract.

Run `docker compose exec -T web php /extension/tests/layout-rules.php` to verify revision, field, content type and locale isolation.

In **Content rules → SEO metadata**, choose an unused custom field and select **SEO title** or **Meta description**, then choose **Add SEO mapping**. Save the layout to retain the selection and any field guidance.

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

To add a Dutch editorial example, run `docker compose exec -T -u application web php /extension/dev/dutch-editorial.php`. Choose the **Nederlands atelier** site and **Actueel · Blog** channel in NOVA. The section writes to this site only. [Sample article](http://localhost:18751/nl/actueel/blog/zonwering-inmeten) · [Dutch article listing](http://localhost:18751/nl/nova-demo/artikelen)

## Delivery compatibility

Craft deliveries require a channel that saves the entry on the mapped site alone. When posting-service identifies an entry as the original of a URL family, Craft checks the primary URL, service URL ID and language, then retains the native entry UID across retries and updates. A language-only delivery such as `nl` can use a mapped `nl-NL` site when the destination URL identifies that site. A regional delivery such as `fr-BE` can use a site configured as `fr` when it is the only configured site for French. Once delivered, that entry retains its regional identity on later updates. Overlapping site URLs are resolved by the public host and base path, with port and scheme considered as they are in Craft. Equally matching sites require review.

This development version supports layout mapping and a same-origin design preview. Click a visible heading or text block to select its field when one native text value matches one block in the main content. Explicit `data-nova-field` markers take precedence. Use the field list for duplicate values, repeated blocks or text transformed by the template. The editor synchronizes supported text mappings and retains each confirmed template revision. Remaining work includes multilingual writes, rich text, repeating fields and media imports. The exception scenarios in [WordPress parity](docs/wordpress-parity.md) are acceptance criteria.

The read-only command `php bin/inspect-deliveries.php` inspects the first page of discovery results using NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN. It checks the site's identity, discovery identity, strong ETag and attempt header for each fetched snapshot. It outputs delivery identifiers and the cursor. Run `docker compose exec -T web sh /extension/tests/inspect-deliveries.sh` for the local fixture and rejected credential checks.

For a Craft channel with a fixed URL prefix, **Sync for /zonadvies/** (or the prefix shown for your section) registers a layout for that path and NOVA content type. The existing content-type default continues to handle other paths. The editor derives the prefix from the channel’s site-specific URI format and verifies it against the selected entry. A conflicting assignment to the same prefix requires review. Channels with dynamic parent segments or a root-level slug retain the default option.

Run `php tests/publication-policy.php` for the publication-status regression cases. An optional first argument accepts the pinned WordPress publication-policy PHP file for a differential check.

From the installed Craft project root, run the plugin's `bin/inspect-deliveries.php --plan` with PHP to list mapped fields and omissions for the exact synchronized revision. With the saved site connection, `--create-draft` accepts a single delivery selected by `NOVA_CREATE_DRAFT_DELIVERY` and a native Craft user ID in `NOVA_POSTING_USER_ID`. Select the discovery page with `NOVA_DISCOVERY_CURSOR` when needed. This writes a new unpublished channel entry for an exact single-site URL and locale. It preserves unmapped example fields, supports title and plain-text fields, and rejects occupied URLs. Retrying returns the same draft. Run `docker compose exec -T --user application web php /extension/tests/native-draft.php` against the local preview fixtures to verify creation and recovery.

Use `--deliver-draft` with the same selected UUID and posting user to report intake and the verified native save to posting-service. The saved site token needs `deliveries:read` and `receipts:write`. If the acknowledgment is lost, rerun the command for that delivery. The plugin retains the event ID and payload for each stage and reports the URL as provisional. Test interrupted acknowledgments locally with `docker compose exec -T --user application web php /extension/tests/draft-receipts.php`.

For a channel configured to save entries only in their creation site, a localized delivery uses the same captured entry type and section on the Craft site that owns its URL. If the translation arrives first, **NOVA connection** shows it waiting for the original. Processing resumes automatically when the original is delivered. The plugin retains the link between the two independent Craft entries and checks it on later deliveries.

On multisite installations, choose the Craft site in the first layout step to load its examples, preview URLs and section routes. In channels where editors choose the sites for each entry, a captured example can be shared. Each delivery creates its own entry on the selected site. If an editor later shares that delivered entry across sites, a subsequent update requires review.

Use the ready notification URL from **NOVA connection** when registering the site in posting-service. Save the matching signing secret and a posting user with native editing permissions. The webhook starts discovery after acknowledging the signed notification. To resume after a process interruption or retry a temporary service failure without another webhook, run the plugin’s `bin/inspect-deliveries.php --listen-ready` under a process supervisor from the CMS root. The listener checks local state while idle. For a pending notification, it starts a worker when the earliest delivery or discovery retry is due. An authenticated notification wakes discovery using the saved service origin, token and cursor. **202 Accepted** confirms receipt of the notification. Delivery receipts report the subsequent native write.


If a mapped destination disappears from the example, open **Missing destination fields** in Content rules. Move its saved purpose and guidance to an available compatible field, or remove the rule. **Save layout** creates a revision. Sync that revision when the remaining destinations are ready.

In Content rules, page titles and recognized SEO fields offer purposes specific to those destinations. Older saved purposes remain available on their existing fields. Select **Require a supplied value for this field** to require an optional mapped destination in the synchronized template. Requirements from the native field definition are locked.
### Complete formatted articles

For a captured CKEditor field, choose **Complete formatted article** to let each delivery supply its own headings, paragraphs, emphasis, lists and links. The field and its individual elements are mutually exclusive mappings. A delivery containing unsupported markup fails validation. A subsequent delivery that would overwrite an editor’s change inside the mapped body requires review. Other fields keep their own mappings. Fields with embedded Craft entries depend on native duplication and do not offer this whole-article option.

