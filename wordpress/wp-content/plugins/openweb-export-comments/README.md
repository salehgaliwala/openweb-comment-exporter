# OpenWeb Comment Exporter (WordPress Plugin)

Exports WordPress comments to a **CSV** format intended to be compatible with OpenWeb comment import.

## Features
- Admin UI: **OpenWeb Export** → **Export Comments to CSV**
- Exports one row per WordPress comment
- Timestamps exported in **RFC3339 UTC** (`YYYY-MM-DDTHH:MM:SSZ`)
- Maps WordPress approval status to OpenWeb status values

## Where it’s installed
Copy the plugin directory into your WordPress install:

```
wp-content/plugins/openweb-export-comments/
```

Then activate it from **Plugins** in the WordPress admin.

## How to use
1. Go to **WordPress Admin → OpenWeb Export** (left sidebar menu)
2. Click **Export Comments to CSV**
3. A file named like `openweb-comments-YYYYMMDD-HHMMSS.csv` will download

## CSV format
The export always includes the following columns (in this exact order):

### Required
- `content`
- `message_id` (format: `wp-comment-{comment_id}`)
- `post_id`
- `user_id`
- `user_name`

### Optional (included by default when exporting)
- `display_name`
- `image_url`
- `email`
- `email_verified` (`false` by default)
- `created_at` (RFC3339 UTC)
- `private_profile` (`false` by default)
- `approved` (`approved | blocked | pending`)
- `written_at` (RFC3339 UTC)
- `parent` (message_id of parent comment, `wp-comment-{parent_comment_id}`; empty if top-level)
- `absolute_likes` (currently `0`)
- `absolute_dislikes` (currently `0`)
- `ratings` (currently empty)

## Approval mapping
WordPress `comment_approved` is mapped as:
- `1` → `approved`
- `0` or empty → `pending`
- `-1` or `spam` or `trash` → `blocked`

## Username handling (OpenWeb constraints)
OpenWeb expects a `user_name` with constraints that this exporter tries to satisfy:
- No spaces / slashes / backslashes / `<` `>`
- No ASCII control characters
- Length is adjusted to a safe range (export truncates and pads to minimum length)

If a WordPress user cannot be found for a comment, the exporter uses a pseudo-id for `user_id`:
- `wp-comment-author-{comment_id}`

## Limitations / Notes
- Likes/dislikes/ratings are not sourced from WordPress comment metadata by default (exported as `0`, `0`, and empty respectively).
- This plugin exports comments directly from the WordPress `wp_comments` table; it does not perform a heavy join.

## Troubleshooting
- Ensure you are logged in as a user with `manage_options` capability.
- If export fails or outputs nothing:
  - Check PHP/WordPress error logs
  - Enable `WP_DEBUG` in `wp-config.php`

## License
GPLv2 or later.

