# NOVA for Craft CMS

This plugin connects Craft CMS to the NOVA posting-service for automated publishing of channel entries.

Use an existing channel entry as the design for new content. Map supported text, links, SEO metadata and formatted article fields, including Redactor on Craft 3 and 4. On those versions, new entries can retain independent copies of the example’s Matrix blocks. Mapping individual Matrix block fields is available on Craft 5. New entries arrive as unpublished Craft drafts by default.

## Installation

Requires PHP 8.2.36 or later within 8.x and one of these Craft versions: 3.9.15 or later within 3.9.x, 4.18.9 or later within 4.18.x, or 5.3 or later within 5.x. Install with Composer through your usual deployment process. The installation guide also covers using a release ZIP.

[Installation and updates](INSTALL.md) · [GitHub releases](https://github.com/InSpace-GEO/nova-craft-plugin/releases)

## Getting started

After installation, open **NOVA** in your **Craft control panel** to connect the site to the NOVA posting-service. Choose an example, map the fields you want NOVA to fill, then save and sync the layout. Review the first delivery in Craft CMS before enabling automatic publication.

[Field mapping and delivery reference](docs/usage.md) · [Local development site](docs/usage.md#local-development-site) · [Contributor guide](AGENTS.md)
