<?php
/**
 * Plugin Name: OpenWeb Comment Export
 * Description: Export WordPress comments to a CSV compatible with OpenWeb comment import requirements.
 * Version: 1.0.0
 * Author: OpenWeb
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
	exit;
}

class OpenWeb_Comment_Export_Plugin {
	const NONCE_ACTION = 'openweb_comment_export';
	const NONCE_NAME = 'openweb_comment_export_nonce';

	public function __construct() {
		add_action('admin_menu', array($this, 'admin_menu'));
		add_action('admin_post_openweb_export_comments', array($this, 'handle_export'));
	}

	public function admin_menu() {
		add_menu_page(
			'OpenWeb Comment Export',
			'OpenWeb Export',
			'manage_options',
			'openweb-comment-export',
			array($this, 'render_page'),
			'dashicons-download',
			56
		);
	}

	public function render_page() {
		if (!current_user_can('manage_options')) {
			wp_die('Insufficient permissions.');
		}

		$nonce = wp_create_nonce(self::NONCE_ACTION);
		?>
		<div class="wrap">
			<h1>OpenWeb Comment Export</h1>
			<p>Export WordPress comments to a CSV file compatible with OpenWeb.</p>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="openweb_export_comments" />
				<input type="hidden" name="<?php echo esc_attr(self::NONCE_NAME); ?>" value="<?php echo esc_attr($nonce); ?>" />
				<?php submit_button('Export Comments to CSV'); ?>
			</form>

			<hr />
			<h2>CSV Columns</h2>
			<ul>
				<li><strong>Required:</strong> content, message_id, post_id, user_id, user_name</li>
				<li><strong>Optional (when available):</strong> display_name, image_url, email, email_verified, created_at, private_profile, approved, written_at, parent, absolute_likes, absolute_dislikes, ratings</li>
			</ul>
		</div>
		<?php
	}

	private function to_rfc3339_utc($datetime_gmt_or_local) {
		// Accept MySQL datetime strings; output YYYY-MM-DDTHH:MM:SSZ
		if (empty($datetime_gmt_or_local)) {
			return gmdate('c');
		}
		$dt = new DateTime($datetime_gmt_or_local, new DateTimeZone('UTC'));
		return $dt->format('Y-m-d\TH:i:s\Z');
	}

	private function safe_export_username($base, $min_len = 4, $max_len = 29) {
		$base = (string) $base;

		// OpenWeb constraints:
		// - length > 3 and < 30 => [4..29]
		// - no delimiters like spaces/tabs/newlines (/t /r /n)
		// - cannot contain special chars < and >
		// - We will ensure no whitespace/control chars; WordPress usernames usually are lowercase/valid,
		//   but display_name can contain spaces/special chars. We'll transform/sanitize.
		$base = str_replace(array("\r", "\n", "\t"), '', $base);
		$base = str_replace(array(' ', '/', '\\'), '', $base);
		$base = str_replace(array('<', '>'), '', $base);

		// Remove any remaining non-ASCII delimiter-like chars while keeping foreign-language characters:
		// Only remove ASCII whitespace/control chars.
		$base = preg_replace('/[\x00-\x1F\x7F]/u', '', $base);

		$base = trim($base);
		if ($base === '') {
			$base = 'guest';
		}

		// Ensure length 4..29
		$base = mb_substr($base, 0, $max_len, 'UTF-8');
		if (mb_strlen($base, 'UTF-8') < $min_len) {
			$suffix = substr(bin2hex(random_bytes(6)), 0, $max_len); // plenty of chars
			$need = $min_len - mb_strlen($base, 'UTF-8');
			$base = $base . mb_substr($suffix, 0, $need, 'UTF-8');
			if (mb_strlen($base, 'UTF-8') > $max_len) {
				$base = mb_substr($base, 0, $max_len, 'UTF-8');
			}
		}

		// Final guard: must not include < >
		$base = str_replace(array('<', '>'), '', $base);

		// No leading '@' in CSV value (OpenWeb adds @ when displayed)
		if (strlen($base) > 0 && $base[0] === '@') {
			$base = substr($base, 1);
		}

		return $base;
	}

	private function message_id_for_comment($comment_id) {
		return 'wp-comment-' . (int) $comment_id;
	}

	private function approved_for_comment($comment_approved) {
		// WordPress: comment_approved:
		// 1 => approved
		// 0 or '0' => pending
		// 'spam' etc => blocked/pending depending on setup.
		// We'll map:
		// - 1 => approved
		// - -1 or 'spam' or 'trash' => blocked
		// - 0 or '' => pending
		$val = $comment_approved;

		if ($val === 1 || $val === '1') {
			return 'approved';
		}

		$val_str = (string) $val;
		if ($val_str === '-1' || strtolower($val_str) === 'spam' || strtolower($val_str) === 'trash') {
			return 'blocked';
		}

		if ($val_str === '0' || $val_str === '') {
			return 'pending';
		}

		// Default per spec: approved when not set. But we do have a value; safest is pending.
		return 'pending';
	}

	public function handle_export() {
		if (!current_user_can('manage_options')) {
			wp_die('Insufficient permissions.');
		}

		check_admin_referer(self::NONCE_ACTION, self::NONCE_NAME);

		global $wpdb;

		// Required headers (OpenWeb import spec)
		$headers = array(
			'content',
			'message_id',
			'post_id',
			'user_id',
			'user_name',

			// Optional headers (include by default to be explicit)
			'display_name',
			'image_url',
			'email',
			'email_verified',
			'created_at',
			'private_profile',
			'approved',
			'written_at',
			'parent',
			'absolute_likes',
			'absolute_dislikes',
			'ratings',
		);

		$filename = 'openweb-comments-' . gmdate('Ymd-His') . '.csv';

		nocache_headers();
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename=' . $filename);

		$out = fopen('php://output', 'w');

		// UTF-8 BOM can help some CSV consumers
		fwrite($out, "\xEF\xBB\xBF");
		fputcsv($out, $headers);

		// Query comments. Include user_id even if 0.
		$comments_table = $wpdb->comments;
		$posts_table = $wpdb->posts;
		$users_table = $wpdb->users;

		// Note: WordPress stores post_id in comments as comment_post_ID.
		// We'll use that directly; no heavy join required.
		$sql = "
			SELECT
				c.comment_ID,
				c.comment_post_ID,
				c.comment_content,
				c.comment_parent,
				c.user_id,
				c.comment_author,
				c.comment_author_email,
				c.comment_author_url,
				c.comment_approved,
				c.comment_date_gmt,
				c.comment_date
			FROM {$comments_table} c
			ORDER BY c.comment_post_ID ASC, c.comment_date_gmt ASC
		";

		$rows = $wpdb->get_results($sql, ARRAY_A);

		foreach ($rows as $c) {
			$comment_id = (int) $c['comment_ID'];
			$post_id = (int) $c['comment_post_ID'];

			$author_user_id = isset($c['user_id']) ? (int) $c['user_id'] : 0;

			$user = null;
			$user_id = '';
			$user_name = '';
			$display_name = '';
			$image_url = '';
			$email = '';
			$email_verified = 'false';
			$created_at = '';
			$private_profile = 'false';

			// comment_content might contain newlines/HTML; export as-is.
			$content = (string) $c['comment_content'];

			if ($author_user_id > 0) {
				$user = get_user_by('id', $author_user_id);

				if ($user) {
					$user_id = (string) $author_user_id;
					$display_name = (string) ($user->display_name ? $user->display_name : '');
					$email = (string) ($user->user_email ? $user->user_email : '');

					// We must export a user_name that meets OpenWeb constraints:
					// - cannot exceed 30, no spaces/delimiters, no < >
					// We'll base it on WP login first; if unavailable, on display_name; else guest+random.
					$base_name = (string) ($user->user_login ? $user->user_login : ($display_name !== '' ? $display_name : 'Guest'));
					$user_name = $this->safe_export_username($base_name);

					$image_url = get_avatar_url($user->ID, array('size' => 96, 'default' => 'identicon'));
					$created_at = $this->to_rfc3339_utc($user->user_registered);

					// email_verified: spec says default false when not provided
					$email_verified = 'false';

					// private_profile: default false
					$private_profile = 'false';
				}
			}

			// If no WP user matched, use comment author fields.
			if ($user === null) {
				// user_id in OpenWeb can be a third-party identifier; since WP user is unknown,
				// create a stable pseudo-id using the comment author + comment ID.
				$user_id = 'wp-comment-author-' . $comment_id;

				// Prefer comment_author, fallback to Guest.
				$display_name = (string) ($c['comment_author'] ? $c['comment_author'] : 'Guest');
				if ($display_name === '') {
					$display_name = 'Guest';
				}
				// Truncate display_name to <=30 characters
				$display_name = mb_substr($display_name, 0, 30, 'UTF-8');

				$email = (string) ($c['comment_author_email'] ? $c['comment_author_email'] : '');
				$user_name = $this->safe_export_username($display_name !== '' ? $display_name : 'Guest');
				// Avatar: OpenWeb expects image_url; we use WP avatar based on email when possible.
				$image_url = $c['comment_author_email'] ? get_avatar_url($c['comment_author_email'], array('size' => 96, 'default' => 'identicon')) : '';
				$created_at = gmdate('c');
				$email_verified = 'false';
				$private_profile = 'false';
			}

			$written_at = $this->to_rfc3339_utc($c['comment_date_gmt'] ? $c['comment_date_gmt'] : $c['comment_date']);

			$approved = $this->approved_for_comment($c['comment_approved']);

			$parent = '';
			$parent_comment_id = (int) $c['comment_parent'];
			if ($parent_comment_id > 0) {
				// OpenWeb "parent" expects message_id of the parent
				$parent = $this->message_id_for_comment($parent_comment_id);
			}

			$message_id = $this->message_id_for_comment($comment_id);

			// Likes/dislikes not tracked in WP in a user-associated way, per your spec:
			$absolute_likes = 0;
			$absolute_dislikes = 0;
			$ratings = '';

			// Ratings could be sourced from comment meta if you want; left blank by default.
			// If you later add comment-meta support, extend here.

			// Create CSV row in same order as headers.
			$row = array(
				$content,
				$message_id,
				(string) $post_id,
				(string) $user_id,
				$user_name,

				$display_name,
				$image_url,
				$email,
				$email_verified,
				$created_at,
				$private_profile,
				$approved,
				$written_at,
				$parent,
				(string) $absolute_likes,
				(string) $absolute_dislikes,
				$ratings,
			);

			fputcsv($out, $row);
		}

		fclose($out);
		exit;
	}
}

new OpenWeb_Comment_Export_Plugin();
