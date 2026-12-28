<?php
/**
 * Plugin bootstrap.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub;

use FoundFirst\GrowthHub\Analytics\Tracking;
use FoundFirst\GrowthHub\Api\Client;
use FoundFirst\GrowthHub\Elementor\ListingCheckWidget;
use FoundFirst\GrowthHub\Elementor\PromoWidget;
use FoundFirst\GrowthHub\Elementor\ReviewsWidget;
use FoundFirst\GrowthHub\Elementor\SendToGrowthHubAction;
use FoundFirst\GrowthHub\FormTest\FormTestEndpoint;
use FoundFirst\GrowthHub\FormTest\FormTestRunner;
use FoundFirst\GrowthHub\Leads\FailureNotifier;
use FoundFirst\GrowthHub\Leads\LeadSender;
use FoundFirst\GrowthHub\Leads\RetryPolicy;
use FoundFirst\GrowthHub\Leads\WpdbQueue;
use FoundFirst\GrowthHub\ListingCheck\ListingCheckEndpoint;
use FoundFirst\GrowthHub\ListingCheck\ListingCheckForm;
use FoundFirst\GrowthHub\Products\ProductSync;
use FoundFirst\GrowthHub\Promo\PromoRenderer;
use FoundFirst\GrowthHub\Promo\PromoService;
use FoundFirst\GrowthHub\Reporting\SiteReporter;
use FoundFirst\GrowthHub\Reviews\ReviewsRenderer;
use FoundFirst\GrowthHub\Reviews\ReviewsService;
use FoundFirst\GrowthHub\Settings\SettingsPage;
use FoundFirst\GrowthHub\Signup\SignupForm;
use FoundFirst\GrowthHub\Updates\Updater;

defined( 'ABSPATH' ) || exit;

/**
 * Registers hooks and builds the services (lazily, so normal page views do almost nothing).
 */
final class Plugin {

	/** Bump when the queue table or how it's used changes; it's upgraded on the next page load. */
	public const DB_VERSION = '2';

	/**
	 * Lead sender instance.
	 *
	 * @var LeadSender|null
	 */
	private static ?LeadSender $sender = null;

	/**
	 * Promo renderer instance.
	 *
	 * @var PromoRenderer|null
	 */
	private static ?PromoRenderer $renderer = null;

	/**
	 * Reviews renderer instance.
	 *
	 * @var ReviewsRenderer|null
	 */
	private static ?ReviewsRenderer $reviews = null;

	/**
	 * Email signup form instance.
	 *
	 * @var SignupForm|null
	 */
	private static ?SignupForm $signup = null;

	/**
	 * Google Profile Check form instance.
	 *
	 * @var ListingCheckForm|null
	 */
	private static ?ListingCheckForm $listing_check = null;

	/**
	 * Register hooks. Called once from the main plugin file.
	 */
	public static function boot(): void {
		add_action( 'plugins_loaded', array( self::class, 'maybe_upgrade' ) );
		add_action( 'init', array( self::class, 'init' ) );

		add_action( LeadSender::PROCESS_HOOK, array( self::class, 'process_queue' ) );
		add_action( LeadSender::SWEEP_HOOK, array( self::class, 'process_queue' ) );
		add_action( SiteReporter::DAILY_HOOK, array( self::class, 'send_site_report' ) );

		// The [growthhub_signup] form posts to admin-post.php, from visitors and logged-in users.
		add_action( 'admin_post_nopriv_' . SignupForm::ACTION, array( self::class, 'handle_signup' ) );
		add_action( 'admin_post_' . SignupForm::ACTION, array( self::class, 'handle_signup' ) );
		add_action( SiteReporter::SOON_HOOK, array( self::class, 'send_site_report' ) );

		// Product posts: a saved product is sent a minute later (ACF and terms save separately).
		add_action( 'wp_after_insert_post', array( self::class, 'product_saved' ), 10, 1 );
		add_action( 'acf/save_post', array( self::class, 'product_saved' ), 20, 1 );
		add_action( 'set_object_terms', array( self::class, 'product_saved' ), 10, 1 );
		add_action( ProductSync::SEND_HOOK, array( self::class, 'send_product' ), 10, 1 );

		// These hooks only fire when Elementor Pro / Elementor are active.
		add_action( 'elementor_pro/forms/actions/register', array( self::class, 'register_form_action' ) );
		add_action( 'elementor/widgets/register', array( self::class, 'register_widget' ) );

		// Growth Hub's form test (only while "Allow Growth Hub form tests" is on).
		add_action( 'rest_api_init', array( self::class, 'register_form_test' ) );

		// The Google Profile Check's routes (the browser → these → Growth Hub).
		add_action( 'rest_api_init', array( self::class, 'register_listing_check' ) );

		( new Tracking() )->register();

		if ( is_admin() ) {
			( new SettingsPage() )->register();
		}

		Updater::register();
	}

	/**
	 * Activation: create the table, schedule the hourly sweep and the daily site report, and
	 * send a first report in a couple of minutes.
	 */
	public static function activate(): void {
		WpdbQueue::create_table();
		WpdbQueue::sort_by_kind();
		// Autoloaded (unlike our other options): maybe_upgrade() reads it on every request.
		update_option( Options::DB_VERSION, self::DB_VERSION, true );

		if ( false === wp_next_scheduled( LeadSender::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', LeadSender::SWEEP_HOOK );
		}

		self::schedule_site_report();
	}

	/**
	 * Deactivation: stop cron. Queued leads stay in the table and resume on reactivation.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( LeadSender::PROCESS_HOOK );
		wp_clear_scheduled_hook( LeadSender::SWEEP_HOOK );
		SiteReporter::unschedule();
		wp_unschedule_hook( ProductSync::SEND_HOOK );
	}

	/**
	 * Updates don't run the activation hook, so check the schema version on every load.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( Options::DB_VERSION ) !== self::DB_VERSION ) {
			self::activate();
		}

		// A plugin update: schedule the site report (sites updating from 0.6.x have none yet) and
		// send one soon, so Growth Hub sees the new version.
		if ( get_option( Options::REPORTED_VERSION ) !== FFGH_VERSION ) {
			self::schedule_site_report();
		}
	}

	/**
	 * Schedule the daily site report and one soon. Never throws: this runs on page loads.
	 */
	public static function schedule_site_report(): void {
		try {
			update_option( Options::REPORTED_VERSION, FFGH_VERSION, true );
			SiteReporter::schedule();
			SiteReporter::schedule_soon();
		} catch ( \Throwable $e ) {
			unset( $e ); // Scheduling is retried on the next page load.
		}
	}

	/**
	 * Cron callback: the daily site report. Never throws.
	 */
	public static function send_site_report(): void {
		try {
			( new SiteReporter( new Client() ) )->send();
		} catch ( \Throwable $e ) {
			unset( $e ); // SiteReporter records its own errors; this only guards the cron run.
		}
	}

	/**
	 * A post was saved (or its terms or ACF fields were): schedule a product send if it's a
	 * product. Never throws.
	 *
	 * @param mixed $post_id Post ID (ACF can pass other IDs, like "options").
	 */
	public static function product_saved( $post_id ): void {
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			ProductSync::schedule( (int) $post_id );
		}
	}

	/**
	 * Cron callback: send one product. Never throws.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function send_product( $post_id ): void {
		try {
			( new ProductSync( new Client(), new RetryPolicy() ) )->send( (int) $post_id );
		} catch ( \Throwable $e ) {
			unset( $e ); // ProductSync records its own errors; this only guards the cron run.
		}
	}

	/**
	 * Register the shortcodes and front-end assets.
	 */
	public static function init(): void {
		self::promo_renderer()->register();
		self::reviews_renderer()->register();
		self::signup_form()->register();
		self::listing_check_form()->register();
	}

	/**
	 * admin-post.php: an email signup form was submitted.
	 */
	public static function handle_signup(): void {
		self::signup_form()->handle();
	}

	/**
	 * Cron callback.
	 */
	public static function process_queue(): void {
		try {
			self::lead_sender()->process_queue();
		} catch ( \Throwable $e ) {
			Leads\Status::record_error( time(), 0, 'Queue processing error: ' . $e->getMessage() );
		}
	}

	/**
	 * Add "Send to Growth Hub" to Elementor Pro's form actions.
	 *
	 * @param \ElementorPro\Modules\Forms\Registrars\Form_Actions_Registrar $registrar Registrar.
	 */
	public static function register_form_action( $registrar ): void {
		$registrar->register( new SendToGrowthHubAction( self::lead_sender() ) );
	}

	/**
	 * Register the form test REST route. Never throws: this runs on every REST request.
	 */
	public static function register_form_test(): void {
		try {
			( new FormTestEndpoint( new Client(), fn ( array $claim ): array => ( new FormTestRunner() )->run( $claim ) ) )->register();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Register the Google Profile Check's REST routes, once both of its keys are saved. Never throws:
	 * this runs on every REST request.
	 */
	public static function register_listing_check(): void {
		try {
			if ( Options::listing_check_ready() ) {
				( new ListingCheckEndpoint( new Client(), self::lead_sender() ) )->register();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Add the promo, reviews and Google Profile Check widgets to Elementor.
	 *
	 * @param \Elementor\Widgets_Manager $widgets Widgets manager.
	 */
	public static function register_widget( $widgets ): void {
		$widgets->register( new PromoWidget() );
		$widgets->register( new ReviewsWidget() );
		$widgets->register( new ListingCheckWidget() );
	}

	/**
	 * Shared lead sender.
	 */
	public static function lead_sender(): LeadSender {
		if ( null === self::$sender ) {
			$queue        = new WpdbQueue();
			self::$sender = new LeadSender( new Client(), $queue, new RetryPolicy(), new FailureNotifier( $queue ) );
		}

		return self::$sender;
	}

	/**
	 * Shared promo renderer.
	 */
	public static function promo_renderer(): PromoRenderer {
		if ( null === self::$renderer ) {
			self::$renderer = new PromoRenderer( new PromoService( new Client() ) );
		}

		return self::$renderer;
	}

	/**
	 * Shared email signup form.
	 */
	public static function signup_form(): SignupForm {
		if ( null === self::$signup ) {
			self::$signup = new SignupForm( self::lead_sender() );
		}

		return self::$signup;
	}

	/**
	 * Shared Google Profile Check form.
	 */
	public static function listing_check_form(): ListingCheckForm {
		if ( null === self::$listing_check ) {
			self::$listing_check = new ListingCheckForm();
		}

		return self::$listing_check;
	}

	/**
	 * Shared reviews renderer.
	 */
	public static function reviews_renderer(): ReviewsRenderer {
		if ( null === self::$reviews ) {
			self::$reviews = new ReviewsRenderer( new ReviewsService( new Client() ) );
		}

		return self::$reviews;
	}
}
