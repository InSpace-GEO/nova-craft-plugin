# NOVA for Craft CMS

This plugin connects Craft CMS to the NOVA posting-service for automated publishing of channel entries. Deliveries create unpublished drafts by default.

## Installation

Requires Craft 5.3 or later within 5.x and PHP 8.3 or later within 8.x. Install with Composer through your usual deployment process. The installation guide also covers using a release ZIP.

[Installation and updates](INSTALL.md) · [GitHub releases](https://github.com/InSpace-GEO/nova-craft-plugin/releases)

## Connect your site

1. Open **NOVA connection** in the CMS admin. Enter the posting-service URL, website UUID, access token and signing secret. Choose a posting user with access to the destination.
2. Register the ready notification URL with the posting-service. A signed notification prompts the plugin to fetch waiting deliveries.
3. Open **Layout setup**. Select a Craft site, channel and entry type. Map supported CKEditor content, Matrix fields, links and SEO metadata to the design of an existing entry. Click a field in the preview or select it from the field list. Assign a purpose, keep the example content or omit an optional field on creation.
4. Save and sync the layout. Send a draft delivery, review the result in Craft CMS and check the delivery log under **NOVA connection**. Enable publication when the site is ready.

[Field mapping and delivery reference](docs/usage.md) · [Local development site](docs/usage.md#local-development-site) · [Contributor guide](AGENTS.md)
