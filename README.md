# Embedded Artistry: Wordpress-GitHub Sync Plugin

**License:** GPLv2  
**License URI:** http://www.gnu.org/licenses/gpl-2.0.html  

## Description

This WordPress plugin allows you writing on GitHub (or Jekyll site). This was forked from [litefeel/writing-on-github](https://github.com/litefeel/writing-on-github) and contains modifications specific to the Embedded Artistry website.

### Plugin Purpose

This plugin provides the following services to our organization:

1. Posts of specified types are automatically exported to the associated GitHub repository upon creation
2. Edits to a post on the Wordpress front-end will be synchronized to GitHub
3. Changes made in the GitHub repository will be synchronized with the Wordpress front-end.

Specified types:

- post
- page
- courses
- lessons
- newsletters
- Field Atlas entries
- Glossary entries
- WooCommerce products and product variations
- Reusable blocks (synced patterns, `wp_block`)
- Testimonials (`spt_testimonial`, from ea-testimonials)
- Widgets (export only; see [Widgets](#widgets))

Caveats:

- Posts cannot be deleted on the front-end by removing files from the repository (but see [Deleting a post](#deleting-a-post) for the explicit, opt-in mechanism)

A new file with an appropriate metadata header (and no `ID`, or an `ID` that does not match an existing post) is imported as a new post. Because adding and removing files can affect the live front-end, take care when committing: a bad commit can publish or alter content unexpectedly.

## Deleting a post

Removing a file from the repository deliberately does **not** delete its WordPress post, so an accidental or bad commit cannot wipe production content. To delete a post, add a truthy `deleted` field to the file's frontmatter and let it sync:

```yaml
---
ID: 1234
post_title: Obsolete Article
deleted: true
---
```

On import the plugin resolves the target post -- by `ID`, then by the stored `_wghs_github_path`, then by the filename slug -- and removes it. The post is **trashed** (a reversible operation) by default. To permanently delete instead, hook the `wghs_force_delete` filter:

```php
add_filter( 'wghs_force_delete', '__return_true' );
```

If no matching post is found the marker is treated as a no-op, so re-running an import is safe. The file itself can remain in the repo as a tombstone, or be removed in the same commit.


## How the Plugin Works

The sync action is based on two web hooks:

1. A per-post sync fired in response to WordPress's `save_post` hook which pushes content to GitHub
2. A sync of all changed files triggered by GitHub's `push` web hook (outbound API call)

The plugin runs the import/export path as the configured user (set in the Wordpress front-end settings page for this plugin). This user must have the appropriate permissions to access the relevant content.

## GitHub API Errors and Rate Limits

All API calls go through `Wordpress_GitHub_Sync_Base_Client::call()` (`lib/client/base.php`), which retries transient failures:

| Failure | WP-CLI / cron | Interactive (e.g. saving in wp-admin) |
| --- | --- | --- |
| Network error, timeout, 5xx | Retry up to 3 times, backing off 1s, 2s, 4s | One retry after 1s |
| Rate limit (429, or 403 with `Retry-After`, an exhausted quota, or a rate-limit message) | Wait for `Retry-After`, else `x-ratelimit-reset`, else 60s doubling; give up if the wait exceeds 15 minutes | Fail at once with a "Retry after <time>" error |
| Other 4xx | No retry | No retry |

In WP-CLI and cron, writes (PUT/DELETE) are spaced at least 1 second apart, per GitHub's guidance for bulk clients. The request timeout is 20 seconds.

A retried write whose first attempt actually succeeded (the response was lost) fails with a 409/422 on the retry; re-running the export resolves it.

## Reusable Blocks

Reusable blocks (`wp_block`, shown as "synced patterns" in newer WordPress) are synced bidirectionally to:

```
reusable-blocks/<slug>.md
```

The body is the raw block markup, written and read verbatim: Markdown conversion is skipped in both directions so the `<!-- wp:... {json} -->` delimiters survive a round trip (see `wghs_is_raw_content_type()` and the `wghs_raw_content_post_types` filter). The frontmatter adds:

- `sync_status`: `synced` (the WordPress default) or `unsynced` (a plain pattern whose inserted copies are detached)
- `pattern_categories`: names of `wp_pattern_category` terms, when any are assigned

`link`, `tags`, and `categories` are omitted, as they do not apply to blocks.

The block editor saves through REST, which writes post meta and terms after `save_post` fires, so the plugin re-exports on `rest_after_insert_wp_block`. An unchanged file is not recommitted.

## Testimonials

Published testimonials are synced bidirectionally to:

```
testimonials/<slug>.md
```

The body is the testimonial text. ea-testimonials stores every other field in one serialized `sp_tpro_meta_options` array; it is exported as a `testimonial` map (e.g. `tpro_name`, `tpro_designation`, `tpro_company_name`, `tpro_rating`, `tpro_website`, `testimonial_clients_location`). The frontmatter also has:

- `testimonial_groups`: names of `testimonial_cat` terms
- `featured_image_id`: the reviewer photo's attachment ID

Private fields are never exported: `tpro_email`, `tpro_phone`, `tpro_client_checkbox`, and `tpro_form_id` (adjust with the `wghs_testimonial_private_fields` filter). On import, the `testimonial` map is merged into the stored array, so those fields keep their values; private keys in the frontmatter are ignored.

Pending (unapproved) form submissions are not exported, because only published posts are. An untitled testimonial is named by its post ID.

`save_post` export runs at priority 20 so the testimonial options metabox, which saves at the default priority and registers after this plugin, has written its meta first.

## Widgets

Widgets are not posts: their settings live in `widget_<id_base>` options and their placement in `sidebars_widgets`. The plugin exports every stored widget instance, legacy (classic) and block widgets alike, grouped by sidebar:

```
widgets/<sidebar-id>/<widget-id>.md
```

Every key in `sidebars_widgets` gets a folder, registered or not: theme sidebars (`sidebar-1` is the Blog Sidebar), Content Aware Sidebars (`ca-sidebar-<post-id>`), `wp_inactive_widgets`, and `orphaned_widgets_<n>`. Instances stored in a `widget_*` option but placed in no sidebar go to `unassigned/`, without `sidebar` or `position`.

The frontmatter carries `id`, `type` (the widget's `id_base`), `name`, `sidebar`, `sidebar_name`, `position` (zero-based order within the sidebar), `title`, and the remaining instance settings under `settings` (including Jetpack Widget Visibility `conditions`). The body is the widget's markup, verbatim, for types that have one: Text (`text`), Custom HTML and block widgets (`content`). Add others with the `wghs_widget_body_keys` filter; adjust frontmatter with `wghs_widget_meta`.

This is **export only**. `widgets/` is not an importable prefix, so editing a widget file on GitHub does not change the site.

- Any change to a widget or sidebar option marks the set dirty; changed files are pushed once on shutdown. The last-pushed sha of each file is kept in the `_wghs_widget_shas` option, so unchanged widgets make no API calls.
- When a widget is deleted, its file is deleted from the repo; when it moves to another sidebar, its file moves to that sidebar's folder.

Seed `widgets/` once after installing or upgrading:

```
$ wp wghs widgets_export
```

`--force` forgets the cached shas and compares every file against GitHub. It keeps the list of exported paths, so files for removed or moved widgets are still deleted.

## WooCommerce Products

Products and product variations are synced bidirectionally alongside posts. Files land at:

```
products/<slug>.md                                       # simple, external, variable parent
products/<parent-slug>/variations/<variation-slug>.md    # variations of a variable product
```

The frontmatter captures product configuration: identity (`product_type`, `sku`, `featured`, `catalog_visibility`), pricing (`regular_price`, `sale_price`, sale dates, tax fields), inventory configuration (`manage_stock`, `stock_status`, `backorders`, `sold_individually`), shipping (`weight`, dimensions, `shipping_class`), type flags (`virtual`, `downloadable`), external-product fields (`product_url`, `button_text`), taxonomies (`product_categories`, `product_tags`), and an `attributes` block for both global (`pa_*`) and local attributes. Variable parents include a `variations:` index listing the slugs of their child files. Variation files include a `parent_slug` reference and an `attribute_values` map.

### What is intentionally not synced

- Order-driven runtime state: `_stock` / `_stock_quantity`, `total_sales`, and the derived `_price`. These mutate every time an order is placed; excluding them keeps the repo from churning. WooCommerce recomputes `_price` from `regular_price` / `sale_price` on import.
- Downloadable file metadata: `_download_files`, `_download_limit`, `_download_expiry`. File paths are environment-specific.
- Cross-product references: `_upsell_ids`, `_crosssell_ids`. Attachment IDs do not round-trip cleanly when used purely for navigation.
- Reviews: `_wc_average_rating`, `_wc_review_count`. Reviews are user-generated state, not configuration.

### Caveats

- WooCommerce code paths that bypass `save_post` (most of the REST API and some bulk-edit flows) will not trigger an export. Edits made through the standard product-editor UI sync as expected.
- Global attribute taxonomies (`pa_*`) are not auto-created on import. If a referenced `pa_*` taxonomy does not exist on the target site, the attribute is downgraded to a local attribute and a warning is logged.

## Media Library Index

Image references in product frontmatter use attachment IDs (`featured_image_id`, `gallery_image_ids`). To make those IDs human-discoverable when you are authoring a product file in git, the plugin maintains a `media-index.json` file at the root of the repo. Each entry maps an attachment ID to its source URL, file path, mime type, alt text, and title:

```json
{
  "4271": {
    "url": "https://embeddedartistry.com/wp-content/uploads/2024/03/foo.jpg",
    "file": "2024/03/foo.jpg",
    "mime": "image/jpeg",
    "alt": "Foo product photo",
    "title": "Foo"
  }
}
```

The index is rebuilt and pushed to GitHub at most once per request, on `shutdown`, after any of `add_attachment`, `attachment_updated`, or `delete_attachment` fires. Bulk uploads produce a single commit. Pushes are skipped when the rendered content matches what is already in the repo.

### Authoring workflow

1. Upload images in the WordPress media library.
2. `git pull` and open `media-index.json` to find the attachment IDs you want.
3. Reference them in your product file:

   ```yaml
   featured_image_id: 4271
   gallery_image_ids: [4272, 4273]
   ```

4. Push. On import, the plugin sets the featured image and `_product_image_gallery` directly. Any ID that does not exist in the local media library is logged as a warning and skipped.

### Seeding the index

The attachment hooks only fire on *changes* to the media library — they do not backfill existing attachments. After installing or upgrading the plugin, you must seed the index once with:

```
$ wp wghs media_index_rebuild
```

Until you run this, `media-index.json` will not exist in the repo. The "Export to GitHub" and "Force Export to GitHub" buttons in the WordPress settings page export posts and products only; they do not touch the media index.

After seeding, the per-request hooks keep the index current as you upload, edit, or delete attachments.

## Building the Plugin for Release

You cannot clone this repository directly to the server - it needs to be prepared for release with composer, or you need to run the command below inside the git repository on the server. 

Run this command from the plugin root:

```
$ composer install
```

Settings and dependencies are defined in [`composer.json`](composer.json).

Once composer has been installed, you can 

## Installing the Plugin

### Uploading in WordPress Dashboard ###

TODO: UPDATE THIS ONCE PROCESS IS IMPROVED

2. Navigate to the 'Add New' in the Wordpress Plugin dashboard
3. Navigate to the 'Upload' area
4. Select `wordpress-github-sync.zip` from your computer
5. Click 'Install Now'
6. Activate the plugin in the Plugin dashboard

### Cloning Git Repository

You can also SSH into the web server. Navigate to `public_html/wp_content/plugins` and clone the repository:

```
git clone https://github.com/embeddedartistry/wordpress-github-sync.git
```

Enter the directory and run `composer install`. 

Now you can navigate to the Plugin dashboard in the Wordpress front-end and activate the new plugin.

## Configuring the plugin ###

1. [Create a personal oauth token](https://github.com/settings/tokens/new) with the `public_repo` scope. If you'd prefer not to use your account, you can create another GitHub account for this.
2. Configure your GitHub host, repository, secret (defined in the next step),  and OAuth Token on the Wordpress-GitHub Sync settings page within WordPress's administrative interface. Make sure the repository has an initial commit or the export will fail.
3. Create a WebHook within your repository with the provided callback URL and callback secret, using `application/json` as the content type. To set up a web hook on GitHub, head over to the **Settings** page of your repository, and click on **Webhooks & services**. After that, click on **Add webhook**.
4. Click `Export to GitHub`

## Debugging

### Manual Export via CLI

You can export posts through the CLI using this command. Note that a user ID of `0` will use the default configured in the admin screen.

```
$ wp wghs export all <user id> --debug
```

### Manual Import via CLI

You can import existing posts through the CLI using this command.

```
 wp wghs import 2
```

### Rebuilding the Media Index

Pushes a fresh `media-index.json` to the repo root, dumping the entire WordPress media library. Use on first run, or any time you need to force a full rebuild.

```
$ wp wghs media_index_rebuild
```

## Running Tests

TODO

## Markdown Support ###

Wordpress-GitHub Sync exports all posts as `.md` files for better display on GitHub (and, importantly for us, for use with `pandoc` for generating e-book files) However, note that all content is exported and imported as its original HTML. To enable writing, importing, and exporting in Markdown, please install and enable [WP-Markdown](https://wordpress.org/plugins/wp-markdown/), and Wordpress-GitHub Sync will use it to convert your posts to and from Markdown.

You can also activate the Markdown module from [Jetpack](https://wordpress.org/plugins/jetpack/) or the standalone [JP Markdown](https://wordpress.org/plugins/jetpack-markdown/) to save in Markdown and export that version to GitHub. 

> **Note:** There is a limitation with at least the Jetpack Markdown plugin. It will export both the markdown and the HTML contents. changes are not reflected properly unless you edit both.
> 
## Website Dependencies

This plugin depends on the following plugins to be installed:

- WP Rocket (for clearing the cache when a post is updated)
- Sensei LMS suite (for accessing course and lesson content)
- WooCommerce (for product and product variation sync; the product code paths are guarded by `function_exists( 'wc_get_product' )` and inactive when WooCommerce is not loaded)

### Prior Art ###

* [litefeel/writing-on-github/](https://github.com/litefeel/writing-on-github/)
* [WordPress Post Forking](https://github.com/post-forking/post-forking)
* [WordPress to Jekyll exporter](https://github.com/benbalter/wordpress-to-jekyll-exporter)
* [Writing in public, syncing with GitHub](https://konklone.com/post/writing-in-public-syncing-with-github)
* [Wordpress GitHub Sync](https://github.com/mAAdhaTTah/wordpress-github-sync)
