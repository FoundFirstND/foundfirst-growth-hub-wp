<?php
/**
 * Settings → Growth Hub.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Settings;

use FoundFirst\GrowthHub\Api\Client;
use FoundFirst\GrowthHub\FormTest\FormTestEndpoint;
use FoundFirst\GrowthHub\Leads\QueueStore;
use FoundFirst\GrowthHub\Leads\Status;
use FoundFirst\GrowthHub\Leads\WpdbQueue;
use FoundFirst\GrowthHub\Options;
use FoundFirst\GrowthHub\Plugin;
use FoundFirst\GrowthHub\Products\ProductSettings;
use FoundFirst\GrowthHub\Products\ProductSync;
use FoundFirst\GrowthHub\Promo\PromoService;
use FoundFirst\GrowthHub\Reporting\SiteReporter;
use FoundFirst\GrowthHub\Reviews\ReviewsService;
use FoundFirst\GrowthHub\SiteUrl;

defined( 'ABSPATH' ) || exit;

/**
 * The admin screen. Forms post to admin-post.php (not options.php) so we control how the site
 * key is saved: autoload off, and a blank field keeps the saved key. The key is never printed.
 */
final class SettingsPage {

	public const SLUG       = 'foundfirst-growth-hub';
	private const CAP       = 'manage_options';
	private const SAVE      = 'ffgh_save_settings';
	private const TEST      = 'ffgh_test_connection';
	private const RETRY     = 'ffgh_retry_failed';
	private const NOTICE    = 'ffgh_notice_';
	private const KEY_REGEX = '/^ghk_[A-Za-z0-9]{8,200}$/';

	/** A Cloudflare Turnstile site key, e.g. 0x4AAAAAAA... (test keys start with 1x, 2x or 3x). */
	private const TURNSTILE_REGEX = '/^[0-9]x[A-Za-z0-9_-]{8,100}$/';

	/**
	 * Errors in this request, for one combined notice.
	 *
	 * @var string[]
	 */
	private array $errors = array();

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::SAVE, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::TEST, array( $this, 'handle_test' ) );
		add_action( 'admin_post_' . self::RETRY, array( $this, 'handle_retry' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FFGH_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Settings → Growth Hub.
	 */
	public function add_page(): void {
		add_options_page(
			__( 'FoundFirst Growth Hub', 'foundfirst-growth-hub' ),
			__( 'Growth Hub', 'foundfirst-growth-hub' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'foundfirst-growth-hub' ) )
		);

		return $links;
	}

	/**
	 * Save the base URL and site key.
	 */
	public function handle_save(): void {
		$this->require_capability();
		check_admin_referer( self::SAVE );

		$url = self::clean_base_url( isset( $_POST['ffgh_base_url'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ffgh_base_url'] ) ) : '' );

		$old_url = Options::base_url();
		$old_key = Options::site_key();
		if ( null !== $url ) {
			Options::set( Options::BASE_URL, $url );
		}
		Options::set( Options::PROMO_IMAGE, empty( $_POST['ffgh_show_promo_image'] ) ? '0' : '1' );
		Options::set( Options::ANALYTICS, empty( $_POST['ffgh_analytics_events'] ) ? '0' : '1' );
		Options::set( Options::REPORT_NAMES, empty( $_POST['ffgh_report_plugin_names'] ) ? '0' : '1' );
		Options::set( Options::FORM_TESTS, empty( $_POST['ffgh_form_tests'] ) ? '0' : '1' );

		$key    = isset( $_POST['ffgh_site_key'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['ffgh_site_key'] ) ) ) : '';
		$remove = ! empty( $_POST['ffgh_remove_key'] );

		if ( $remove ) {
			delete_option( Options::SITE_KEY );
			$this->notice( 'success', __( 'Settings saved. The site key was removed.', 'foundfirst-growth-hub' ) );
		} elseif ( '' !== $key && ! preg_match( self::KEY_REGEX, $key ) ) {
			$this->notice( 'error', __( 'That doesn\'t look like a Growth Hub site key (they start with ghk_). The key was not changed.', 'foundfirst-growth-hub' ) );
		} else {
			if ( '' !== $key ) {
				Options::set( Options::SITE_KEY, $key );
			}
			$this->notice( 'success', __( 'Settings saved.', 'foundfirst-growth-hub' ) );
		}

		if ( null === $url ) {
			$this->notice( 'error', __( 'The API base URL must start with https://. It was not changed.', 'foundfirst-growth-hub' ) );
		}

		$this->save_turnstile_key();
		$this->save_products();

		FormSpamCheck::flush();

		if ( Options::base_url() !== $old_url || Options::site_key() !== $old_key ) {
			PromoService::flush();
			ReviewsService::flush();
			// Leads that failed because of a bad key or URL can go through now.
			if ( '' !== Options::site_key() ) {
				Plugin::lead_sender()->retry_failed();
			}
		}

		$this->back();
	}

	/**
	 * The API base URL to save for what was typed: the default when blank, or null when it can't be
	 * used (only https addresses can, except on a local site).
	 *
	 * @param string $typed As typed.
	 */
	public static function clean_base_url( string $typed ): ?string {
		$typed = trim( $typed );
		if ( '' === $typed ) {
			return Options::DEFAULT_BASE_URL;
		}
		if ( ! str_contains( $typed, '://' ) ) {
			$typed = 'https://' . $typed;
		}

		$url    = esc_url_raw( $typed, array( 'http', 'https' ) );
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( empty( $parts['host'] ) || ( 'https' !== $scheme && ! ( 'http' === $scheme && SiteUrl::is_local() ) ) ) {
			return null;
		}

		return untrailingslashit( (string) preg_replace( '#/api/v1/?$#', '', $url ) );
	}

	/**
	 * Save the product posts switch and mapping. Switching on (or changing the post type) marks
	 * every product already published as seen, so only new ones are sent.
	 */
	private function save_products(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle_save() checked the nonce.
		$was_on   = ProductSettings::enabled();
		$old_type = (string) ProductSettings::get( 'post_type' );
		$on       = ! empty( $_POST['ffgh_products_enabled'] );
		$posted   = isset( $_POST['ffgh_products'] ) && is_array( $_POST['ffgh_products'] ) ? wp_unslash( $_POST['ffgh_products'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ProductSettings::save() sanitizes every key.
		// phpcs:enable

		$mapping = array_merge( ProductSettings::mapping(), is_array( $posted ) ? $posted : array() );
		foreach ( array( 'available_terms', 'fact_taxonomies' ) as $list ) {
			$mapping[ $list ] = is_array( $posted[ $list ] ?? null ) ? $posted[ $list ] : array();
		}
		$mapping['excluded_fields'] = array_map( 'trim', explode( ',', (string) ( $posted['excluded_fields'] ?? implode( ',', (array) ProductSettings::get( 'excluded_fields' ) ) ) ) );

		ProductSettings::save( $mapping );
		Options::set( ProductSettings::ENABLED, $on ? '1' : '0' );

		if ( $on && ( ! $was_on || ProductSettings::get( 'post_type' ) !== $old_type ) ) {
			ProductSync::mark_existing_seen();
		}
	}

	/**
	 * Test connection: an authenticated GET /promo from the server.
	 */
	public function handle_test(): void {
		$this->require_capability();
		check_admin_referer( self::TEST );

		if ( '' === Options::site_key() ) {
			$this->notice( 'error', __( 'Save a site key first.', 'foundfirst-growth-hub' ) );
			$this->back();
		}

		$response = ( new Client() )->request( 'GET', '/promo', null, 10 );

		if ( 200 === $response->status ) {
			$this->notice( 'success', __( 'Connected to Growth Hub. The site key works.', 'foundfirst-growth-hub' ) );
		} elseif ( 401 === $response->status ) {
			$this->notice( 'error', __( 'Growth Hub rejected the site key (invalid or revoked). Create a new connection in Growth Hub and paste the new key. Don\'t test a bad key repeatedly: too many wrong keys block this server for a minute.', 'foundfirst-growth-hub' ) );
		} elseif ( 429 === $response->status ) {
			$this->notice( 'warning', __( 'Growth Hub is rate limiting this site right now. Try again in a minute.', 'foundfirst-growth-hub' ) );
		} elseif ( 0 === $response->status ) {
			/* translators: %s: error message */
			$this->notice( 'error', sprintf( __( 'Couldn\'t reach Growth Hub: %s', 'foundfirst-growth-hub' ), $response->describe() ) );
		} else {
			/* translators: %s: HTTP status and message */
			$this->notice( 'error', sprintf( __( 'Unexpected response from Growth Hub: %s', 'foundfirst-growth-hub' ), $response->describe() ) );
		}

		$this->back();
	}

	/**
	 * Requeue failed leads.
	 */
	public function handle_retry(): void {
		$this->require_capability();
		check_admin_referer( self::RETRY );

		$count = Plugin::lead_sender()->retry_failed();
		$this->notice(
			'success',
			/* translators: %d: number of leads */
			sprintf( _n( '%d lead will be retried in the next minute or so.', '%d leads will be retried in the next minute or so.', $count, 'foundfirst-growth-hub' ), $count )
		);

		$this->back();
	}

	/**
	 * Save the Google Profile Check's Turnstile site key ('' removes it). A key that doesn't look
	 * like one is not saved, with a note.
	 */
	private function save_turnstile_key(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle_save().
		$key = isset( $_POST['ffgh_turnstile_site_key'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['ffgh_turnstile_site_key'] ) ) ) : '';

		if ( '' === $key ) {
			delete_option( Options::TURNSTILE_KEY );
		} elseif ( 1 === preg_match( self::TURNSTILE_REGEX, $key ) ) {
			Options::set( Options::TURNSTILE_KEY, $key );
		} else {
			$this->notice( 'error', __( 'That doesn\'t look like a Cloudflare Turnstile site key (they start with 0x). The other settings were saved.', 'foundfirst-growth-hub' ) );
		}
	}

	/**
	 * The settings screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$queue         = new WpdbQueue();
		$pending       = $queue->count( QueueStore::PENDING );
		$failed        = $queue->count( QueueStore::FAILED );
		$has_key       = '' !== Options::site_key();
		$success_at    = Status::last_success();
		$error         = Status::last_error();
		$report        = SiteReporter::last();
		$form_test     = FormTestEndpoint::last();
		$products      = ProductSettings::mapping();
		$products_last = ProductSettings::last();
		try {
			$unprotected = FormSpamCheck::unprotected();
		} catch ( \Throwable $e ) {
			$unprotected = array();
		}
		$notice = get_transient( self::NOTICE . get_current_user_id() );
		delete_transient( self::NOTICE . get_current_user_id() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'FoundFirst Growth Hub', 'foundfirst-growth-hub' ); ?></h1>

			<?php if ( is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
				<?php wp_nonce_field( self::SAVE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffgh_base_url"><?php esc_html_e( 'API base URL', 'foundfirst-growth-hub' ); ?></label></th>
						<td>
							<input type="url" class="regular-text code" id="ffgh_base_url" name="ffgh_base_url" value="<?php echo esc_attr( Options::base_url() ); ?>">
							<p class="description">
								<?php
								/* translators: %s: default URL */
								printf( esc_html__( 'Leave as %s unless FoundFirst tells you otherwise.', 'foundfirst-growth-hub' ), '<code>' . esc_html( Options::DEFAULT_BASE_URL ) . '</code>' );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffgh_site_key"><?php esc_html_e( 'Site key', 'foundfirst-growth-hub' ); ?></label></th>
						<td>
							<input type="password" class="regular-text code" id="ffgh_site_key" name="ffgh_site_key" value="" autocomplete="new-password" spellcheck="false"
								placeholder="<?php echo $has_key ? esc_attr__( '•••••••• (saved)', 'foundfirst-growth-hub' ) : 'ghk_…'; ?>">
							<p class="description">
								<?php
								echo $has_key
									? esc_html__( 'A site key is saved. Leave this blank to keep it, or paste a new key to replace it.', 'foundfirst-growth-hub' )
									: esc_html__( 'Create one in Growth Hub under Businesses → (business) → Website connections → New connection. It is shown only once.', 'foundfirst-growth-hub' );
								?>
							</p>
							<?php if ( $has_key ) : ?>
								<label><input type="checkbox" name="ffgh_remove_key" value="1"> <?php esc_html_e( 'Remove the saved key', 'foundfirst-growth-hub' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Promo banner', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffgh_show_promo_image" value="1" <?php checked( Options::show_promo_image() ); ?>> <?php esc_html_e( 'Show photo on the banner', 'foundfirst-growth-hub' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default: the banner shows only the text. Override per banner with [growthhub_promo image="yes"] or image="no", or the Elementor widget\'s Show photo switch.', 'foundfirst-growth-hub' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Google Analytics', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffgh_analytics_events" value="1" <?php checked( Options::analytics_enabled() ); ?>> <?php esc_html_e( 'Send call clicks and form leads to Google Analytics', 'foundfirst-growth-hub' ); ?></label>
							<p class="description"><?php esc_html_e( 'Sends a click_to_call event when a visitor taps a phone link, and a generate_lead event when a form with Send to Growth Hub is submitted. Phone numbers, names, emails and messages are never sent.', 'foundfirst-growth-hub' ); ?></p>
							<p class="description"><?php esc_html_e( 'Sites using gtag.js (Site Kit or a theme setting): nothing to set up. Sites using Google Tag Manager: the events go to the data layer only, so add one GA4 Event tag (Custom Event trigger click_to_call|generate_lead as regex, event name {{Event}}, parameters link_location, form_name and page_path). See "GTM sites: one-time setup" in the plugin\'s README on GitHub. In GA4, mark click_to_call and generate_lead as key events.', 'foundfirst-growth-hub' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Site report', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffgh_report_plugin_names" value="1" <?php checked( Options::report_plugin_names() ); ?>> <?php esc_html_e( 'Include the names of plugins with updates waiting', 'foundfirst-growth-hub' ); ?></label>
							<p class="description"><?php esc_html_e( 'Once a day the plugin tells FoundFirst the plugin, WordPress and PHP versions, the theme, how many updates are waiting, and whether search engines are discouraged (Settings → Reading), for the monthly site review. Nothing on the site is changed.', 'foundfirst-growth-hub' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Form tests', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffgh_form_tests" value="1" <?php checked( Options::form_tests_enabled() ); ?>> <?php esc_html_e( 'Allow Growth Hub form tests', 'foundfirst-growth-hub' ); ?></label>
							<p class="description"><?php esc_html_e( 'Lets FoundFirst test a form that has a CAPTCHA (or that your security plugin protects) a few times a year. The plugin runs the form\'s email, notification and Send to Growth Hub actions with a marked test entry; the email arrives with a [TEST] subject. Marketing list actions (Mailchimp and others) never run, and no consent box is ever ticked.', 'foundfirst-growth-hub' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffgh_turnstile_site_key"><?php esc_html_e( 'Google Profile Check', 'foundfirst-growth-hub' ); ?></label></th>
						<td>
							<input type="text" class="regular-text code" id="ffgh_turnstile_site_key" name="ffgh_turnstile_site_key" value="<?php echo esc_attr( Options::turnstile_site_key() ); ?>" autocomplete="off" placeholder="0x4AAAAAAA...">
							<p class="description"><?php esc_html_e( 'The Cloudflare Turnstile site key (the public one, not the secret) for the [growthhub_listing_check] shortcode and the Growth Hub Listing Check widget. Until it\'s saved, visitors don\'t see the check. FoundFirst turns the check on for the business in Growth Hub.', 'foundfirst-growth-hub' ); ?></p>
						</td>
					</tr>
				</table>

				<?php $this->render_products( $products, $products_last ); ?>

				<?php submit_button( __( 'Save settings', 'foundfirst-growth-hub' ) ); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST ); ?>">
				<?php wp_nonce_field( self::TEST ); ?>
				<?php submit_button( __( 'Test connection', 'foundfirst-growth-hub' ), 'secondary', 'submit', false, $has_key ? array() : array( 'disabled' => 'disabled' ) ); ?>
			</form>

			<?php if ( array() !== $unprotected ) : ?>
				<div class="notice notice-warning inline" style="margin:1.5em 0 0">
					<p><strong><?php esc_html_e( 'These forms send leads to Growth Hub but have no spam protection:', 'foundfirst-growth-hub' ); ?></strong></p>
					<ul style="list-style:disc;padding-left:1.5em">
						<?php foreach ( $unprotected as $form ) : ?>
							<li>
								<?php echo esc_html( $form['form'] . ' (' . ( '' !== $form['page'] ? $form['page'] : '#' . $form['post_id'] ) . ')' ); ?>
								· <a href="<?php echo esc_url( admin_url( 'post.php?post=' . (int) $form['post_id'] . '&action=elementor' ) ); ?>"><?php esc_html_e( 'Edit in Elementor', 'foundfirst-growth-hub' ); ?></a>
							</li>
						<?php endforeach; ?>
					</ul>
					<p><?php esc_html_e( 'A spam bot filling in these forms makes fake leads, and the text-back can text numbers that never asked. Add Elementor\'s Honeypot field (free, invisible to visitors), or a reCAPTCHA or Turnstile field, to each one. They keep working in the meantime; Growth Hub also holds automated texts past 20 an hour.', 'foundfirst-growth-hub' ); ?></p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Lead delivery', 'foundfirst-growth-hub' ); ?></h2>
			<table class="widefat striped" style="max-width:48em">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last lead delivered', 'foundfirst-growth-hub' ); ?></th>
						<td><?php echo null !== $success_at ? esc_html( self::format_time( $success_at ) ) : esc_html__( 'Never', 'foundfirst-growth-hub' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last error', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<?php
							if ( null === $error ) {
								esc_html_e( 'None', 'foundfirst-growth-hub' );
							} else {
								echo esc_html( self::format_time( (int) $error['time'] ) . ': ' . $error['message'] );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last site report', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<?php
							if ( null === $report ) {
								esc_html_e( 'Not sent yet (it goes once a day)', 'foundfirst-growth-hub' );
							} else {
								echo esc_html( self::format_time( (int) $report['time'] ) . ': ' . $report['message'] );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last form test', 'foundfirst-growth-hub' ); ?></th>
						<td>
							<?php
							if ( null === $form_test ) {
								esc_html_e( 'None yet', 'foundfirst-growth-hub' );
							} else {
								echo esc_html( self::format_time( (int) $form_test['time'] ) . ': ' . $form_test['message'] . ( '' !== $form_test['ref'] ? ' (ref ' . $form_test['ref'] . ')' : '' ) );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Leads waiting to retry', 'foundfirst-growth-hub' ); ?></th>
						<td><?php echo esc_html( number_format_i18n( $pending ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Leads that stopped retrying', 'foundfirst-growth-hub' ); ?></th>
						<td><?php echo esc_html( number_format_i18n( $failed ) ); ?></td>
					</tr>
				</tbody>
			</table>

			<?php if ( $failed > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::RETRY ); ?>">
					<?php wp_nonce_field( self::RETRY ); ?>
					<?php submit_button( __( 'Retry failed leads now', 'foundfirst-growth-hub' ), 'secondary', 'submit', false ); ?>
					<p class="description"><?php esc_html_e( 'Use this after fixing the site key or URL, or after Growth Hub was too busy. Leads Growth Hub rejected as invalid (for example, no email or phone) are not retried. Failed leads are deleted after 30 days.', 'foundfirst-growth-hub' ); ?></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The Product posts section of the settings form.
	 *
	 * @param array<string, mixed>                              $mapping Mapping.
	 * @param array{time: int, ok: bool, message: string}|null $last    Last send.
	 */
	private function render_products( array $mapping, ?array $last ): void {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		$taxonomies = get_object_taxonomies( (string) $mapping['post_type'], 'objects' );
		$statuses   = '' !== $mapping['status_taxonomy'] && taxonomy_exists( (string) $mapping['status_taxonomy'] )
			? get_terms(
				array(
					'taxonomy'   => (string) $mapping['status_taxonomy'],
					'hide_empty' => false,
				)
			)
			: array();
		$fields     = array(
			'price_field'      => __( 'Price field', 'foundfirst-growth-hub' ),
			'sale_price_field' => __( 'Sale price field', 'foundfirst-growth-hub' ),
			'call_field'       => __( 'Call for price field (true/false)', 'foundfirst-growth-hub' ),
			'image_field'      => __( 'Photo field if there\'s no Featured Image', 'foundfirst-growth-hub' ),
			'model_field'      => __( 'Model field (sent as Model when filled in)', 'foundfirst-growth-hub' ),
			'highlights_field' => __( 'Highlights field (one per line)', 'foundfirst-growth-hub' ),
			'specs_field'      => __( 'Extra specs field ("Label: Value" lines)', 'foundfirst-growth-hub' ),
		);
		?>
		<h2><?php esc_html_e( 'Product posts', 'foundfirst-growth-hub' ); ?></h2>
		<p class="description" style="max-width:48em"><?php esc_html_e( 'When a product is published while available, it is sent to Growth Hub, which drafts Facebook, Instagram and Google posts from its details for approval. Products already published when you switch this on are never sent. Changes to a product already sent (a new price, sold, pending) are sent too, so a post that hasn\'t gone out yet is redrafted or skipped.', 'foundfirst-growth-hub' ); ?></p>
		<?php if ( ! function_exists( 'get_field_objects' ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Advanced Custom Fields is not active, so no product details can be read.', 'foundfirst-growth-hub' ); ?></p></div>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Product posts', 'foundfirst-growth-hub' ); ?></th>
				<td><label><input type="checkbox" name="ffgh_products_enabled" value="1" <?php checked( ProductSettings::enabled() ); ?>> <?php esc_html_e( 'Send new products to Growth Hub', 'foundfirst-growth-hub' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="ffgh_products_post_type"><?php esc_html_e( 'Products are', 'foundfirst-growth-hub' ); ?></label></th>
				<td>
					<select id="ffgh_products_post_type" name="ffgh_products[post_type]">
						<?php foreach ( $post_types as $type ) : ?>
							<option value="<?php echo esc_attr( $type->name ); ?>" <?php selected( $mapping['post_type'], $type->name ); ?>><?php echo esc_html( $type->labels->name . ' (' . $type->name . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Save after changing this to see its taxonomies below.', 'foundfirst-growth-hub' ); ?></p>
				</td>
			</tr>
			<?php foreach ( $fields as $key => $label ) : ?>
				<tr>
					<th scope="row"><label for="ffgh_products_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
					<td><input type="text" class="regular-text code" id="ffgh_products_<?php echo esc_attr( $key ); ?>" name="ffgh_products[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) $mapping[ $key ] ); ?>"></td>
				</tr>
			<?php endforeach; ?>
			<tr>
				<th scope="row"><label for="ffgh_products_status_taxonomy"><?php esc_html_e( 'Availability from', 'foundfirst-growth-hub' ); ?></label></th>
				<td>
					<select id="ffgh_products_status_taxonomy" name="ffgh_products[status_taxonomy]">
						<option value=""><?php esc_html_e( '(none)', 'foundfirst-growth-hub' ); ?></option>
						<?php foreach ( $taxonomies as $taxonomy ) : ?>
							<option value="<?php echo esc_attr( $taxonomy->name ); ?>" <?php selected( $mapping['status_taxonomy'], $taxonomy->name ); ?>><?php echo esc_html( $taxonomy->labels->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Counts as available', 'foundfirst-growth-hub' ); ?></th>
				<td>
					<?php if ( is_array( $statuses ) && array() !== $statuses ) : ?>
						<?php foreach ( $statuses as $term ) : ?>
							<label style="margin-right:1em"><input type="checkbox" name="ffgh_products[available_terms][]" value="<?php echo esc_attr( $term->slug ); ?>" <?php checked( in_array( $term->slug, (array) $mapping['available_terms'], true ) ); ?>> <?php echo esc_html( $term->name ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Only products with one of these are ever sent. Until one is ticked, nothing is sent.', 'foundfirst-growth-hub' ); ?></p>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'No terms yet. Add them (e.g. Available, Sale Pending, Sold), then come back to tick the available ones.', 'foundfirst-growth-hub' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Also send as facts', 'foundfirst-growth-hub' ); ?></th>
				<td>
					<?php foreach ( $taxonomies as $taxonomy ) : ?>
						<?php
						if ( $taxonomy->name === $mapping['status_taxonomy'] ) {
							continue;
						}
						?>
						<label style="margin-right:1em"><input type="checkbox" name="ffgh_products[fact_taxonomies][]" value="<?php echo esc_attr( $taxonomy->name ); ?>" <?php checked( in_array( $taxonomy->name, (array) $mapping['fact_taxonomies'], true ) ); ?>> <?php echo esc_html( $taxonomy->labels->name ); ?></label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Every ACF field shown for a product is sent as a fact (hidden ones never are), plus these taxonomies.', 'foundfirst-growth-hub' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="ffgh_products_excluded"><?php esc_html_e( 'Fields to leave out', 'foundfirst-growth-hub' ); ?></label></th>
				<td>
					<input type="text" class="regular-text code" id="ffgh_products_excluded" name="ffgh_products[excluded_fields]" value="<?php echo esc_attr( implode( ', ', (array) $mapping['excluded_fields'] ) ); ?>">
					<p class="description"><?php esc_html_e( 'ACF field names, comma separated. Photos, links and the price fields are always left out.', 'foundfirst-growth-hub' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last product sent', 'foundfirst-growth-hub' ); ?></th>
				<td><?php echo null !== $last ? esc_html( self::format_time( (int) $last['time'] ) . ': ' . $last['message'] ) : esc_html__( 'None yet', 'foundfirst-growth-hub' ); ?></td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Capability check for admin-post handlers (each handler checks its nonce right after).
	 */
	private function require_capability(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'foundfirst-growth-hub' ), 403 );
		}
	}

	/**
	 * Store a one-time notice for the current user. Several errors in one save are shown together.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message Message (never include the site key).
	 */
	private function notice( string $type, string $message ): void {
		if ( 'error' === $type ) {
			$this->errors[] = $message;
			$message        = implode( ' ', $this->errors );
		}

		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Redirect back to the settings page.
	 */
	private function back(): void {
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Settings page URL.
	 */
	private static function url(): string {
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	/**
	 * Site-timezone date and time.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function format_time( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
